<?php
namespace App\Lib\Harvester\Provider;

/**
 * A role's page reading: its providers asked in order, the next one when one fails (Settings\Routing: Page reading). A read
 * that asks for the page's JavaScript run (js) goes to the JavaScript pages role's own chain when the routing names one
 * ($jsChain: null for none named, as before: the same chain), and, when that role is empty, to the page chain without js
 * (the page may then come back without what its JavaScript draws: Routing::NO_JS).
 *
 * A page a provider that runs no JavaScript finds empty (NeedsJavaScript: the built-in fetcher) is asked of the next page
 * provider, then of the JavaScript pages role. A read with js the JavaScript pages role fails (not for a final reason) goes
 * to the page role's providers that render no JavaScript, read as it is (with a notice): the page role's order is kept.
 *
 * What makes it ask the next one (ProviderError): a refused key leaves that provider out for the rest of the pass; a
 * request its provider calls invalid, a read refused for the pass's credit cap, and a page the built-in fetcher's rules
 * keep out (robots.txt: Http\FetchRefused) are final; a time-out is asked of the next one, and the run's log says the first
 * may have charged it too. Providers are asked one at a time, never raced.
 */
final class FallbackScrapeProvider implements ScrapeProvider, ParallelScrape
{
    /** @var array<int, true> the chain members whose key was refused in this pass, by object id */
    private array $refused = [];

    /**
     * @param list<ScrapeProvider> $chain
     * @param ?list<ScrapeProvider> $jsChain the JavaScript pages role's (null: the routing names none: $chain, as before)
     */
    public function __construct(private readonly array $chain, private readonly ?array $jsChain = null) {}

    public function fetch(string $url, array $opts = []): string
    {
        $js = !empty($opts['js']);
        if ($js && $this->jsChain !== null) {
            if ($this->jsChain === []) {
                unset($opts['js']);
            } else {
                try {
                    return $this->firstOf($this->jsChain, $url, $opts, $needsJs);
                } catch (\App\Lib\Harvester\Money\SpendRefused | \App\Lib\Harvester\Http\FetchRefused $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    // The JavaScript pages role failed (not for a reason that is final): the page role's providers that render no
                    // JavaScript (those that do were just asked) read it as it is, saying so.
                    if (ProviderError::kindOf($e) === ProviderError::INVALID) { throw $e; }
                    $plain = array_values(array_filter($this->chain, fn(ScrapeProvider $p): bool => !$p instanceof ScriptedScrape && !isset($this->refused[spl_object_id($p)])));
                    if ($plain === []) { throw $e; }
                    ProviderNotices::add('A page the JavaScript pages role could not read was read without its JavaScript by the next page provider.');
                    unset($opts['js']);
                    return $this->firstOf($plain, $url, $opts, $needsJs);
                }
            }
        }
        $needsJs = false;
        try {
            return $this->firstOf($this->chain, $url, $opts, $needsJs);
        } catch (\Throwable $e) {
            // A page one of them found empty without its JavaScript: the JavaScript pages role, when there is one (never past
            // a final refusal: robots.txt, the credit cap, an invalid request).
            $final = $e instanceof \App\Lib\Harvester\Money\SpendRefused || $e instanceof \App\Lib\Harvester\Http\FetchRefused
                || ProviderError::kindOf($e) === ProviderError::INVALID;
            if ($needsJs && !$final && !$js && $this->jsChain !== null && $this->jsChain !== []) { return $this->fetch($url, ['js' => 1] + $opts); }
            throw $e;
        }
    }

    /**
     * The page from the first of $chain that reads it, in order; the last failure when none does. $needsJs: whether one of
     * them found it empty without its JavaScript. @param list<ScrapeProvider> $chain @param array<string, mixed> $opts
     */
    private function firstOf(array $chain, string $url, array $opts, ?bool &$needsJs): string
    {
        $needsJs = false;
        $last = null;
        foreach ($chain as $i => $p) {
            if (isset($this->refused[spl_object_id($p)])) { continue; }
            try { return $p->fetch($url, $opts); }
            // A page with no text without its JavaScript: the next page provider, then the JavaScript pages role.
            catch (NeedsJavaScript $e) { $last = $e; $needsJs = true; continue; }
            // A read refused for the pass's credit cap or its allowance (never sent): no other provider is asked for it.
            catch (\App\Lib\Harvester\Money\SpendRefused $e) { throw $e; }
            // The built-in fetcher's own rules (robots.txt, the public web only): no other provider is asked to get round them.
            catch (\App\Lib\Harvester\Http\FetchRefused $e) { throw $e; }
            catch (\Throwable $e) {
                $last = $e;
                $kind = ProviderError::kindOf($e);
                if ($kind === ProviderError::INVALID) { throw $e; }
                if ($kind === ProviderError::AUTH) {
                    $this->refused[spl_object_id($p)] = true;
                    ProviderNotices::add('A page provider refused its key, so it is not asked again in this run: ' . mb_substr($e->getMessage(), 0, 160));
                }
                if ($kind === ProviderError::TIMEOUT && isset($chain[$i + 1])) {
                    ProviderNotices::add('A page read timed out and was sent to the next page provider; the first may have charged it too.');
                }
            }
        }
        throw $last ?? new \RuntimeException('no scrape providers configured');
    }

    /** Side by side through the chain's first provider (its fallbacks are its callers' one-at-a-time reads). */
    public function fetchEach(array $requests, int $max, callable $done, ?callable $stop = null): bool
    {
        // With a JavaScript pages chain of its own, a batch goes side by side only when no request of it asks for JavaScript.
        if ($this->jsChain !== null) {
            foreach ($requests as $r) { if (!empty($r['opts']['js'])) { return false; } }
        }
        $first = $this->chain[0] ?? null;
        return $first instanceof ParallelScrape && $first->fetchEach($requests, $max, $done, $stop);
    }

    /** The first provider of the chain that takes a script (a page reveal's scrape), or null: the JavaScript chain's first. */
    public function scripted(): ?ScriptedScrape
    {
        foreach ([...($this->jsChain ?? []), ...$this->chain] as $p) {
            if ($p instanceof ScriptedScrape) {
                return $p;
            }
        }
        return null;
    }
}
