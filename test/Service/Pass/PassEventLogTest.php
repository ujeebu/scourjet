<?php
namespace App\Test\Service\Pass;

use App\Lib\Harvester\Domain\{CostEntry, Run, RunStage, RunStatus};
use App\Lib\Harvester\Repository\{CostRepository, CancellationStore};
use App\Lib\Harvester\Repository\File\{FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\Pass\PassEventLog;
use PHPUnit\Framework\TestCase;

final class PassEventLogTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_passlog_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function test_events_with_credits_are_cost_lines_and_the_tally_closes_the_rest_once(): void
    {
        $costs = new class implements CostRepository {
            /** @var list<CostEntry> */ public array $lines = [];
            public function record(CostEntry $e): void { $this->lines[] = $e; }
            public function ledger(string $scopeType, string $scopeId): \App\Lib\Harvester\Domain\CostLedger { throw new \LogicException(); }
            public function writeMark(string $datasetId, string $exceptRun = ''): string { return (string) count($this->lines); }
        };
        $events = new FileRunEventRepository($this->dir . '/events');
        $log = new PassEventLog(self::running(), new FileRunRepository($this->dir . '/runs'), $events, null, $costs);

        $log->record(RunStage::Discover, 'progress', 'page 1', 0.0, []);
        $log->record(RunStage::Search, 'progress', 'search: q', 25.0, ['provider' => 'ujeebu']);
        $log->closeAt(40.0);
        $log->closeAt(40.0);

        $this->assertSame(40.0, $log->spent());
        $this->assertSame([['ujeebu', 'search:progress', 25.0], ['engine', 'discover:final', 15.0]],
            array_map(static fn(CostEntry $e) => [$e->provider, $e->op, $e->credits], $costs->lines));
        $this->assertSame([0, 1], array_map(static fn($e) => $e->seq, $events->forRun('r1')));
    }

    public function test_a_cancel_halts_the_run_once_and_records_nothing_more(): void
    {
        $cancel = new class implements CancellationStore {
            public bool $on = false;
            public function isCancelled(string $runId): bool { return $this->on; }
            public function cancel(string $runId): void { $this->on = true; }
            public function clear(string $runId): void { $this->on = false; }
        };
        $runs = new FileRunRepository($this->dir . '/runs');
        $events = new FileRunEventRepository($this->dir . '/events');
        $log = new PassEventLog(self::running(), $runs, $events, $cancel);

        $log->record(RunStage::Discover, 'progress', 'before', 3.0, []);
        $cancel->cancel('r1');
        $log->record(RunStage::Discover, 'progress', 'after', 5.0, []);
        $log->record(RunStage::Discover, 'progress', 'later', 5.0, []);

        $this->assertTrue($log->halted());
        $this->assertSame(3.0, $log->spent());
        $this->assertSame(['before'], array_map(static fn($e) => $e->message, $events->forRun('r1')));
        $this->assertSame([RunStatus::Halted, 'cancelled'], [$runs->find('r1')->status, $runs->find('r1')->haltReason]);
        $this->assertSame(RunStatus::Halted, $log->run()->status);
    }

    private static function running(): Run
    {
        return new Run('r1', 'd1', 'pv1', 1, RunStatus::Running, '2026-11-12T00:00:00Z', null, [], null);
    }
}
