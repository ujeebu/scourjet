<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\Dataset;

/**
 * What the Log shows (spec 2.4): the current search's lines, oldest first: its planning steps under "Planning"
 * (PlanningLog), then each run's events under "Run N" (a dataset from before searches: its newest run). The page
 * renders the latest LIMIT of them with itself (no extra request) and the live stream adds the rest; "Show earlier
 * lines" asks for the ones before a line ($before, "key:seq"), and Copy log for every one of them as text.
 */
final class LogView
{
    /** The lines a page or a "Show earlier lines" carries at once. */
    public const LIMIT = 400;
    /** The most lines Copy log copies. */
    public const COPY_MAX = 20000;

    /**
     * @return array{events:list<array>, runNos:array<string,int>, more:bool, planAfter:int}
     *         events (RunEvent::toArray, oldest first, each keyed by its runId), the run numbers on screen, whether
     *         earlier lines exist, and the last planning step's seq (-1: none), the stream's planning cursor
     */
    public static function forSearch(RunService $svc, Dataset $ds, ?string $before = null, int $limit = self::LIMIT, ?string $only = null): array
    {
        $runs = $svc->runs($ds->id);   // newest first
        $searchId = (string) ($ds->search['id'] ?? '');
        $passes = $ds->search === [] ? array_slice($runs, 0, 1)
            : array_values(array_filter($runs, static fn($r) => ($r->summary['search_id'] ?? null) === $searchId));
        // One run's lines only (the command center's "Show the log" on its block): no planning, no messages.
        if ($only !== null) { $passes = array_values(array_filter($runs, static fn($r) => $r->id === $only)); }
        $planning = $ds->search === [] || $only !== null ? [] : $svc->planningEvents($ds->id, $runs);
        $runLines = [];
        foreach (array_reverse($passes) as $r) {
            foreach ($svc->runEvents($r->id, 0) as $e) { $runLines[] = $e->toArray(); }
        }
        // A step that started and has its result is no line of its own; the one still going is the run's live line.
        $runLines = \App\Lib\Harvester\Campaign\StepStarted::history($runLines, \App\Lib\Harvester\Campaign\StepStarted::goingRuns((array) $ds->search, $passes));
        // The composer's messages of this search (AssistLog), each among the runs' lines where it was sent.
        $since = (string) ($ds->search['startedAt'] ?? '');
        $mine = $ds->search === [] || $only !== null ? [] : array_values(array_filter($svc->assistEvents($ds->id), static fn(array $e): bool => (string) ($e['ts'] ?? '') >= $since));
        $events = $planning;
        foreach ($runLines as $e) {
            while ($mine !== [] && (string) $mine[0]['ts'] < (string) ($e['ts'] ?? '')) { $events[] = array_shift($mine); }
            $events[] = $e;
        }
        foreach ($mine as $e) { $events[] = $e; }
        if ($before !== null && preg_match('/^([A-Za-z0-9_-]{1,80}):(\d{1,9})$/', $before, $m)) {
            $at = null;
            foreach ($events as $i => $e) {
                if ((string) $e['runId'] === $m[1] && (int) $e['seq'] === (int) $m[2]) { $at = $i; break; }
            }
            $events = $at === null ? [] : array_slice($events, 0, $at);
        }
        $more = count($events) > $limit;
        $all = $svc->runEvents(PlanningLog::runId($ds->id), 0);
        return [
            'events' => array_slice($events, -$limit),
            'runNos' => array_column(array_map(static fn($r): array => [$r->id, $r->cycle], $runs), 1, 0),
            'more' => $more,
            'planAfter' => $all === [] ? -1 : max(array_map(static fn($e): int => $e->seq, $all)),
        ];
    }

    /**
     * A line as Copy log puts it on the clipboard (the Log tab's own data-copy), its time in the reader's clock: $tzMinutes
     * east of UTC (the page sends its own; 0 says it in UTC).
     */
    public static function copyLine(array $e, LogRedactor $redactor, int $tzMinutes = 0): string
    {
        $cr = (float) ($e['credits'] ?? 0);
        $time = '';
        try {
            $zone = new \DateTimeZone(sprintf('%s%02d:%02d', $tzMinutes < 0 ? '-' : '+', intdiv(abs($tzMinutes), 60), abs($tzMinutes) % 60));
            $time = ($e['ts'] ?? '') === '' ? '' : (new \DateTimeImmutable((string) $e['ts']))->setTimezone($zone)->format('H:i:s');
        } catch (\Throwable) {}
        $ai = AssistLog::costOf((array) ($e['metrics'] ?? []));
        return trim($time . ' ' . self::kind($e) . ' ' . $redactor->line(trim((string) ($e['message'] ?? '')))
            . ($cr > 0 ? ' credits=+' . rtrim(rtrim(number_format($cr, 2, '.', ''), '0'), '.') : '') . ($ai !== '' ? ' AI: ' . $ai : ''));
    }

    /** A line's kind as the Log says it: "stage.type", or "you" for a composer message (AssistLog). */
    public static function kind(array $e): string
    {
        return AssistLog::isAssist((string) ($e['runId'] ?? '')) ? 'you' : trim(($e['stage'] ?? '') . '.' . ($e['type'] ?? ''), '.');
    }

    /** The heading a line's group gets: "Planning", "You", "Run 3", or "Run 3, continued" after a message cut into it. */
    public static function heading(string $key, ?int $runNo, bool $again): string
    {
        if (PlanningLog::isPlanning($key)) { return 'Planning'; }
        if (AssistLog::isAssist($key)) { return 'You'; }
        return ($runNo !== null ? FirstLook::runName($runNo) : 'Earlier run') . ($again ? ', continued' : '');
    }
}
