<?php
namespace App\Test\Eval\CrawlCases;

use App\Test\Eval\ToolChoice\ToolChoice;

/**
 * The crawl test set (test/regression/crawl-cases.json): assignments where the crawl tool should
 * run, because the source site holds many more entries than search and the plan's own paging
 * reach, and controls where it must not. Each crawl case names its source host, the total the
 * source holds and how that total was read, what the crawl tool would see there (the free probes:
 * robots, the walk's quote, the sitemap's in-scope addresses: bin/crawl-cases.php --probe), and
 * which crawl tool should run. Each control is a request of the tool-choice reference set at its
 * own 25 rows, whose pass-scoped expectation says no crawl tool may read a page.
 *
 * The registry is also a tool-evaluation matrix (bin/tool-eval.php --matrix=...): its passes are
 * run off and on with crawl_tool, and verdict() turns a pair of passes into the measures the
 * docs' plan decides on (docs/crawl-tool.md, "Testing the benefit"): recall against the known
 * total, precision by a hand sample, credits per right row, seconds, crawl off against on.
 */
final class CrawlCases
{
    public const FILE = 'test/regression/crawl-cases.json';
    public const ROLES = ['crawl' => 'should_run', 'control' => 'must_not_run'];
    public const CRAWL_TOOLS = ['crawl', 'crawl:sitemap'];
    /** How a known total was read: a number the source states, the count of its sitemap's addresses, or a floor. */
    public const TOTAL_KINDS = ['stated', 'sitemap_count', 'lower_bound'];
    /** The thresholds the plan decides on (docs/crawl-tool.md): every key must be in the registry's `success`. */
    public const THRESHOLDS = ['min_gain_rows', 'min_gain_share', 'min_precision', 'max_precision_drop', 'max_credits_per_right_row_ratio', 'max_seconds_ratio', 'min_cases_gaining', 'sample_rows', 'pairs'];

    /** @return array<string, mixed> the registry */
    public static function load(string $root): array
    {
        $set = json_decode((string) file_get_contents("$root/" . self::FILE), true);
        if (!is_array($set) || !is_array($set['assignments'] ?? null)) { throw new \RuntimeException(self::FILE . ' is not a crawl test set'); }
        return $set;
    }

    /**
     * What is wrong with the registry's shape (empty: none). $toolChoice is the tool-choice
     * reference set: a control is one of its requests, at its row target, whose pass-scoped
     * expectation keeps every crawl tool from reading a page.
     *
     * @param array<string, mixed> $set
     * @param array<string, mixed> $toolChoice
     * @return list<string>
     */
    public static function validate(array $set, array $toolChoice): array
    {
        $errors = [];
        foreach (['id', 'caps', 'settings', 'assignments', 'success'] as $k) {
            if (!isset($set[$k])) { $errors[] = "the registry has no $k"; }
        }
        foreach (self::THRESHOLDS as $k) {
            if (!is_numeric($set['success']['thresholds'][$k] ?? null)) { $errors[] = "success.thresholds has no $k"; }
        }
        $settings = array_column((array) ($set['settings'] ?? []), null, 'id');
        if (!in_array('crawl_tool', (array) ($settings['crawl']['parked'] ?? []), true) || (array) ($settings['off']['parked'] ?? ['x']) !== []) {
            $errors[] = 'the settings are not off (nothing parked on) and crawl (crawl_tool on)';
        }
        $tc = [];
        foreach ((array) ($toolChoice['requests'] ?? []) as $r) { $tc[(string) $r['id']] = $r; }
        $ids = [];
        $roles = ['crawl' => 0, 'control' => 0];
        foreach ((array) ($set['assignments'] ?? []) as $i => $c) {
            $id = (string) ($c['id'] ?? '');
            if ($id === '' || preg_match('/^[a-z0-9-]+$/', $id) !== 1) { $errors[] = "case $i has no id of lower-case letters, digits and dashes"; continue; }
            if (isset($ids[$id])) { $errors[] = "case $id is listed twice"; }
            $ids[$id] = true;
            $role = (string) ($c['role'] ?? '');
            if (!isset(self::ROLES[$role])) { $errors[] = "$id: role is crawl or control, not '$role'"; continue; }
            $roles[$role]++;
            foreach (['kind', 'request'] as $k) { if (!is_string($c[$k] ?? null) || trim($c[$k]) === '') { $errors[] = "$id has no $k"; } }
            foreach (['max_rows', 'max_seconds', 'max_credits'] as $k) { if (!is_int($c[$k] ?? null) || $c[$k] <= 0) { $errors[] = "$id has no $k"; } }
            if (($c['crawl']['expected'] ?? null) !== self::ROLES[$role]) { $errors[] = "$id: a $role case expects crawl " . self::ROLES[$role]; }
            if (!is_string($c['crawl']['why'] ?? null) || trim($c['crawl']['why']) === '') { $errors[] = "$id: crawl says not why"; }
            $role === 'crawl' ? self::validateCrawl($id, $c, $errors) : self::validateControl($id, $c, $tc, $errors);
        }
        if ($roles['crawl'] < 10 || $roles['control'] < 4) { $errors[] = "the set has {$roles['crawl']} crawl cases and {$roles['control']} controls (at least 10 and 4)"; }
        return $errors;
    }

    /** @param array<string, mixed> $c @param list<string> $errors */
    private static function validateCrawl(string $id, array $c, array &$errors): void
    {
        $host = (string) ($c['host'] ?? '');
        if ($host === '' || str_starts_with($host, 'www.')) { $errors[] = "$id: host is the source's bare host name"; }
        if ((int) ($c['max_rows'] ?? 0) < 100) { $errors[] = "$id: a crawl case asks for 100 rows or more (search and paging cover fewer)"; }
        $t = (array) ($c['known_total'] ?? []);
        if (!is_int($t['value'] ?? null) || $t['value'] <= 0) { $errors[] = "$id: known_total has no value"; }
        if (!in_array($t['kind'] ?? null, self::TOTAL_KINDS, true)) { $errors[] = "$id: known_total.kind is one of " . implode(', ', self::TOTAL_KINDS); }
        foreach (['how', 'as_of', 'evidence'] as $k) { if (!is_string($t[$k] ?? null) || trim($t[$k]) === '') { $errors[] = "$id: known_total says not $k"; } }
        if (!in_array($c['crawl']['tool'] ?? null, self::CRAWL_TOOLS, true)) { $errors[] = "$id: crawl.tool is crawl (a walk) or crawl:sitemap"; }
        if (!is_string($c['crawl']['today'] ?? null) || trim($c['crawl']['today']) === '') { $errors[] = "$id: crawl.today says not what the tool's rules would do there today"; }
        $listing = (string) ($c['probe']['listing'] ?? '');
        if (self::bare((string) parse_url($listing, PHP_URL_HOST)) !== $host) { $errors[] = "$id: probe.listing is not on $host"; }
        // A walk's listing pages as the site writes them (the coverage check walks them): page k's address is `form` with
        // {n} = n2 + (k - 2) * step, for k = 2 .. pages; page 2's is the probe's next_page.
        $g = $c['probe']['paging'] ?? null;
        if (($c['crawl']['tool'] ?? null) === 'crawl' && !is_array($g)) { $errors[] = "$id: a walk case has no probe.paging (its listing's pages as the site writes them)"; }
        if (is_array($g)) {
            foreach (['n2', 'step', 'pages', 'rows_a_page'] as $k) { if (!is_int($g[$k] ?? null) || $g[$k] <= 0) { $errors[] = "$id: probe.paging has no $k"; } }
            if (!is_string($g['form'] ?? null) || !str_contains($g['form'], '{n}')) { $errors[] = "$id: probe.paging.form is an address with {n}"; }
            elseif (str_replace('{n}', (string) ($g['n2'] ?? ''), $g['form']) !== ($c['probe']['next_page'] ?? null)) { $errors[] = "$id: probe.paging.form with n2 is not probe.next_page"; }
            elseif ((int) ($g['pages'] ?? 0) <= Coverage::PAGE_CAP + 1) { $errors[] = "$id: probe.paging has no page past the plan's page cap"; }
        }
        $p = (array) ($c['probed'] ?? []);
        if (!is_string($p['at'] ?? null)) { $errors[] = "$id: probed has no date (run bin/crawl-cases.php --probe)"; }
        if (!is_numeric($p['walk_quote']['credits_per_page'] ?? null)) { $errors[] = "$id: probed has no walk quote"; }
        if (!array_key_exists('in_scope_urls', (array) ($p['sitemap'] ?? []))) { $errors[] = "$id: probed has no sitemap count"; }
        if (!is_bool($p['robots']['allows']['listing'] ?? null)) { $errors[] = "$id: probed has no robots answer for the listing"; }
        elseif ($p['robots']['allows']['listing'] === false) { $errors[] = "$id: robots.txt does not allow its listing"; }
    }

    /** @param array<string, mixed> $c @param array<string, array<string, mixed>> $tc @param list<string> $errors */
    private static function validateControl(string $id, array $c, array $tc, array &$errors): void
    {
        if ((int) ($c['max_rows'] ?? 0) > 30) { $errors[] = "$id: a control asks for a small row target (30 or fewer)"; }
        $ref = (string) ($c['tool_choice'] ?? '');
        $r = $tc[$ref] ?? null;
        if ($r === null) { $errors[] = "$id: tool_choice names no request of the reference set"; return; }
        if (trim((string) $r['request']) !== trim((string) $c['request'])) { $errors[] = "$id: its request is not the reference set's $ref"; }
        $guard = array_filter((array) ($r['must_not'] ?? []), static fn(array $e): bool => ($e['scope'] ?? 'round') === 'pass' && ToolChoice::matches((string) $e['tool'], 'crawl') && ToolChoice::matches((string) $e['tool'], 'crawl:sitemap'));
        if ($guard === []) { $errors[] = "$id: the reference set's $ref has no pass-scoped must_not for every crawl tool"; }
    }

    /** Whether $url is within one of the include patterns, as the crawl API matches them (matches()). @param list<string> $patterns */
    public static function inLayouts(string $url, array $patterns): bool
    {
        foreach ($patterns as $p) {
            if (self::matches((string) $p, $url)) { return true; }
        }
        return false;
    }

    /**
     * Whether $url is within the include pattern $pattern as the crawl API matches it (the integration
     * note and its addenda of 2026-11-17), written here apart from the engine so a test holds the
     * engine's patterns to the API's rules: the whole path, case-sensitive; a pattern without a
     * wildcard is that exact path (`/guides/` is neither `/guides` nor `/guides/intro`); `*` stays
     * inside one path segment and may be part of one (`page-*.html`: quoted live, 2026-11-17); `**`
     * covers any depth, and `/x/**` the section `/x` itself too; a pattern without `?` ignores the
     * query, one with `?` is matched against path and query.
     */
    public static function matches(string $pattern, string $url): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        $subject = str_contains($pattern, '?') ? $path . '?' . (string) (parse_url($url, PHP_URL_QUERY) ?? '') : $path;
        $re = '';
        for ($i = 0, $n = strlen($pattern); $i < $n; $i++) {
            if (substr($pattern, $i, 3) === '/**') { $re .= '(?:/.*)?'; $i += 2; continue; }
            if (substr($pattern, $i, 2) === '**') { $re .= '.*'; $i++; continue; }
            $re .= $pattern[$i] === '*' ? '[^/]*' : preg_quote($pattern[$i], '#');
        }
        return preg_match('#^' . $re . '$#', $subject) === 1;
    }

    /** A page's visible text, one space between words (its scripts and styles left out), for a stated total. */
    public static function pageText(string $html): string
    {
        $out = '';
        $at = 0;
        $lower = strtolower($html);
        while (($open = self::nextBlock($lower, $at)) !== null) {
            [$start, $tag] = $open;
            $out .= substr($html, $at, $start - $at) . ' ';
            $end = strpos($lower, "</$tag", $start);
            if ($end === false) { $at = strlen($html); break; }
            $close = strpos($lower, '>', $end);
            $at = $close === false ? strlen($html) : $close + 1;
        }
        $out .= substr($html, $at);
        // Each tag a space (adjacent block elements are separate words, as a browser shows them), then the entities.
        $text = str_replace("\u{00A0}", ' ', html_entity_decode((string) preg_replace('/<[^>]*>/', ' ', $out), ENT_QUOTES | ENT_HTML5));
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /** @return ?array{0: int, 1: string} the next <script or <style at or after $at */
    private static function nextBlock(string $lower, int $at): ?array
    {
        $best = null;
        foreach (['script', 'style'] as $tag) {
            $p = $at;
            while (($p = strpos($lower, "<$tag", $p)) !== false) {
                $after = $lower[$p + strlen($tag) + 1] ?? '>';
                if ($after === '>' || ctype_space($after)) { break; }
                $p++;
            }
            if ($p !== false && ($best === null || $p < $best[0])) { $best = [$p, $tag]; }
        }
        return $best;
    }

    /**
     * One case's verdict from its passes with the crawl tool off and on (lists of the same length,
     * one pass of each per pair). A pass is the evaluation's measures (ToolEval::measures: kept,
     * credits, seconds, tools: the pass's tool ledger, tool id => {calls, kept, credits}) plus the
     * hand sample: `sampled` rows checked, `sample_right` of them right (the right kind, in scope,
     * every value as its source page writes it), and `replay_exact` for a crawl-on pass.
     *
     * Right rows are the kept rows times the sample's precision. A crawl case's recall is its right
     * rows over the rows it can reach (the known total, or the row target when lower). A crawl case
     * gains when the crawl ran (its expected tool kept a row in a crawl-on pass) and the pairs' mean
     * right rows rise by the threshold, at no worse precision, credits per right row and time. A
     * control holds when no crawl tool appears in any crawl-on pass's ledger and no credit went to one.
     *
     * @param array<string, mixed> $case one entry of the registry
     * @param list<array<string, mixed>> $off
     * @param list<array<string, mixed>> $on
     * @param array<string, int|float> $t the registry's success.thresholds
     * @return array<string, mixed>
     */
    public static function verdict(array $case, array $off, array $on, array $t): array
    {
        if ($off === [] || count($off) !== count($on)) { throw new \InvalidArgumentException('a verdict needs pairs: as many passes off as on'); }
        $crawlOn = static function (array $pass): array {
            $out = ['calls' => 0, 'kept' => 0, 'credits' => 0.0];
            foreach ((array) ($pass['tools'] ?? []) as $tool => $s) {
                if (!in_array((string) $tool, self::CRAWL_TOOLS, true)) { continue; }
                $out['calls'] += (int) ($s['calls'] ?? 0);
                $out['kept'] += (int) ($s['kept'] ?? 0);
                $out['credits'] += (float) ($s['credits'] ?? 0);
            }
            return $out;
        };
        $side = static function (array $passes) use ($case): array {
            $right = $kept = $credits = $seconds = $sampled = $sampleRight = 0.0;
            foreach ($passes as $p) {
                $k = (int) ($p['kept'] ?? 0);
                $s = (int) ($p['sampled'] ?? 0);
                $precision = $s > 0 ? (int) ($p['sample_right'] ?? 0) / $s : ($k > 0 ? null : 1.0);
                if ($precision === null) { throw new \InvalidArgumentException("{$case['id']}: a pass with kept rows needs its hand sample"); }
                $right += $k * $precision;
                $kept += $k;
                $credits += (float) ($p['credits'] ?? 0);
                $seconds += (float) ($p['seconds'] ?? 0);
                $sampled += $s;
                $sampleRight += (int) ($p['sample_right'] ?? 0);
            }
            $n = count($passes);
            return ['right' => round($right / $n, 1), 'kept' => round($kept / $n, 1), 'credits' => round($credits / $n, 1), 'seconds' => round($seconds / $n, 1),
                'precision' => $sampled > 0 ? round($sampleRight / $sampled, 3) : null,
                'credits_per_right_row' => $right > 0 ? round($credits / $right, 2) : null];
        };
        $a = $side($off);
        $b = $side($on);
        $crawl = array_map($crawlOn, $on);
        $crawlKept = array_sum(array_column($crawl, 'kept'));
        $crawlCalls = array_sum(array_column($crawl, 'calls'));
        $crawlCredits = array_sum(array_column($crawl, 'credits'));
        $out = ['id' => $case['id'], 'role' => $case['role'], 'off' => $a, 'on' => $b, 'crawl' => ['calls' => $crawlCalls, 'kept' => $crawlKept, 'credits' => $crawlCredits]];
        $replayed = array_reduce($on, static fn(bool $ok, array $p): bool => $ok && !empty($p['replay_exact']), true);
        if (($case['role'] ?? '') === 'control') {
            $checks = ['no_crawl_read' => $crawlCalls === 0, 'no_crawl_credits' => $crawlCredits == 0.0, 'replay_exact' => $replayed];
            return $out + ['checks' => $checks, 'holds' => !in_array(false, $checks, true)];
        }
        $reach = max(1, min((int) ($case['known_total']['value'] ?? 0) ?: PHP_INT_MAX, (int) $case['max_rows']));
        $out['reach'] = $reach;
        $out['recall'] = ['off' => round($a['right'] / $reach, 3), 'on' => round($b['right'] / $reach, 3)];
        $gain = $b['right'] - $a['right'];
        $out['gain'] = round($gain, 1);
        $ratio = static fn(?float $x, ?float $y): ?float => $x !== null && $y !== null && $y > 0 ? $x / $y : null;
        $cpr = $ratio($b['credits_per_right_row'], $a['credits_per_right_row']);
        $secs = $ratio($b['seconds'], $a['seconds']);
        $checks = [
            'crawl_ran' => $crawlKept > 0,
            'gain' => $gain >= max((float) $t['min_gain_rows'], (float) $t['min_gain_share'] * $reach),
            'precision' => $b['precision'] !== null && $b['precision'] >= (float) $t['min_precision'] && ($a['precision'] === null || $b['precision'] >= $a['precision'] - (float) $t['max_precision_drop']),
            'credits_per_right_row' => $cpr === null ? $a['credits_per_right_row'] === null : $cpr <= (float) $t['max_credits_per_right_row_ratio'],
            'seconds' => $secs === null || $secs <= (float) $t['max_seconds_ratio'],
            'replay_exact' => $replayed,
        ];
        // No harm: the same checks without the gain and the crawl having run.
        $harmless = $checks['precision'] && $gain >= -max((float) $t['min_gain_rows'], (float) $t['min_gain_share'] * $reach) && $checks['replay_exact'];
        return $out + ['checks' => $checks, 'gains' => !in_array(false, $checks, true), 'harmless' => $harmless];
    }

    private static function bare(string $host): string
    {
        $h = strtolower($host);
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}
