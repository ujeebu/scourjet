<?php
namespace App\Lib\Harvester\Repository;

use App\Lib\Harvester\Domain\RunEvent;

interface RunEventRepository
{
    public function append(RunEvent $e): void;
    public function forRun(string $runId, int $sinceSeq = 0): array; /* RunEvent[] */
    public function nextSeq(string $runId): int;
    /** Remove every event of one run (Start over). Nothing happens when there are none. */
    public function deleteForRun(string $runId): void;
}
