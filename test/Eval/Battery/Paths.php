<?php
namespace App\Test\Eval\Battery;

/**
 * The source paths a search used, read from what it stored: its passes' step families (summary.retrospective.v2.families,
 * Engine\Run\Family: search:maps, search:jobs, search:news, search:<type>, site:<host>, page:<host>, crawl:<host>, lead,
 * answer:<engine>, api:<id>) and its rows (each row's discovery: a Maps or jobs result, a page of a host, its page number; the other
 * pages its values were read from). Rules only.
 *
 * The paths a case names (`paths`): maps, web_search, jobs_search, news_search, site_search, listing_pagination,
 * detail_pages, crawl, answer_engine, data_api, directory:<host>. A row comes from one of these paths: maps, jobs_search,
 * directory:<host> (a page of a directory the case names), site_search (a page of a host the search used the own search
 * of), data_api (a data API's record: Engine\DataApi; one whose record pages are on a directory the case names is that
 * directory's, as its steps are), or web (any other page, found by a web or news search or a crawl).
 */
final class Paths
{
    public const NAMES = ['maps', 'web_search', 'jobs_search', 'news_search', 'site_search', 'listing_pagination', 'detail_pages', 'crawl', 'answer_engine', 'data_api'];

    /** Whether $path is one a case may name. */
    public static function valid(string $path): bool
    {
        return in_array($path, self::NAMES, true) || preg_match('/^directory:[a-z0-9.-]+\.[a-z]{2,}$/', $path) === 1;
    }

    /**
     * The paths rows come from that a case's paths name (web_search, news_search and crawl all bring web pages).
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public static function rowPaths(array $paths): array
    {
        $out = [];
        foreach ($paths as $p) {
            if (in_array($p, ['maps', 'jobs_search', 'site_search', 'data_api'], true) || str_starts_with($p, 'directory:')) { $out[] = $p; }
            if (in_array($p, ['web_search', 'news_search', 'crawl'], true)) { $out[] = 'web'; }
        }
        return array_values(array_unique($out));
    }

    /**
     * What the search used and where its rows came from.
     *
     * @param list<array<string, mixed>> $runs its passes (Domain\Run toArray)
     * @param list<array<string, mixed>> $kept its kept rows (Domain\DatasetRow toArray)
     * @param list<string> $expected the case's paths
     * @return array{used: array<string, array{steps: int, rows: int}>, missing: list<string>, rows_by_path: array<string, int>, rows_by_host: array<string, int>, row_path: array<string, string>}
     */
    public static function report(array $runs, array $kept, array $expected): array
    {
        $directories = array_values(array_map(static fn(string $p): string => substr($p, 10), array_filter($expected, static fn(string $p): bool => str_starts_with($p, 'directory:'))));
        $dirOf = static function (string $host) use ($directories): ?string {
            foreach ($directories as $d) { if (Text::hostIn($host, [$d])) { return $d; } }
            return null;
        };
        $used = [];
        $add = static function (string $path, int $steps, int $rows) use (&$used): void {
            $used[$path] ??= ['steps' => 0, 'rows' => 0];
            $used[$path]['steps'] += $steps;
            $used[$path]['rows'] += $rows;
        };
        $siteHosts = [];
        foreach ($runs as $run) {
            foreach ((array) ($run['summary']['retrospective']['v2']['families'] ?? $run['summary']['v2']['families'] ?? []) as $f) {
                $key = (string) ($f['family'] ?? '');
                $steps = (int) ($f['steps'] ?? 0);
                if ($key === '' || $steps < 1) { continue; }
                $rows = (int) ($f['rows'] ?? 0);
                $parts = explode(':', $key);
                $host = (string) end($parts);
                if ($parts[0] === 'search') {
                    $add(match ($parts[1] ?? 'search') { 'maps' => 'maps', 'jobs' => 'jobs_search', 'news' => 'news_search', default => 'web_search' }, $steps, $rows);
                } elseif ($parts[0] === 'site') {
                    $add('site_search', $steps, $rows);
                    $siteHosts[] = $host;
                    if (($d = $dirOf($host)) !== null) { $add("directory:$d", $steps, $rows); }
                } elseif ($parts[0] === 'page') {
                    if (($d = $dirOf($host)) !== null) { $add("directory:$d", $steps, $rows); }
                } elseif ($parts[0] === 'crawl') {
                    $add('crawl', $steps, $rows);
                } elseif ($parts[0] === 'lead') {
                    $add('detail_pages', $steps, $rows);
                } elseif ($parts[0] === 'answer') {
                    $add('answer_engine', $steps, $rows);
                } elseif ($parts[0] === 'api') {
                    // A data API's records: the data_api path, and the directory its records' pages are on when the case names it.
                    $add('data_api', $steps, $rows);
                    $pageHost = \App\Lib\Engine\DataApi\DataApis::installed()->get($host)?->pageHost() ?? '';
                    if ($pageHost !== '' && ($d = $dirOf($pageHost)) !== null) { $add("directory:$d", $steps, $rows); }
                }
            }
        }
        $byPath = [];
        $byHost = [];
        $rowPath = [];
        foreach ($kept as $r) {
            $src = (array) ($r['source'] ?? []);
            $url = (string) ($src['url'] ?? '');
            $host = strtolower((string) ($src['host'] ?? (parse_url($url, PHP_URL_HOST) ?: '')));
            $host = (string) preg_replace('/^www\d?\./', '', $host);
            $kind = (string) ($src['source'] ?? '');
            $path = match (true) {
                $kind === 'maps' => 'maps',
                $kind === 'jobs' => 'jobs_search',
                // A data API's record (its row's link is its record's page): the directory of that page when the case names it.
                $kind === 'data_api' => $host !== '' && $dirOf($host) !== null ? 'directory:' . $dirOf($host) : 'data_api',
                $host !== '' && $dirOf($host) !== null => 'directory:' . $dirOf($host),
                $host !== '' && Text::hostIn($host, $siteHosts) => 'site_search',
                default => 'web',
            };
            $rowPath[(string) $r['id']] = $path;
            $byPath[$path] = ($byPath[$path] ?? 0) + 1;
            // Maps and jobs results, and a data API's records, are a path of their own, not a site.
            if (!in_array($kind, ['maps', 'jobs', 'data_api'], true) && $host !== '' && !Text::hostIn($host, ['maps.google.com', 'google.com'])) { $byHost[$host] = ($byHost[$host] ?? 0) + 1; }
            // A listing read past its first page; a row whose values came from another page than the one it was found on.
            if ((int) ($src['page'] ?? 1) > 1 || preg_match('/[?&](page|p|pg|seite|pagina)=([2-9]|\d{2,})\b|\/page\/([2-9]|\d{2,})\b/i', $url) === 1) { $add('listing_pagination', 0, 1); }
            if (self::readElsewhere($r, $url)) { $add('detail_pages', 0, 1); }
            if ($kind === 'maps') { $add('maps', 0, 0); }
            if ($kind === 'jobs') { $add('jobs_search', 0, 0); }
        }
        arsort($byPath);
        arsort($byHost);
        $missing = array_values(array_filter($expected, static fn(string $p): bool => !isset($used[$p])));
        return ['used' => $used, 'missing' => $missing, 'rows_by_path' => $byPath, 'rows_by_host' => $byHost, 'row_path' => $rowPath];
    }

    /** Whether a row's values were read from a page other than the one it was found on (its own page, its own site). */
    private static function readElsewhere(array $row, string $found): bool
    {
        foreach ((array) ($row['fieldSources'] ?? []) as $seen) {
            foreach ((array) $seen as $e) {
                $u = is_array($e) ? (string) ($e['url'] ?? '') : '';
                if ($u !== '' && $u !== $found) { return true; }
            }
        }
        foreach ((array) ($row['sources'] ?? []) as $s) {
            $u = is_array($s) ? (string) ($s['url'] ?? '') : '';
            if ($u !== '' && $u !== $found) { return true; }
        }
        return false;
    }
}
