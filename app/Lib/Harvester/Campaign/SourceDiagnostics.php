<?php
namespace App\Lib\Harvester\Campaign;

/**
 * What discovery saw per host: pages walked (and how many were fetched now), candidates found,
 * and the last provider error per host (SERP errors under 'serp'). Every caught provider error
 * becomes an `error` event and each page a progress event, so a failing or walled source is
 * visible in the run, not silent. An address the site answered does not exist (404, 410:
 * Discoverer::notFound) is no error: a notice says the search found nothing there, and the host is
 * kept apart (notFound), never counted blocked for it. A read the AI provider could not serve
 * (Discoverer::AI_PROVIDER) is the pass's error, under 'ai', never the host's.
 */
final class SourceDiagnostics
{
    /** @var array<string, array{pages:int, candidates:int, fresh:int}> host => what discovery saw there */
    private array $hosts = [];
    /** @var array<string, array{stage:string, error:string}> host (or 'serp') => the last error */
    private array $lastErrors = [];
    /** @var array<string, true> hosts that answered "not found" for an address this pass searched or followed */
    private array $notFound = [];

    /** The documents the pass could not read (PDFs, Word files...), by type. */
    private readonly UnreadDocuments $unread;

    public function __construct(private readonly PassEvents $events)
    {
        $this->unread = new UnreadDocuments();
    }

    public function unread(): UnreadDocuments
    {
        return $this->unread;
    }

    /** The discoverer's error hook. @param array{stage?:string,error?:string,query?:string,url?:string} $e */
    public function error(array $e): void
    {
        $msg = trim((string) ($e['error'] ?? ''));
        if (mb_strlen($msg) > 200) { $msg = mb_substr($msg, 0, 200) . '…'; }
        if (($e['stage'] ?? '') === 'serp') {
            $this->lastErrors['serp'] = ['stage' => 'search', 'error' => $msg];
            $this->events->emit('search failed for ' . (string) ($e['query'] ?? '') . ': ' . $msg, 'error', 'search');
            return;
        }
        if (($e['stage'] ?? '') === \App\Lib\Harvester\Discoverer::AI_PROVIDER) {
            // The AI provider could not serve: the pass's failure, whatever page or search it was (no site refused us). Hosted, the
            // provider's words are ScourJet's own account's ("Your credit balance is too low"): in the server's log only, never in
            // what a customer reads. Self-hosted they are about the person's own key: said, so they can act on them.
            $where = (string) ($e['url'] ?? $e['query'] ?? 'a page');
            $said = \App\Lib\Edition\Extensions::keys()->aiKeyScrubbed((string) ($e['provider'] ?? $msg));
            $line = 'the AI that reads the pages could not read ' . $where . ' (it is read again later)';
            if (\App\Lib\Account\Edition::isHosted()) {
                error_log('SJ AI provider failed a read of ' . $where . ': ' . $said);
                $this->lastErrors['ai'] = ['stage' => \App\Lib\Harvester\Discoverer::AI_PROVIDER, 'error' => 'the AI provider could not serve a read'];
                $this->events->emit($line, 'error', 'discover');
            } else {
                $this->lastErrors['ai'] = ['stage' => \App\Lib\Harvester\Discoverer::AI_PROVIDER, 'error' => $said];
                $this->events->emit($line . '. The AI provider says: ' . $said, 'error', 'discover');
            }
            return;
        }
        $host = (string) (parse_url((string) ($e['url'] ?? ''), PHP_URL_HOST) ?: 'unknown');
        if (($e['stage'] ?? '') === 'not_found') {
            // The site said nothing is at the address (Discoverer::notFound): found nothing, not refused us.
            $this->notFound[$host] = true;
            $this->events->notice('Nothing at ' . (string) ($e['url'] ?? $host) . ' (the site answered that the address does not exist): '
                . 'this search found nothing there, and the site is not taken as blocking us');
            return;
        }
        $this->lastErrors[$host] = ['stage' => 'discover', 'error' => $msg];
        if (($e['stage'] ?? '') === 'extract' && is_string($e['url'] ?? null)) {
            $this->unread->note($e['url'], false, is_string($e['content_type'] ?? null) ? $e['content_type'] : null);
        }
        $via = ($e['stage'] ?? '') === 'recipe' ? ' (recipe)' : '';
        $this->events->emit('discover failed for ' . $host . $via . ': ' . $msg, 'error', 'discover');
    }

    /** The discoverer's per-page hook. @param array{url?:string,page?:int,candidates?:int,fresh?:bool} $p */
    public function page(array $p): void
    {
        $this->events->flushNotices();
        $host = parse_url((string) ($p['url'] ?? ''), PHP_URL_HOST) ?: 'unknown';
        if (!isset($this->hosts[$host])) { $this->hosts[$host] = ['pages' => 0, 'candidates' => 0, 'fresh' => 0]; }
        $this->hosts[$host]['pages']++;
        if ($p['fresh'] ?? true) { $this->hosts[$host]['fresh']++; }
        $this->hosts[$host]['candidates'] += (int) ($p['candidates'] ?? 0);
        $this->events->emit('discovering ' . (string) ($p['url'] ?? '') . ', page ' . (string) ($p['page'] ?? '?')
            . ' (' . (int) ($p['candidates'] ?? 0) . ' found)');
    }

    /** @return array<string, array{stage:string, error:string}> */
    public function lastErrors(): array { return $this->lastErrors; }

    /** @return list<string> hosts that answered "not found" for an address this pass searched or followed (never blocked for it) */
    public function notFound(): array { return array_keys($this->notFound); }

    /** Listing pages walked this pass (saved copies included). */
    public function pagesWalked(): int
    {
        return array_sum(array_map(static fn(array $d): int => (int) $d['pages'], $this->hosts));
    }

    /** @return array<string,int> host => listing pages fetched now (no saved copies, no failed reads) */
    public function freshPages(): array
    {
        return array_map(static fn(array $d): int => (int) $d['fresh'], $this->hosts);
    }

    /**
     * Hosts fetched but giving nothing: blocked (fetched, 0 candidates: likely anti-bot or
     * JS-walled) and thin (candidates found but 0 rows persisted: an extraction or gate gap).
     *
     * @param array<string, array{rows:int, max_page:int}> $sources rows persisted per host
     * @return array{blocked: list<string>, thin: list<string>}
     */
    public function emptyHosts(array $sources): array
    {
        $blocked = []; $thin = [];
        foreach ($this->hosts as $host => $d) {
            if ($host === 'unknown' || $d['pages'] <= 0) { continue; }
            $persisted = (int) ($sources[$host]['rows'] ?? 0);
            if ($d['candidates'] === 0) { $blocked[] = $host; }
            elseif ($persisted === 0)   { $thin[] = $host; }
        }
        return ['blocked' => $blocked, 'thin' => $thin];
    }
}
