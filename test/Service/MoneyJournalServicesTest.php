<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{CostEntry, Run, RunStatus};
use App\Lib\Harvester\Repository\File\{FileCostRepository, FileDatasetRepository, FileRunRepository, FileRunEventRepository};
use App\Lib\Harvester\Service\{BudgetLedger, RunJournal};
use PHPUnit\Framework\TestCase;

final class MoneyJournalServicesTest extends TestCase
{
    private string $dir;
    private FileCostRepository $costs;
    private FileRunRepository $runs;
    private RunJournal $journal;
    private BudgetLedger $ledger;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_mj_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->costs = new FileCostRepository($this->dir . '/cost');
        $this->runs = new FileRunRepository($this->dir . '/runs');
        $this->journal = new RunJournal(new FileDatasetRepository($this->dir . '/ds'), $this->runs, new FileRunEventRepository($this->dir . '/events'));
        $this->ledger = new BudgetLedger($this->costs, $this->runs, $this->journal);
    }

    private function aRun(string $id, array $summary = [], ?string $start = null, ?string $end = null): Run
    {
        return new Run($id, 'd1', 'pv', 1, RunStatus::Complete, $start, $end, $summary, null);
    }

    private function entry(string $provider, float $credits, ?string $ts = null): CostEntry
    {
        return new CostEntry(bin2hex(random_bytes(4)), 'd1', 'r1', $provider, 'op', $credits, $ts ?? gmdate('Y-m-d\TH:i:s\Z'));
    }

    public function test_credits_spent_this_month_counts_only_provider_credits_of_this_month(): void
    {
        $this->costs->record($this->entry('ujeebu', 5.0));
        $this->costs->record($this->entry('ujeebu', 2.5));
        $this->costs->record($this->entry('LLM', 9.0));
        $this->costs->record($this->entry('ujeebu', 100.0, '2001-01-01T00:00:00Z'));
        $this->assertSame(7.5, $this->ledger->creditsSpentThisMonth('d1'));
        $this->assertSame(0.0, (new BudgetLedger(null, $this->runs, $this->journal))->creditsSpentThisMonth('d1'));
    }

    public function test_record_llm_spend_writes_one_llm_line_and_skips_nothing_spent(): void
    {
        $this->ledger->recordLlmSpend('d1', 'r1', 0.0);
        $this->assertCount(0, $this->ledger->cost('dataset', 'd1')->entries);
        $this->ledger->recordLlmSpend('d1', 'r1', 3.0);
        $e = $this->ledger->cost('dataset', 'd1')->entries;
        $this->assertCount(1, $e);
        $this->assertSame('LLM', $e[0]->provider);
        $this->assertSame('llm:tokens', $e[0]->op);
    }

    public function test_record_halt_shortfall_records_once_and_returns_the_shortfall(): void
    {
        $this->runs->save($this->aRun('r1'));
        $this->assertSame(4.0, $this->ledger->recordHaltShortfall('d1', 'r1', 6.0, 10.0, 3, 1));
        $run = $this->runs->find('r1');
        $this->assertEquals(10.0, $run->summary['credits']);
        $this->assertSame(3, $run->summary['merged']);
        $lines = $this->ledger->cost('dataset', 'd1')->entries;
        $this->assertCount(1, $lines);
        $this->assertSame('discover:final', $lines[0]->op);
        $this->assertSame(4.0, $lines[0]->credits);
        $this->assertNull($this->ledger->recordHaltShortfall('d1', 'r1', 6.0, 10.0), 'a second call records nothing');
        $this->assertCount(1, $this->ledger->cost('dataset', 'd1')->entries);
        $this->assertNull($this->ledger->recordHaltShortfall('d1', 'missing', 0.0, 1.0));
    }

    public function test_cost_needs_a_cost_repository(): void
    {
        $this->expectException(\RuntimeException::class);
        (new BudgetLedger(null, $this->runs, $this->journal))->cost('dataset', 'd1');
    }

    public function test_llm_usd_per_page_is_measured_from_the_ledger_else_the_default(): void
    {
        $this->assertSame(BudgetLedger::LLM_USD_PER_READ, $this->ledger->llmUsdPerPage('d1'));
        $this->runs->save($this->aRun('r1', ['pages' => 10, 'credits' => 5.0]));
        $this->costs->record($this->entry('LLM', 40.0));
        $this->assertEqualsWithDelta(0.004, $this->ledger->llmUsdPerPage('d1'), 1e-12);   // 40 credits = $0.04 over 10 pages
        $this->costs->record($this->entry('LLM', 40.0));
        $this->assertEqualsWithDelta(0.008, $this->ledger->llmUsdPerPage('d1'), 1e-12);
    }

    public function test_journal_reads_runs_and_sums_history(): void
    {
        $this->runs->save($this->aRun('r1', ['pages' => 4, 'credits' => 8.0], '2026-01-01T00:00:00Z', '2026-01-01T00:01:00Z'));
        $this->runs->save($this->aRun('r2', ['credits' => 1.0]));   // no pages: not history
        $this->assertSame('r1', $this->journal->getRun('r1')->id);
        $this->assertCount(2, $this->journal->runs('d1'));
        $this->assertSame([], $this->journal->runEvents('r1'));
        $this->assertSame(['credits' => 8.0, 'pages' => 4, 'seconds' => 60, 'runs' => 1], $this->journal->runHistory('d1'));
    }

    public function test_journal_get_run_throws_for_an_unknown_run(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Run not found: nope');
        $this->journal->getRun('nope');
    }

    public function test_notify_search_event_without_a_notifier_or_dataset_never_throws(): void
    {
        $this->journal->notifySearchEvent('run_complete', 'ghost', []);
        $this->assertTrue(true);
    }

    public function test_notify_search_event_logs_and_never_throws_when_the_notification_path_fails(): void
    {
        $failing = new class implements \App\Lib\Harvester\Repository\DatasetRepository {
            public function save(\App\Lib\Harvester\Domain\Dataset $d): void {}
            public function find(string $id): ?\App\Lib\Harvester\Domain\Dataset { throw new \RuntimeException('record unreadable'); }
            public function allFor(string $workspaceId): array { return []; }
            public function delete(string $id): void {}
        };
        $notifier = new \App\Lib\Notify\NotificationService(new \App\Lib\Settings\SettingsStore($this->dir), new \App\Lib\Notify\Mailer());
        $journal = new RunJournal($failing, $this->runs, new FileRunEventRepository($this->dir . '/events'), $notifier);
        $log = $this->dir . '/php.log';
        $before = ini_set('error_log', $log);
        try {
            $journal->notifySearchEvent('run_complete', 'd1', []);
        } finally {
            ini_set('error_log', (string) $before);
        }
        $this->assertStringContainsString('SJ search notify failed for d1: record unreadable', (string) file_get_contents($log));
    }
}
