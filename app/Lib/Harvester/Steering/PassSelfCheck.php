<?php
namespace App\Lib\Harvester\Steering;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\Normalizer;
use App\Lib\Harvester\Enrich\RowPages;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Llm\SpendProbe;

/**
 * The planner's self-check after a search's first pass. summarize() reads the pass: how filled
 * each column is, what each host gave for the pages read, the share of rows outside the search's
 * location, and the searches that found nothing. candidates() names what could be fixed, from
 * those numbers alone:
 * - a host most of whose rows are outside the location, or an open host that read pages and
 *   added nothing: read it last (`lower_host`);
 * - a weak column most of a host's rows lack while they link their own page: read it from those
 *   pages (`detail_fields`);
 * - weak columns: searches aimed at them (`add_queries`; written by the LLM only).
 *
 * propose() asks the LLM (one structured call) to pick at most MAX_ADJUSTMENTS of them and write
 * the searches. Whatever it answers is bounded: a host or field it names must be one of the
 * findings, a search the plan already has is dropped, at most MAX_QUERIES searches, nothing else.
 * Without an LLM, or when the call fails, the strongest findings are taken as they are (no new
 * searches). Nothing to fix: no adjustment and no LLM call.
 *
 * Nothing here spends or changes anything: SelfCheck applies the result within the search's caps.
 */
final class PassSelfCheck
{
    public const MAX_ADJUSTMENTS = 3;
    public const MAX_QUERIES = 5;
    /** A column filled on fewer rows than this share is weak. */
    public const WEAK_FILL = 0.5;
    /** Pages an open host reads with nothing added before it counts as dry. */
    public const DRY_PAGES = 3;
    /** Rows a host needs before its share outside the location counts. */
    public const MIN_HOST_ROWS = 3;
    /** Share of a host's rows outside the location above which it is read last. */
    public const OFF_TARGET_SHARE = 0.5;
    /** Rows of a host lacking a weak column (and linking their own page) before its pages are read for it. */
    public const MIN_MISSING = 3;
    /** Longest search kept, in characters. */
    private const MAX_QUERY_CHARS = 150;

    private const KINDS = ['lower_host', 'detail_fields', 'add_queries'];

    public function __construct(private readonly ?Llm $llm = null, private readonly string $model = '') {}

    /**
     * @param list<DatasetRow> $rows the dataset's rows (cut ones left out by the caller)
     * @param array $frontier the stored frontier (Frontier::toArray)
     * @param array $relevance dataset stats.relevance (RelevanceCuts), or [] when not checked
     * @param list<string> $queries the plan's searches
     * @return array{rows: int, fill: array<string,int>, weak_fields: list<string>, hosts: list<array>, queries: list<array>,
     *     dry_queries: list<string>, off_target_share: float, location: ?string, plan_queries: list<string>}
     */
    public static function summarize(array $schema, array $rows, array $frontier, array $relevance, array $queries): array
    {
        $n = count($rows);
        $fill = [];
        foreach ($schema as $f) {
            [$name] = Normalizer::describe($f);
            if ($name === '') { continue; }
            $filled = count(array_filter($rows, static fn(DatasetRow $r): bool => RowPages::isVerified($r, $name)));
            $fill[$name] = $n > 0 ? (int) round($filled / $n * 100) : 0;
        }
        $weak = array_keys(array_filter($fill, static fn(int $pct): bool => $pct < self::WEAK_FILL * 100));

        $lowered = (array) ($frontier['lowered'] ?? []);
        $detail = (array) ($frontier['hosts'] ?? []);
        $hosts = [];
        foreach (Frontier::hostTotals($frontier) as $h) {
            if ($h['host'] === '') { continue; }
            $bare = self::bare($h['host']);
            $d = (array) ($detail[$bare] ?? []);
            $r = (array) ($relevance['hosts'][$bare] ?? $relevance['hosts'][$h['host']] ?? []);
            $hosts[] = [
                'host' => $bare, 'state' => $h['state'], 'pages' => $h['pages'], 'new' => $h['new'], 'merged' => $h['merged'], 'credits' => $h['credits'],
                'rows' => (int) ($r['rows'] ?? 0), 'out' => (int) ($r['out'] ?? 0),
                'detail_links' => (int) ($d['detail'] ?? 0), 'missing' => array_map('intval', (array) ($d['missing'] ?? [])),
                'detail_fields' => array_values(array_unique(array_merge((array) ($d['detail_fields'] ?? []), (array) ($d['held'] ?? [])))),
                'dropped' => array_values((array) ($d['dropped'] ?? [])),
                'lowered' => isset($lowered[$bare]),
            ];
        }

        // Each search with what it and the listings it led to found.
        $byId = [];
        $found = [];
        foreach ((array) ($frontier['cursors'] ?? []) as $c) {
            if (!is_array($c)) { continue; }
            $id = (string) ($c['id'] ?? '');
            $byId[$id] = $c;
            $add = (int) ($c['new_entities'] ?? 0) + (int) ($c['merged'] ?? 0);
            $found[$id] = ($found[$id] ?? 0) + $add;
            $parent = (string) ($c['parent'] ?? '');
            if ($parent !== '') { $found[$parent] = ($found[$parent] ?? 0) + $add; }
        }
        $searches = [];
        foreach ($byId as $id => $c) {
            if (!in_array($c['kind'] ?? '', [Cursor::SERP_QUERY, Cursor::MAPS_QUERY, Cursor::JOBS_QUERY, Cursor::SITE_SEARCH], true)) { continue; }
            if ((int) ($c['pages_read'] ?? 0) === 0) { continue; }
            $searches[] = ['query' => (string) $c['value'], 'kind' => (string) $c['kind'], 'pages' => (int) $c['pages_read'], 'found' => $found[$id] ?? 0];
        }
        $dry = array_values(array_unique(array_column(array_filter($searches, static fn(array $q): bool => $q['found'] === 0), 'query')));

        $out = (int) ($relevance['out'] ?? 0);
        return [
            'rows' => $n,
            'fill' => $fill,
            'weak_fields' => array_values(array_map('strval', $weak)),
            'hosts' => $hosts,
            'queries' => $searches,
            'dry_queries' => $dry,
            'off_target_share' => $n > 0 ? round($out / $n, 3) : 0.0,
            'location' => isset($relevance['location']) ? (string) $relevance['location'] : null,
            'plan_queries' => array_values(array_map('strval', $queries)),
        ];
    }

    /**
     * What could be fixed, strongest first: hosts mostly outside the location, columns to read
     * from a host's own pages, dry open hosts, then searches for weak columns.
     *
     * @return list<array{kind: string, host?: string, fields?: list<string>, why: string, rank: int}>
     */
    public static function candidates(array $summary): array
    {
        $out = [];
        $loc = (string) ($summary['location'] ?? '');
        foreach ($summary['hosts'] as $h) {
            if ($h['lowered'] || $h['rows'] < self::MIN_HOST_ROWS || $h['out'] / max(1, $h['rows']) <= self::OFF_TARGET_SHARE) { continue; }
            $out[] = ['kind' => 'lower_host', 'host' => $h['host'], 'why' => "{$h['out']} of {$h['rows']} rows outside " . ($loc !== '' ? $loc : 'the location'), 'rank' => 0];
        }
        foreach ($summary['hosts'] as $h) {
            if ($h['detail_links'] === 0) { continue; }
            $fields = [];
            foreach ($summary['weak_fields'] as $f) {
                if (($h['missing'][$f] ?? 0) >= self::MIN_MISSING && !in_array($f, $h['detail_fields'], true) && !in_array($f, $h['dropped'], true)) { $fields[] = $f; }
            }
            if ($fields !== []) {
                $missing = max(array_map(static fn(string $f): int => (int) ($h['missing'][$f] ?? 0), $fields));
                $out[] = ['kind' => 'detail_fields', 'host' => $h['host'], 'fields' => $fields, 'why' => "$missing of its rows lack " . implode(', ', $fields) . ' and link their own page', 'rank' => 1, 'weight' => $missing];
            }
        }
        foreach ($summary['hosts'] as $h) {
            if ($h['lowered'] || $h['state'] !== Cursor::OPEN || $h['pages'] < self::DRY_PAGES || $h['new'] + $h['merged'] > 0) { continue; }
            if (in_array($h['host'], array_column(array_filter($out, static fn($c) => $c['kind'] === 'lower_host'), 'host'), true)) { continue; }
            $out[] = ['kind' => 'lower_host', 'host' => $h['host'], 'why' => "read {$h['pages']} pages, added nothing", 'rank' => 2, 'weight' => $h['pages']];
        }
        if ($summary['weak_fields'] !== []) {
            $out[] = ['kind' => 'add_queries', 'fields' => $summary['weak_fields'], 'why' => implode(', ', $summary['weak_fields']) . ' filled on few rows', 'rank' => 3];
        }
        usort($out, static fn(array $a, array $b): int => [$a['rank'], -($a['weight'] ?? 0)] <=> [$b['rank'], -($b['weight'] ?? 0)]);
        return array_map(static function (array $c): array { unset($c['weight']); return $c; }, $out);
    }

    /**
     * At most MAX_ADJUSTMENTS adjustments for the next passes, bounded to the findings.
     *
     * @return array{adjustments: list<array{kind: string, host?: string, fields?: list<string>, queries?: list<string>, why: string}>,
     *     candidates: list<array>, used_llm: bool, error?: string, llm_usd?: float} error: why the LLM's answer is missing;
     *     llm_usd: the LLM call's estimated cost
     * @param array{one_row_is?: string, in_scope?: string, relation?: array, steering?: array} $search what the search is for and the
     *        person's steering (relation_direction on: SelfCheck::searchContext); [] asks as before
     */
    public function propose(string $objective, array $summary, array $search = []): array
    {
        $candidates = self::candidates($summary);
        if ($candidates === []) {
            return ['adjustments' => [], 'candidates' => [], 'used_llm' => false];
        }
        if ($this->llm !== null) {
            $search = array_filter($search, static fn($v): bool => $v !== '' && $v !== []);
            $user = "PASS 1:\n" . json_encode([
                'objective' => $objective,
            ] + ($search !== [] ? ['search' => $search] : []) + [
                'summary' => array_diff_key($summary, ['plan_queries' => true]),
                'current_searches' => $summary['plan_queries'],
                'findings' => array_map(static fn(array $c): array => array_diff_key($c, ['rank' => true]), $candidates),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            // What the call costs: the usage the API reported for it, at the model's rates (a failed answer it gave was billed too).
            $probe = SpendProbe::start();
            try {
                $answer = $this->llm->extract(self::schema(), [
                    ['role' => 'system', 'content' => self::SYSTEM . ($search !== [] ? ' ' . self::SEARCH_RULES : '')],
                    ['role' => 'user', 'content' => $user],
                ], ['model' => $this->model]);
                return ['adjustments' => self::bound((array) ($answer['adjustments'] ?? []), $candidates, $summary), 'candidates' => $candidates, 'used_llm' => true,
                    'llm_usd' => $probe->stop()];
            } catch (\Throwable $e) {
                $error = $e::class . ': ' . $e->getMessage();
                $spent = $probe->stop();
            }
        }
        $fallback = array_values(array_filter($candidates, static fn(array $c): bool => $c['kind'] !== 'add_queries'));
        return ['adjustments' => self::bound($fallback, $candidates, $summary), 'candidates' => $candidates, 'used_llm' => false]
            + (isset($error) ? ['error' => $error, 'llm_usd' => $spent ?? 0.0] : []);
    }

    /** The steer note the user sees: "Adjusted after pass N: …". */
    public static function note(int $pass, array $adjustments): string
    {
        $parts = [];
        foreach ($adjustments as $a) {
            $parts[] = match ($a['kind']) {
                'lower_host' => "{$a['host']} is read last ({$a['why']})",
                'detail_fields' => implode(', ', $a['fields']) . (count($a['fields']) === 1 ? ' is' : ' are') . " read from {$a['host']}'s own pages",
                'add_queries' => 'added ' . count($a['queries']) . (count($a['queries']) === 1 ? ' search (' : ' searches (') . implode(', ', $a['queries']) . ')',
                default => '',
            };
        }
        return "Adjusted after pass $pass: " . implode('; ', array_filter($parts)) . '.';
    }

    private const SYSTEM = 'You check the first pass of a web data search and choose how its next passes should change. '
        . 'You get the pass summary (how filled each column is, what each source host gave for the pages read, the share of rows '
        . 'outside the requested location, the searches that found nothing) and the findings computed from it. '
        . 'Choose at most 3 adjustments, only from the findings: lower_host (read that host last; it stays readable), '
        . 'detail_fields (read those weak columns from that host\'s own pages), add_queries (at most 5 new web searches aimed at the '
        . 'weak columns or at places the rows do not cover yet, in the language of the current searches; never repeat a current search). '
        . 'Never invent a host or a column. Prefer fewer adjustments; none when the findings do not matter for the objective. '
        . 'why: a few plain words saying what in the summary calls for it.';

    /** What the self-check is told when it is given what the search is for (relation_direction on). */
    private const SEARCH_RULES = 'The search block says what ONE row is (one_row_is), what makes it in scope, the relation the rows are asked by '
        . 'when there is one, and the person\'s steering (their own notes, as written, and the guidance read from them). Every search you add '
        . 'looks for that kind of row and follows the steering; for a relation whose direction is "other_kind" (the subject\'s customers, '
        . 'users, buyers or leads) never add a search for the subject\'s own kind (its category with tools, providers, platforms, '
        . 'services, founders or teams): those find its rivals.';

    private static function schema(): array
    {
        return ['type' => 'object', 'properties' => ['adjustments' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'kind' => ['type' => 'string', 'enum' => self::KINDS],
            'host' => ['type' => 'string'],
            'fields' => ['type' => 'array', 'items' => ['type' => 'string']],
            'queries' => ['type' => 'array', 'items' => ['type' => 'string']],
            'why' => ['type' => 'string'],
        ], 'required' => ['kind', 'why']]]], 'required' => ['adjustments']];
    }

    /**
     * Keep only adjustments the findings allow, each host and kind once, at most MAX_ADJUSTMENTS.
     *
     * @param list<array> $proposed
     * @param list<array> $candidates
     * @return list<array>
     */
    private static function bound(array $proposed, array $candidates, array $summary): array
    {
        $lowerable = [];
        $readable = [];
        $whyOf = [];
        foreach ($candidates as $c) {
            if ($c['kind'] === 'lower_host') { $lowerable[$c['host']] = true; $whyOf['lower_host|' . $c['host']] = $c['why']; }
            if ($c['kind'] === 'detail_fields') { $readable[$c['host']] = $c['fields']; $whyOf['detail_fields|' . $c['host']] = $c['why']; }
        }
        $queriesAllowed = in_array('add_queries', array_column($candidates, 'kind'), true);
        $have = [];
        foreach ($summary['plan_queries'] as $q) { $have[mb_strtolower(trim($q))] = true; }

        $out = [];
        $seen = [];
        foreach ($proposed as $a) {
            if (count($out) >= self::MAX_ADJUSTMENTS) { break; }
            if (!is_array($a)) { continue; }
            $kind = (string) ($a['kind'] ?? '');
            $host = self::bare((string) ($a['host'] ?? ''));
            $why = mb_substr(trim((string) ($a['why'] ?? '')), 0, 200);
            if ($kind === 'lower_host' && isset($lowerable[$host]) && !isset($seen["$kind|$host"])) {
                $out[] = ['kind' => $kind, 'host' => $host, 'why' => $whyOf["$kind|$host"]];
            } elseif ($kind === 'detail_fields' && isset($readable[$host]) && !isset($seen["$kind|$host"])) {
                $fields = array_values(array_intersect(array_map('strval', (array) ($a['fields'] ?? [])), $readable[$host]));
                if ($fields === []) { continue; }
                $out[] = ['kind' => $kind, 'host' => $host, 'fields' => $fields, 'why' => $whyOf["$kind|$host"]];
            } elseif ($kind === 'add_queries' && $queriesAllowed && !isset($seen[$kind])) {
                $queries = [];
                foreach ((array) ($a['queries'] ?? []) as $q) {
                    $q = mb_substr(trim(preg_replace('/\s+/u', ' ', is_scalar($q) ? (string) $q : '') ?? ''), 0, self::MAX_QUERY_CHARS);
                    $k = mb_strtolower($q);
                    if ($q === '' || isset($have[$k])) { continue; }
                    $have[$k] = true;
                    $queries[] = $q;
                    if (count($queries) >= self::MAX_QUERIES) { break; }
                }
                if ($queries === []) { continue; }
                $out[] = ['kind' => $kind, 'queries' => $queries, 'why' => $why !== '' ? $why : implode(', ', $summary['weak_fields']) . ' filled on few rows'];
            } else {
                continue;
            }
            $seen[$kind . ($kind === 'add_queries' ? '' : "|$host")] = true;
        }
        return $out;
    }

    private static function bare(string $host): string
    {
        $h = strtolower(trim($host));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}
