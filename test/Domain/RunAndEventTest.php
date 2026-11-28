<?php
namespace Test\Domain;

use App\Lib\Harvester\Domain\{Run, RunEvent, RunStatus, RunStage};
use App\Lib\Harvester\Repository\File\{FileRunRepository, FileRunEventRepository};
use PHPUnit\Framework\TestCase;

final class RunAndEventTest extends TestCase
{
    public function test_run_round_trip_and_event_append_since(): void
    {
        $dir = sys_get_temp_dir() . '/sj_' . bin2hex(random_bytes(4));
        $runs = new FileRunRepository($dir . '/runs');
        $events = new FileRunEventRepository($dir . '/runs');

        $r = new Run('r1', 'd1', 'p1', 1, RunStatus::Queued, null, null, ['newRows' => 0], null);
        $runs->save($r);
        $runs->save($r->with(['status' => RunStatus::Running, 'startedAt' => '2026-06-20T00:00:00Z']));
        $this->assertSame(RunStatus::Running, $runs->find('r1')->status);

        foreach ([RunStage::Search, RunStage::Discover, RunStage::Extract] as $i => $stage) {
            $events->append(new RunEvent('e' . $i, 'r1', $events->nextSeq('r1'), '2026-06-20T00:00:0' . $i . 'Z', $stage, 'progress', 'msg', 1.5, ['n' => $i]));
        }
        $this->assertCount(3, $events->forRun('r1'));
        $this->assertCount(1, $events->forRun('r1', 2)); // only seq >= 2
        $this->assertSame('discover', $events->forRun('r1', 1)[0]->stage->value);
    }
}
