<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Run, RunEvent, RunStage};
use App\Lib\Harvester\Repository\RunEventRepository;

/**
 * Planning's steps in the Log (spec 2.4, point 7): a search has no run while it plans, so the steps the workbook shows
 * ("Reading your request", "Choosing where to look", "Planning the first run", "Starting") are kept as events of the
 * dataset's own planning log (the run events store, under the id "planning-{dataset}"), each with the planning it
 * belongs to (its claim's token). The Log shows the latest planning before the first run of the search it made, under
 * "Planning": not for a search a Find more started (it was not planned), nor once the dataset was planned again.
 */
final class PlanningLog
{
    public const PREFIX = 'planning-';

    public static function runId(string $datasetId): string
    {
        return self::PREFIX . $datasetId;
    }

    public static function isPlanning(string $runId): bool
    {
        return str_starts_with($runId, self::PREFIX);
    }

    /** A planning step reached, as the workbook says it (SearchCopy::planStep). Never fails planning. */
    public static function note(?RunEventRepository $events, string $datasetId, string $token, string $stage): void
    {
        if ($events === null) { return; }
        try {
            $id = self::runId($datasetId);
            $events->append(new RunEvent(bin2hex(random_bytes(8)), $id, $events->nextSeq($id), gmdate('Y-m-d\TH:i:s\Z', Clock::now()),
                RunStage::Plan, 'progress', SearchCopy::planStep($stage)['label'], 0.0, ['planning' => $token, 'stage' => $stage]));
        } catch (\Throwable $e) {
            error_log('SJ planning log of ' . $datasetId . ': ' . $e->getMessage());
        }
    }

    /**
     * The planning steps the current search's Log shows: the latest planning's, when it came after every earlier
     * search's runs and before the current search's first run.
     *
     * @param list<array> $events the planning log (RunEvent::toArray), oldest first
     * @param list<Run>   $runs   the dataset's runs, any order
     * @return list<array>
     */
    public static function forSearch(array $events, array $runs, string $searchId): array
    {
        if ($events === []) { return []; }
        $token = (string) (end($events)['metrics']['planning'] ?? '');
        $session = array_values(array_filter($events, static fn(array $e): bool => (string) ($e['metrics']['planning'] ?? '') === $token));
        $start = (string) ($session[0]['ts'] ?? '');
        foreach ($runs as $r) {
            $mine = ($r->summary['search_id'] ?? null) === $searchId && $searchId !== '';
            $at = (string) ($mine ? $r->startedAt : ($r->finishedAt ?? $r->startedAt));
            if ($at === '') { continue; }
            if ($mine && $at < $start) { return []; }      // the search's first run came before it: not its planning
            if (!$mine && $at > $start) { return []; }     // an earlier search ran after it: an older planning
        }
        return $session;
    }
}
