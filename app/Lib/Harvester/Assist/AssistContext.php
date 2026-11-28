<?php
namespace App\Lib\Harvester\Assist;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Service\{CommandFeed, LogRedactor, LogView, PlanCard, RunService, Workbook};

/**
 * What an answer to a question about a search sees (AnswerPrompt): the search as the page shows it, and nothing else.
 *
 *   plan     the plan card's lines (PlanCard), key => text: the request, one row, the columns, the place, how many rows, the
 *            planned sources (each search or page with the tool that runs it, its words and place: PlanSources), each of their
 *            tools with what it is and its provider (ToolNames, from the tool knowledge base), how it reads (the provider and
 *            the AI models, as configured: PlanReading), the sites it skips, the rules rows are kept by, the planner's changes
 *            after a run, the notes
 *   runs     one line a run, in the feed's words (CommandFeed): how it stands, its rows, how many complete, its spend, its end
 *   log      the newest lines of the newest run (LogView, made safe as the Log makes them: LogRedactor)
 *   columns  the search's columns (Workbook::columns)
 *   counts   found (not cut), complete, kept, cut, runs
 *   filled   each column's found rows with a value
 *   rows     the newest found rows, each cell cut to CELL characters
 *   sources  the sites the found rows came from, with how many rows each, the most first, at most SOURCES of them
 *   spend    what the search spent so far and per found row, in the page's own words (Workbook::state's spend and perRow):
 *            a figure the person asks for is given ready, never left to the model's arithmetic
 *
 * Bounded: its JSON, as the prompt writes it (JSON_FLAGS), is at most MAX_CHARS bytes, the rows going first (the oldest of
 * them), then the log's lines (its oldest), then the long plan lines, the oldest runs and the columns past the first ones.
 */
final class AssistContext
{
    public const MAX_CHARS = 16000;
    public const ROWS = 25;
    public const LOG_LINES = 60;
    /** How its size is measured: as the prompt writes JSON (AnswerPrompt's rows). */
    public const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** The longest cell of a row, a log line, and a plan line once the rows and the log are gone, in characters. */
    private const CELL = 80;
    private const LINE = 240;
    private const PLAN_LINE = 600;
    /** The most sites listed, and the most runs and columns kept when nothing else is left to drop. */
    private const SOURCES = 10;
    private const RUNS_KEPT = 10;
    private const COLUMNS_KEPT = 40;

    /** @param ?ToolNames $tools what each tool of a plan is (null: this install's, ToolNames::installed, read when first needed) */
    public function __construct(private readonly RunService $svc, private ?ToolNames $tools = null) {}

    /**
     * @param array<string, mixed> $state Workbook::state()
     * @return array{plan: array<string, string>, runs: list<string>, log: list<string>, columns: list<string>, counts: array<string, int>, filled: array<string, int>, rows: list<array<string, string>>, sources: list<string>, spend: array<string, string>}
     */
    public function of(Dataset $ds, array $state): array
    {
        $columns = Workbook::columns($ds);
        $all = $this->svc->rows($ds->id, ['includeCut' => true]);
        $found = array_values(array_filter($all, static fn(DatasetRow $r): bool => $r->reviewState !== 'cut'));
        $feed = CommandFeed::items($this->svc, $ds, $state);
        $runs = array_values(array_filter($feed, static fn(array $it): bool => $it['type'] === 'run'));

        $complete = 0;
        $filled = array_fill_keys($columns, 0);
        foreach ($found as $r) {
            if (Workbook::gridRow($r, $columns)['complete']) { $complete++; }
            foreach ($columns as $c) { if (self::cell($r->fields[$c] ?? null) !== '') { $filled[$c]++; } }
        }
        $context = [
            'plan' => $this->plan($ds, $state),
            'runs' => array_map(self::runLine(...), $runs),
            'log' => $this->log($ds, $runs),
            'columns' => $columns,
            'counts' => ['found' => count($found), 'complete' => $complete, 'kept' => count(array_filter($found, static fn(DatasetRow $r): bool => $r->reviewState === 'kept')),
                'cut' => count($all) - count($found), 'runs' => count($runs)],
            'filled' => $filled,
            'rows' => self::newest($found, $columns),
            'sources' => self::sources($found),
            'spend' => self::spend($state),
        ];
        return self::bounded($context);
    }

    /**
     * What the search spent, as the page says it: in all so far, and per row found (rows cut are none), the empty ones left out.
     * @param array<string, mixed> $state @return array<string, string>
     */
    private static function spend(array $state): array
    {
        $spend = is_array($state['spend'] ?? null) ? $state['spend'] : [];
        return array_filter([
            'so far' => trim((string) ($spend['searchText'] ?? '')),
            'per row found' => trim((string) ($state['perRow'] ?? '')),
        ], static fn(string $v): bool => $v !== '');
    }

    /** Whether the search keeps a note in the words $words (one saved and not deleted). */
    public function hasNote(string $datasetId, string $words): bool
    {
        foreach ($this->svc->steeringNotes($datasetId) as $n) { if (trim((string) ($n['text'] ?? '')) === trim($words)) { return true; } }
        return false;
    }

    /** The plan card's lines, key => text, the empty ones left out. @return array<string, string> */
    private function plan(Dataset $ds, array $state): array
    {
        try { $plan = $this->svc->getPlan($ds->id); } catch (\RuntimeException) { $plan = null; }
        $card = PlanCard::build($ds, $plan, $state, $this->svc->steeringProfile($ds->id));
        $lines = PlanCard::lines($card);
        $this->tools ??= ToolNames::installed();
        // Each tool the sources use, once: what it is and its provider (the sources line names each source's tool by its short name).
        $tools = [];
        foreach ((array) $card['sources'] as $s) {
            $id = (string) ($s['tool'] ?? '');
            if ($id !== '' && !isset($tools[$id]) && ($said = $this->tools->tool($id)) !== '') { $tools[$id] = $said; }
        }
        $notes = array_slice(array_values(array_filter(array_map(static fn(array $n): string => trim((string) ($n['text'] ?? '')), $this->svc->steeringNotes($ds->id)), 'strlen')), -5);
        $adjusted = is_array($card['adjusted'] ?? null) ? trim($card['adjusted']['when'] . ': ' . implode('; ', $card['adjusted']['items']), ': ') : '';
        $out = [
            'request' => $card['request'],
            'one row' => $lines['row'],
            'columns' => $lines['columns'],
            'where' => $lines['where'] !== '' ? $lines['where'] : 'anywhere',
            'how many rows' => (int) $card['rows'] > 0 ? 'at most ' . (int) $card['rows'] : 'no cap',
            'planned sources' => str_replace("\n", '; ', $lines['sources']),
            'tools' => implode('; ', array_values($tools)),
            'reading' => implode('; ', (array) $card['reading']),
            'sites skipped' => $lines['skipped'],
            'keep' => implode('; ', array_column($card['keep'], 'text')),
            'changed after a run' => $adjusted,
            'notes' => implode('; ', $notes),
        ];
        return array_filter($out, static fn(string $v): bool => trim($v) !== '');
    }

    /** One run in the feed's words: "Run 1: done, 12 rows, 6 complete, spent 300 credits. Reached its row limit." */
    private static function runLine(array $it): string
    {
        $how = $it['live'] ? 'running, ' . $it['rows'] . ' new rows so far' : $it['state'] . ', ' . $it['rows'] . ' rows, ' . $it['complete'] . ' complete';
        $spend = trim((string) ($it['spend'] ?? ''));
        $end = $it['live'] ? '' : trim((string) ($it['end'] ?? ''));
        return 'Run ' . (int) $it['n'] . ': ' . $how . ($spend !== '' ? ', spent ' . $spend : '') . ($end !== '' ? '. ' . rtrim($end, '.') . '.' : '');
    }

    /**
     * The newest run's newest lines, oldest first, made safe to show (LogRedactor), each cut to LINE characters.
     * @param list<array<string, mixed>> $runs the feed's run items, oldest first @return list<string>
     */
    private function log(Dataset $ds, array $runs): array
    {
        $newest = $runs !== [] ? (string) end($runs)['id'] : '';
        if ($newest === '') { return []; }
        $redactor = LogRedactor::forViewer($ds);
        $events = LogView::forSearch($this->svc, $ds, null, self::LOG_LINES, $newest)['events'];
        return array_values(array_filter(array_map(static fn(array $e): string => mb_substr(trim(LogView::kind($e) . ' ' . $redactor->line(trim((string) ($e['message'] ?? '')))), 0, self::LINE), $events), 'strlen'));
    }

    /**
     * The newest ROWS found rows, newest first, each column => its cell cut to CELL characters.
     * @param list<DatasetRow> $found @param list<string> $columns @return list<array<string, string>>
     */
    private static function newest(array $found, array $columns): array
    {
        $out = [];
        foreach (array_slice(array_reverse(Workbook::arrivalOrder($found)), 0, self::ROWS) as $r) {
            $row = [];
            foreach ($columns as $c) { $row[$c] = mb_substr(self::cell($r->fields[$c] ?? null), 0, self::CELL); }
            $out[] = $row;
        }
        return $out;
    }

    /** The sites the rows came from, "host: N rows", the most first, at most SOURCES. @param list<DatasetRow> $found @return list<string> */
    private static function sources(array $found): array
    {
        $hosts = [];
        foreach ($found as $r) {
            $seen = [];
            foreach ([...$r->sources, $r->source] as $s) {
                $host = is_array($s) ? self::host($s) : '';
                if ($host !== '' && !isset($seen[$host])) { $seen[$host] = true; $hosts[$host] = ($hosts[$host] ?? 0) + 1; }
            }
        }
        uksort($hosts, static fn(string $a, string $b): int => ($hosts[$b] <=> $hosts[$a]) ?: strcmp($a, $b));
        return array_map(static fn(string $h, int $n): string => $h . ': ' . $n . ($n === 1 ? ' row' : ' rows'), array_keys(array_slice($hosts, 0, self::SOURCES, true)), array_slice($hosts, 0, self::SOURCES, true));
    }

    /** A source's host: its own, else its address's, without "www.". @param array<string, mixed> $s */
    private static function host(array $s): string
    {
        $host = is_string($s['host'] ?? null) && $s['host'] !== '' ? $s['host'] : (string) parse_url(is_string($s['url'] ?? null) ? $s['url'] : '', PHP_URL_HOST);
        return (string) preg_replace('/^www\./', '', mb_strtolower(trim($host)));
    }

    /** A cell as text: a list of values joined, anything else ''. */
    private static function cell(mixed $v): string
    {
        if (is_array($v)) { return implode(', ', array_filter(array_map(static fn($x): string => is_scalar($x) ? trim((string) $x) : '', $v), 'strlen')); }
        return is_scalar($v) ? trim((string) preg_replace('/\s+/u', ' ', (string) $v)) : '';
    }

    /**
     * $c kept to MAX_CHARS of JSON, as the prompt writes it (JSON_FLAGS): the oldest of its rows go first, then the oldest of its
     * log lines, then its plan lines are cut, its oldest runs and its columns past the first COLUMNS_KEPT go (with their counts).
     * @param array<string, mixed> $c @return array<string, mixed>
     */
    private static function bounded(array $c): array
    {
        $over = static fn(array $c): bool => strlen((string) json_encode($c, self::JSON_FLAGS)) > self::MAX_CHARS;
        while ($over($c) && $c['rows'] !== []) { array_pop($c['rows']); }
        while ($over($c) && $c['log'] !== []) { array_shift($c['log']); }
        if ($over($c)) { $c['plan'] = array_map(static fn(string $v): string => mb_substr($v, 0, self::PLAN_LINE), $c['plan']); }
        if ($over($c)) { $c['runs'] = array_slice($c['runs'], -self::RUNS_KEPT); }
        if ($over($c)) {
            $c['columns'] = array_slice($c['columns'], 0, self::COLUMNS_KEPT);
            $c['filled'] = array_intersect_key($c['filled'], array_flip($c['columns']));
            $c['plan'] = array_map(static fn(string $v): string => mb_substr($v, 0, self::CELL), $c['plan']);
        }
        while ($over($c) && $c['sources'] !== []) { array_pop($c['sources']); }
        return $c;
    }
}
