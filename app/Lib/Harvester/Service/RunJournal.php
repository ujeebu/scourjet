<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\Run;
use App\Lib\Harvester\Repository\DatasetRepository;
use App\Lib\Harvester\Repository\RunEventRepository;
use App\Lib\Harvester\Repository\RunRepository;

/** The record of runs: the runs and their events, their history in numbers, and search notifications. */
final class RunJournal
{
    public function __construct(
        private readonly DatasetRepository $datasets,
        private readonly RunRepository $runs,
        private readonly RunEventRepository $runEvents,
        private readonly ?\App\Lib\Notify\NotificationService $notifier = null,
    ) {}

    /**
     * Announce a search event (run_complete | run_failed | cap_halt | plateau) through the
     * workspace's notification settings. $run is the Run::toArray() shape the channels render.
     */
    public function notifySearchEvent(string $event, string $datasetId, array $run): void
    {
        if ($this->notifier === null) {
            return;
        }
        try {
            $ds = $this->datasets->find($datasetId);
            if ($ds === null) { throw new \RuntimeException("Dataset not found: {$datasetId}"); }
            $this->notifier->notifyRunEvent($event, $ds->toArray(), $run);
        } catch (\Throwable $e) {
            error_log('SJ search notify failed for ' . $datasetId . ': ' . $e->getMessage());
        }
    }

    public function getRun(string $id): Run
    {
        $r = $this->runs->find($id);
        if ($r === null) { throw new \RuntimeException("Run not found: {$id}"); }
        return $r;
    }

    public function runEvents(string $runId, int $sinceSeq = 0): array
    {
        return $this->runEvents->forRun($runId, $sinceSeq);
    }

    /** One line of a log of its own (not a run's: the composer's messages, AssistLog), at the next seq, stamped now. */
    public function appendLine(string $logId, \App\Lib\Harvester\Domain\RunStage $stage, string $type, string $message, array $metrics = []): void
    {
        $this->runEvents->append(new \App\Lib\Harvester\Domain\RunEvent(bin2hex(random_bytes(8)), $logId, $this->runEvents->nextSeq($logId),
            gmdate('Y-m-d\TH:i:s\Z', Clock::now()), $stage, $type, $message, 0.0, $metrics));
    }

    public function runs(string $datasetId): array
    {
        return $this->runs->forDataset($datasetId);
    }

    /** Every search's runs in one read, each newest first (a list of many searches). @return array<string, list<Run>> */
    public function runsByDataset(): array
    {
        return $this->runs->byDataset();
    }

    /**
     * The dataset's earlier runs that recorded their pages: their credits, pages and seconds
     * added up, and how many they are.
     *
     * @return array{credits: float, pages: int, seconds: int, runs: int}
     */
    public function runHistory(string $datasetId): array
    {
        $out = ['credits' => 0.0, 'pages' => 0, 'seconds' => 0, 'runs' => 0];
        foreach ($this->runs->forDataset($datasetId) as $r) {
            $pages = (int) ($r->summary['pages'] ?? 0);
            if ($pages <= 0) { continue; }
            $start = $r->startedAt ? strtotime($r->startedAt, Clock::now()) : false;
            $end = $r->finishedAt ? strtotime($r->finishedAt, Clock::now()) : false;
            $out['credits'] += (float) ($r->summary['credits'] ?? 0);
            $out['pages'] += $pages;
            $out['seconds'] += ($start !== false && $end !== false) ? max(0, $end - $start) : 0;
            $out['runs']++;
        }
        return $out;
    }
}
