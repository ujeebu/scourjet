<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\{Dataset, Run};

/**
 * The rules the self-check adjusted after a search's first run (SelfCheck: stats.self_check, and the records of the
 * searches before it kept in stats.self_check_earlier), in plain words and placed on the runs as the screen numbers them
 * (Run::$cycle): the run it followed (N, its search's first) and the run that uses them first (M, the search's next run,
 * which looks for more rows with them). Nothing here asks the person for anything (no pop-up with OK).
 * - live(): while run M runs, the command center's line "Run M looks for more rows with rules adjusted after run N.";
 * - pending(): until run M starts, the plan card's "Rules adjusted after run N" with Undo (the current search's only);
 * - byRun(): Details, Runs: run M's entry says them for good, any search's that can be placed.
 *
 * What changed is said from the structured adjustments (changes()), in the columns' labels, never a column key: the same
 * change on several sites is one line. A record with only the engine's note (no adjustments) is read from the note.
 * Records the self-check left as proposals for the person (`proposed`) are not adjustments: their own card says them.
 */
final class AdjustedRules
{
    /** The stats key holding the records of the dataset's earlier searches (SelfCheck keeps one when the next search's comes). */
    public const EARLIER = 'self_check_earlier';
    /** How many earlier records are kept. */
    public const KEEP = 20;

    /**
     * The dataset's stats with $record as its self-check, the one it replaces kept among the earlier ones when it is another
     * search's and made adjustments (Details, Runs says them on their run for good). @return array<string, mixed>
     */
    public static function keep(array $stats, array $record): array
    {
        $old = $stats['self_check'] ?? null;
        if (is_array($old) && self::made($old) && (string) ($old['search_id'] ?? '') !== '' && ($old['search_id'] ?? null) !== ($record['search_id'] ?? null)) {
            $earlier = array_values(array_filter((array) ($stats[self::EARLIER] ?? []),
                static fn($r): bool => is_array($r) && ($r['search_id'] ?? null) !== $old['search_id']));
            $stats[self::EARLIER] = array_slice([...$earlier, $old], -self::KEEP);
        }
        return array_replace($stats, ['self_check' => $record]);
    }

    /**
     * While run M runs (or waits in the queue) in the current search: the line the command center shows in its block. Null
     * otherwise, and once the adjustments were undone (the run no longer uses them).
     *
     * @param list<Run> $runs the dataset's runs
     * @return ?array{runId: string, run: int, after: int, changes: list<string>}
     */
    public static function live(Dataset $ds, array $runs): ?array
    {
        $rec = self::current($ds);
        if ($rec === null || !empty($rec['undone']) || ($ds->search['status'] ?? '') !== 'running') { return null; }
        ['after' => $after, 'next' => $next] = self::place((string) $rec['search_id'], $runs);
        if ($after === null || $next === null || !in_array($next->status->value, ['running', 'queued'], true)) { return null; }
        $changes = self::changes($rec, $ds->schema);
        return $changes === [] ? null : ['runId' => $next->id, 'run' => $next->cycle, 'after' => $after, 'changes' => $changes];
    }

    /**
     * Before run M starts, the current search's adjustments for the plan card (with Undo, or that they were undone). Null
     * once run M has started, for an earlier search's record, and when nothing was adjusted.
     *
     * @param list<Run> $runs
     * @return ?array{after: ?int, changes: list<string>, undone: bool}
     */
    public static function pending(Dataset $ds, array $runs): ?array
    {
        $rec = self::current($ds);
        if ($rec === null) { return null; }
        ['after' => $after, 'next' => $next] = self::place((string) $rec['search_id'], $runs);
        if ($next !== null) { return null; }
        $changes = self::changes($rec, $ds->schema);
        return $changes === [] ? null : ['after' => $after, 'changes' => $changes, 'undone' => !empty($rec['undone'])];
    }

    /**
     * The current search's adjustments as Setup lists them, with their Undo while not undone, whether run M started or not.
     *
     * @param list<Run> $runs
     * @return ?array{after: ?int, changes: list<string>, undone: bool}
     */
    public static function ofSearch(Dataset $ds, array $runs): ?array
    {
        $rec = self::current($ds);
        if ($rec === null) { return null; }
        $changes = self::changes($rec, $ds->schema);
        return $changes === [] ? null : ['after' => self::place((string) $rec['search_id'], $runs)['after'], 'changes' => $changes, 'undone' => !empty($rec['undone'])];
    }

    /**
     * Details, Runs: each run M that ran with adjusted rules, by its id, with the run they were adjusted after and what
     * changed. A record undone before its run M started is none (that run ran as planned).
     *
     * @param list<Run> $runs
     * @return array<string, array{after: int, changes: list<string>}>
     */
    public static function byRun(Dataset $ds, array $runs): array
    {
        $out = [];
        foreach (self::records($ds) as $rec) {
            ['after' => $after, 'next' => $next] = self::place((string) $rec['search_id'], $runs);
            if ($after === null || $next === null) { continue; }
            if (!empty($rec['undone']) && !self::after((string) ($rec['undone_at'] ?? ''), (string) $next->startedAt)) { continue; }
            $changes = self::changes($rec, $ds->schema);
            if ($changes !== []) { $out[$next->id] = ['after' => $after, 'changes' => $changes]; }
        }
        return $out;
    }

    /**
     * Where a search's adjustments sit among the runs: the run the self-check followed (its search's first run, a first
     * look and a fill-only pass aside: neither is checked), by its number, and the search's next run after it (null while
     * it has not started).
     *
     * @param list<Run> $runs
     * @return array{after: ?int, next: ?Run}
     */
    public static function place(string $searchId, array $runs): array
    {
        if ($searchId === '') { return ['after' => null, 'next' => null]; }
        $mine = array_values(array_filter($runs, static fn(Run $r): bool => ($r->summary['search_id'] ?? null) === $searchId && !FirstLook::isPass($r)));
        usort($mine, static fn(Run $a, Run $b): int => $a->cycle <=> $b->cycle);
        foreach ($mine as $i => $r) {
            if (is_array($r->summary['fill'] ?? null)) { continue; }
            return ['after' => $r->cycle, 'next' => $mine[$i + 1] ?? null];
        }
        return ['after' => null, 'next' => null];
    }

    /** The line of run M while it runs: "Run 4 looks for more rows with rules adjusted after run 3." */
    public static function liveLine(int $run, ?int $after): string
    {
        return 'Run ' . $run . ' looks for more rows with rules adjusted after ' . self::runSaid($after) . '.';
    }

    /** The heading of the adjustments: "Rules adjusted after run 3". */
    public static function heading(?int $after): string
    {
        return 'Rules adjusted after ' . self::runSaid($after);
    }

    /**
     * What changed, a line each, in plain words, from the record's adjustments:
     * - detail_fields: "Location eligibility: read from each listing's own page on a.example and b.example"
     *   (a column read on several sites is one line; columns read on the same sites are said together);
     * - lower_host: "example.com is read last: 7 of 9 rows outside Casablanca";
     * - add_queries: "3 more web searches: a, b, c".
     * A record with no adjustments but its note (an older one) is read from the note.
     *
     * @param array<string, mixed> $rec a stats.self_check record
     * @param list<array<string, mixed>> $schema the dataset's columns
     * @return list<string>
     */
    public static function changes(array $rec, array $schema = []): array
    {
        $adjustments = array_values(array_filter((array) ($rec['adjustments'] ?? []), 'is_array'));
        if ($adjustments === []) { $adjustments = self::fromNote((string) ($rec['note'] ?? '')); }
        $labels = self::labels($schema);
        $parts = [];   // kind => its lines, in the order the kinds first come
        $read = [];    // column => its sites
        $lower = [];   // site => why
        $queries = [];
        foreach ($adjustments as $a) {
            $kind = (string) ($a['kind'] ?? '');
            $host = trim((string) ($a['host'] ?? ''));
            if ($kind === 'detail_fields' && $host !== '') {
                foreach ((array) ($a['fields'] ?? []) as $f) {
                    $f = trim((string) $f);
                    if ($f !== '' && !in_array($host, $read[$f] ?? [], true)) { $read[$f][] = $host; }
                }
            } elseif ($kind === 'lower_host' && $host !== '') {
                $lower[$host] ??= self::why((string) ($a['why'] ?? ''), $labels);
            } elseif ($kind === 'add_queries') {
                foreach ((array) ($a['queries'] ?? []) as $q) {
                    $q = trim((string) $q);
                    if ($q !== '' && !in_array($q, $queries, true)) { $queries[] = $q; }
                }
            } elseif ($kind === 'words' && trim((string) ($a['text'] ?? '')) !== '') {
                $parts['words'][] = self::upper(self::keysAsLabels(trim((string) $a['text']), $labels));
                continue;
            } else {
                continue;
            }
            $parts[$kind] ??= [];
        }
        if (isset($parts['detail_fields'])) {
            $bySites = [];
            foreach ($read as $f => $hosts) { $bySites[implode("\n", $hosts)][] = $f; }
            foreach ($bySites as $hosts => $fields) {
                $said = array_map(static fn(string $f): string => self::lower(self::label($f, $labels)), $fields);
                $parts['detail_fields'][] = self::upper(self::join($said)) . ': read from each listing\'s own page on ' . self::join(explode("\n", (string) $hosts));
            }
        }
        if (isset($parts['lower_host'])) {
            foreach ($lower as $host => $why) { $parts['lower_host'][] = $host . ' is read last' . ($why !== '' ? ': ' . $why : ''); }
        }
        if (isset($parts['add_queries']) && $queries !== []) {
            $n = count($queries);
            $parts['add_queries'][] = $n . ' more web ' . ($n === 1 ? 'search' : 'searches') . ': ' . implode(', ', $queries);
        }
        return array_values(array_merge(...array_values($parts)));
    }

    /**
     * The current search's record of adjustments made (not proposed), null when there is none: a record of an earlier
     * search is never the current one's, even while the current search has not been checked yet.
     *
     * @return ?array<string, mixed>
     */
    private static function current(Dataset $ds): ?array
    {
        $rec = (array) ($ds->stats['self_check'] ?? []);
        $search = (string) ($ds->search['id'] ?? '');
        return $search !== '' && ($rec['search_id'] ?? null) === $search && self::made($rec) ? $rec : null;
    }

    /** Every record of adjustments made the dataset keeps, the current slot's last; one per search. @return list<array<string, mixed>> */
    private static function records(Dataset $ds): array
    {
        $out = [];
        foreach ([...array_values((array) ($ds->stats[self::EARLIER] ?? [])), (array) ($ds->stats['self_check'] ?? [])] as $rec) {
            if (!is_array($rec) || !self::made($rec) || (string) ($rec['search_id'] ?? '') === '') { continue; }
            $out[(string) $rec['search_id']] = $rec;
        }
        return array_values($out);
    }

    /** The record says adjustments made: some, or an older record's note; never one whose changes wait as proposals. */
    private static function made(array $rec): bool
    {
        if (array_key_exists('proposed', $rec)) { return false; }
        return array_filter((array) ($rec['adjustments'] ?? []), 'is_array') !== [] || trim((string) ($rec['note'] ?? '')) !== '';
    }

    /**
     * An older record's note ("Adjusted after pass 1: website is read from a.example's own pages; b.example is read last (why);
     * added 2 searches (x, y).", PassSelfCheck::note) as the adjustments it says; a part it does not know is kept as words.
     *
     * @return list<array<string, mixed>>
     */
    private static function fromNote(string $note): array
    {
        $note = trim((string) preg_replace('/^Adjusted after (?:pass|run) \d+:\s*/u', '', trim($note)));
        $note = rtrim($note, '.');
        $out = [];
        foreach (preg_split('/;\s+/u', $note) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') { continue; }
            if (preg_match('/^(.+?) (?:is|are) read from (\S+?)\'s own pages$/u', $part, $m) === 1) {
                $out[] = ['kind' => 'detail_fields', 'host' => $m[2], 'fields' => array_map('trim', explode(',', $m[1]))];
            } elseif (preg_match('/^(\S+) is read last(?: \((.*)\))?$/u', $part, $m) === 1) {
                $out[] = ['kind' => 'lower_host', 'host' => $m[1], 'why' => $m[2] ?? ''];
            } elseif (preg_match('/^added \d+ searche?s? \((.*)\)$/u', $part, $m) === 1) {
                $out[] = ['kind' => 'add_queries', 'queries' => array_map('trim', explode(', ', $m[1]))];
            } else {
                // A part it does not know stays as written (changes() says its column keys as labels).
                $out[] = ['kind' => 'words', 'text' => $part];
            }
        }
        return $out;
    }

    /** Why a site is read last, in plain words: the engine's "read 3 pages, added nothing" says it as a person would. */
    private static function why(string $why, array $labels): string
    {
        $why = trim($why);
        if (preg_match('/^read (\d+) pages?, added nothing$/u', $why, $m) === 1) {
            return $m[1] . ((int) $m[1] === 1 ? ' page' : ' pages') . ' read, no new rows';
        }
        return self::keysAsLabels($why, $labels);
    }

    /**
     * The engine's words in a text said as the screen says them: any column key ("location_eligibility") as its label, lower
     * case ("location eligibility"), and a pass as a run.
     */
    private static function keysAsLabels(string $text, array $labels): string
    {
        $text = (string) preg_replace_callback('/\b[\p{Ll}\p{N}]+(?:_[\p{Ll}\p{N}]+)+\b/u',
            static fn(array $m): string => self::lower(self::label($m[0], $labels)), $text);
        return (string) preg_replace(['/\bpasses\b/u', '/\bpass\b/u'], ['runs', 'run'], $text);
    }

    /** @param list<array<string, mixed>> $schema @return array<string, string> column key => its label */
    private static function labels(array $schema): array
    {
        $out = [];
        foreach ($schema as $f) {
            $name = trim((string) (is_array($f) ? ($f['name'] ?? '') : ''));
            if ($name !== '') { $out[$name] = Workbook::label($name); }
        }
        return $out;
    }

    private static function label(string $key, array $labels): string
    {
        return $labels[$key] ?? Workbook::label($key);
    }

    /** "a", "a and b", "a, b and c". @param list<string> $items */
    private static function join(array $items): string
    {
        $items = array_values($items);
        if (count($items) <= 1) { return (string) ($items[0] ?? ''); }
        return implode(', ', array_slice($items, 0, -1)) . ' and ' . end($items);
    }

    private static function runSaid(?int $run): string
    {
        return $run !== null ? 'run ' . $run : 'the first run';
    }

    /** $a is at or after $b (two ISO times); false when either is unknown. */
    private static function after(string $a, string $b): bool
    {
        $ta = $a !== '' ? strtotime($a, \App\Lib\Clock::now()) : false;
        $tb = $b !== '' ? strtotime($b, \App\Lib\Clock::now()) : false;
        return $ta !== false && $tb !== false && $ta >= $tb;
    }

    /** A label inside a sentence: "Location eligibility" as "location eligibility"; "LinkedIn profile" and "URL" as written. */
    private static function lower(string $s): string
    {
        $first = (string) strtok($s, ' ');
        if (preg_match('/\p{Lu}/u', mb_substr($first, 1)) === 1) { return $s; }
        return mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }

    private static function upper(string $s): string
    {
        return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }
}
