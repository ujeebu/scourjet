<?php
namespace App\Lib\Harvester\Provider;

/**
 * Retries a failed scrape with progressively stronger proxy options before giving up, never twice the same request:
 *  - an escalation that changes nothing the provider does not already do (its own defaults, FETCH_DEFAULTS:
 *    Ujeebu scrapes with auto_proxy on, so "auto_proxy" is no step up) is not sent;
 *  - the site's own 4xx answer (the page is missing, gone, malformed: 400, 404, 410...) is final: no proxy changes it;
 *  - a refusal (401, 403, 407, 451, or a bot verification page served in place of the content) is a block, stepped up
 *    once to the next escalation, and final after that;
 *  - any other failure (the provider's 5xx, a timeout) climbs the ladder as before.
 *
 * Router mode (ujeebu.router_mode; Ujeebu's render router escalates within one call): the ladder is not used. A failed
 * scrape gets at most one plain retry (the same request: a second call is routed afresh), unless the site's own 4xx
 * answer is final or a block is final (UjeebuPageReader::ROUTER_RETRY_ON_BLOCK), and a host whose retries were
 * unrecovered UjeebuPageReader::ROUTER_MAX_UNRECOVERED times in a row is not retried again in this pass.
 */
final class EscalatingScrapeProvider implements ScrapeProvider
{
    /** @param list<array<string,scalar>> $escalations opt-sets merged in on each successive retry */
    public function __construct(
        private readonly ScrapeProvider $inner,
        private readonly array $escalations = [['auto_proxy' => 1]],
        private readonly bool $routerMode = false,
    ) {}

    /** @var array<string,array{tried:int,recovered:int,streak:int}> router mode, per host in this pass: retries tried, recovered, unrecovered in a row */
    private array $retries = [];

    public function fetch(string $url, array $opts = []): string
    {
        return $this->ladder($url, $opts);
    }

    /** Router mode: the base request, then at most one plain retry of it under the host's bound. */
    private function routerFetch(string $url, array $opts): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        try {
            return $this->inner->fetch($url, $opts);
        } catch (\App\Lib\Harvester\Money\SpendRefused $e) {
            throw $e;   // never sent: no retry is either
        } catch (\Throwable $e) {
            $first = $e;
        }
        $answer = self::siteAnswer($first->getMessage());
        $l = $this->retries[$host] ?? ['tried' => 0, 'recovered' => 0, 'streak' => 0];
        $retry = $answer !== 'final' && ($answer !== 'blocked' || \App\Lib\Harvester\Read\UjeebuPageReader::ROUTER_RETRY_ON_BLOCK)
            && $l['streak'] < \App\Lib\Harvester\Read\UjeebuPageReader::ROUTER_MAX_UNRECOVERED;
        if (!$retry) {
            throw $first;
        }
        $l['tried']++;
        try {
            $body = $this->inner->fetch($url, $opts);
            $l['recovered']++;
            $l['streak'] = 0;
            return $body;
        } catch (\Throwable $e) {
            $l['streak']++;
            throw $e;
        } finally {
            $this->retries[$host] = $l;
        }
    }

    private function ladder(string $url, array $opts): string
    {
        if ($this->routerMode) {
            return $this->routerFetch($url, $opts);
        }
        $attempts = array_merge([[]], $this->escalations);   // base first, then each escalation
        $defaults = $this->inner instanceof UjeebuProvider ? UjeebuProvider::FETCH_DEFAULTS : [];
        $sent = [];
        $blocked = false;
        $lastErr = null;
        foreach ($attempts as $extra) {
            $o = array_merge($opts, $extra);
            $effective = array_merge($defaults, $o);
            ksort($effective);
            if (in_array($effective, $sent, false)) { continue; }   // the same request again: it would answer the same
            $sent[] = $effective;
            try {
                return $this->inner->fetch($url, $o);
            } catch (\App\Lib\Harvester\Money\SpendRefused $e) {
                throw $e;   // refused for the pass's credit cap or its allowance (never sent): no step up is sent either
            } catch (\Throwable $e) {
                $lastErr = $e;
                $answer = self::siteAnswer($e->getMessage());
                if ($answer === 'final' || ($answer === 'blocked' && $blocked)) { break; }
                if ($answer === 'blocked') { $blocked = true; }
            }
        }
        throw $lastErr ?? new \RuntimeException("scrape failed (all escalations exhausted): $url");
    }

    /**
     * What the site answered the provider, as its error says ("Invalid status code from URL: 404", "the site answered
     * 403", its error_code): 'blocked' for a refusal a stronger proxy may pass (401, 403, 407, 451, a bot verification
     * page, a page API's word that the site blocked the read: "the site blocked the read"), 'final' for any other 4xx (no
     * proxy brings back a missing page), null when the error names no site answer.
     */
    public static function siteAnswer(string $message): ?string
    {
        if (preg_match('/bot verification page|the site blocked the read/i', $message) === 1) { return 'blocked'; }
        if (preg_match('/(?:Invalid status code from URL|the site answered|"error_code"\s*:)\s*:?\s*(4\d\d)\b/i', $message, $m) !== 1) { return null; }
        return in_array((int) $m[1], [401, 403, 407, 451], true) ? 'blocked' : 'final';
    }
}
