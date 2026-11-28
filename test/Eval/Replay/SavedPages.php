<?php
namespace App\Test\Eval\Replay;

/**
 * The pages a recorded run saved (its page cache's copies), served to a replay as the page
 * provider served them to the run: each read answered with the saved copy and the credits it cost
 * when fetched (the `Ujb-credits` header). The replay's engine then meters, caches and stops on
 * its credit budget as the run did: the first read of a page pays, a read again finds it in the
 * replay's own cache. Before, the copies were put in the cache up front: every read was free, the
 * replay never met the run's credit limit, and went on where the run had stopped.
 *
 * - `/markdown?url=`: the copies read as markdown, the full one as `markdown`, the filtered one as
 *   `fit_markdown`, each standing in for the other when only one was saved (the reader asks for
 *   one of them with an option the provider never sends);
 * - `/scrape?url=&recipe=`: the copy of that recipe's answer;
 * - `/scrape?url=`: the page HTML.
 * Among copies of one kind, the one fetched with the same options (js, proxy tier) is served first. A copy read from a
 * country (Read\PageCountry, `;proxy_country=GB` in its mode) is of its kind as one read with none.
 */
final class SavedPages
{
    /** @var array<string, list<array{mode: string, body: string, credits: int}>> url => its copies */
    private array $byUrl = [];
    /** @var ?\Closure(string): list<array{mode: string, body: string, credits: int}> where the copies come from, when not held here */
    private ?\Closure $source = null;

    /**
     * The copies of a page looked up where they are kept (the battery replay's frozen web: Test\Eval\Battery\Replay), not
     * moved out of a cache folder. @param \Closure(string): list<array{mode: string, body: string, credits: int}> $copies url => its copies
     */
    public static function from(\Closure $copies): self
    {
        $s = new self();
        $s->source = $copies;
        return $s;
    }

    /** @return list<array{mode: string, body: string, credits: int}> */
    private function copies(string $url): array
    {
        return $this->source !== null ? ($this->source)($url) : ($this->byUrl[$url] ?? []);
    }

    /**
     * True when a copy answers the request: of its kind (a markdown read, a recipe's, the page HTML) and, with
     * $sameOptions, fetched with the request's options (js, proxy tier); without, with any options.
     *
     * @param array<string, mixed> $q the request's parameters
     */
    public function holds(string $path, array $q, bool $sameOptions): bool
    {
        $want = self::options($q);
        foreach ($this->kindsOf($path, $q) as $kind) {
            foreach ($this->copies((string) ($q['url'] ?? '')) as $c) {
                if ($kind($c['mode']) && (!$sameOptions || self::modeOptions($c['mode']) == $want)) { return true; }
            }
        }
        return false;
    }

    /** The kinds of copy a request is answered with ($path's), each a test on a copy's mode. @return list<\Closure(string): bool> */
    private function kindsOf(string $path, array $q): array
    {
        if (str_ends_with($path, '/markdown')) { return [static fn(string $m): bool => str_starts_with($m, 'markdown')]; }
        if (!str_ends_with($path, '/scrape')) { return []; }
        $recipe = (string) ($q['recipe'] ?? '');
        return $recipe !== '' ? [static fn(string $m): bool => str_starts_with($m, "recipe:$recipe")]
            : [static fn(string $m): bool => str_starts_with($m, 'html-text'), static fn(string $m): bool => explode(';', $m, 2)[0] === 'enrich'];
    }
    /** @var array{reads: int, credits: int} */
    private array $served = ['reads' => 0, 'credits' => 0];

    /** Moves the copies out of a page cache folder ($cache/*.json.gz) and keeps them here. @return int copies */
    public static function takeFrom(string $cache): self
    {
        $s = new self();
        foreach (glob("$cache/*.json.gz") ?: [] as $f) {
            $e = json_decode((string) gzdecode((string) file_get_contents($f)), true);
            if (!is_array($e) || !is_string($e['url'] ?? null) || !is_string($e['body'] ?? null)) { continue; }
            $s->byUrl[$e['url']][] = ['mode' => (string) ($e['mode'] ?? ''), 'body' => $e['body'], 'credits' => (int) ($e['credits'] ?? 0)];
            unlink($f);
        }
        return $s;
    }

    public function count(): int
    {
        return (int) array_sum(array_map('count', $this->byUrl));
    }

    /** @return array{reads: int, credits: int} the reads served and the credits they cost when fetched */
    public function served(): array
    {
        return $this->served;
    }

    /**
     * The answer to a page provider's request, or null when the run saved no copy for it.
     *
     * @param array<string, mixed> $q the request's parameters
     * @return array{body: string, credits: int}|null
     */
    public function answer(string $path, array $q): ?array
    {
        $url = (string) ($q['url'] ?? '');
        $copies = $this->copies($url);
        if ($copies === []) { return null; }
        $want = self::options($q);
        if (str_ends_with($path, '/markdown')) {
            $full = self::pick($copies, static fn(string $m): bool => str_starts_with($m, 'markdown-full'), $want);
            $fit = self::pick($copies, static fn(string $m): bool => str_starts_with($m, 'markdown') && !str_starts_with($m, 'markdown-full'), $want);
            if ($full === null && $fit === null) { return null; }
            $one = $full ?? $fit;
            return $this->serve((string) json_encode(['markdown' => ($full ?? $fit)['body'], 'fit_markdown' => ($fit ?? $full)['body']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $one['credits']);
        }
        if (str_ends_with($path, '/scrape')) {
            $recipe = (string) ($q['recipe'] ?? '');
            $copy = $recipe !== ''
                ? self::pick($copies, static fn(string $m): bool => str_starts_with($m, "recipe:$recipe"), $want)
                : (self::pick($copies, static fn(string $m): bool => str_starts_with($m, 'html-text'), $want)
                    ?? self::pick($copies, static fn(string $m): bool => explode(';', $m, 2)[0] === 'enrich', $want));
            return $copy === null ? null : $this->serve($copy['body'], $copy['credits']);
        }
        return null;
    }

    /** @return array{body: string, credits: int} */
    private function serve(string $body, int $credits): array
    {
        $this->served['reads']++;
        $this->served['credits'] += $credits;
        return ['body' => $body, 'credits' => $credits];
    }

    /** The fetch options of a request that change what a page holds. @return array<string, string> */
    private static function options(array $q): array
    {
        $out = [];
        if (!empty($q['js']) && (string) $q['js'] !== '0') { $out['js'] = '1'; }
        if (isset($q['proxy_type']) && (string) $q['proxy_type'] !== '') { $out['proxy_type'] = (string) $q['proxy_type']; }
        return $out;
    }

    /** The options a copy's mode was fetched with ("markdown-full;js;proxy_type=advanced"). @return array<string, string> */
    private static function modeOptions(string $mode): array
    {
        $out = [];
        foreach (array_slice(explode(';', $mode), 1) as $p) {
            if ($p === 'js') { $out['js'] = '1'; } elseif (str_starts_with($p, 'proxy_type=')) { $out['proxy_type'] = substr($p, 11); }
        }
        return $out;
    }

    /** The copy of a kind whose options are the request's, else the first of that kind. */
    private static function pick(array $copies, callable $kind, array $want): ?array
    {
        $first = null;
        foreach ($copies as $c) {
            if (!$kind($c['mode'])) { continue; }
            if (self::modeOptions($c['mode']) == $want) { return $c; }
            $first ??= $c;
        }
        return $first;
    }
}
