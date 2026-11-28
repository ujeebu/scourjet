<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{CostEntry, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FileCostRepository;
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{BudgetLedger, ConfigTemplateStore, DatasetRecords, LlmBudget, RunJournal, RunServiceFactory};
use App\Lib\Settings\SettingsStore;
use PHPUnit\Framework\TestCase;

/** The monthly LLM budget counts the UTC month, as the cost lines are stamped in UTC. */
final class LlmBudgetTest extends TestCase
{
    private string $dir;
    private string $tz;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_llmbudget_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->tz = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->tz);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function records(): DatasetRecords
    {
        return new DatasetRecords(new ConfigTemplateStore(), new FileDatasetRepository($this->dir . '/datasets'),
            new FileRowRepository($this->dir . '/rows'), new FileRunRepository($this->dir . '/runs'));
    }

    private function ledger(): BudgetLedger
    {
        $runs = new FileRunRepository($this->dir . '/runs');
        return new BudgetLedger(new FileCostRepository($this->dir . '/cost'), $runs,
            new RunJournal(new FileDatasetRepository($this->dir . '/datasets'), $runs, new FileRunEventRepository($this->dir . '/events')));
    }

    public function test_month_bounds_are_utc_whatever_the_server_zone(): void
    {
        $svc = RunServiceFactory::fileBacked($this->dir);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'x', [['name' => 'name', 'type' => 'string']]);
        $svc->updateDataset($ds->id, ['budget' => array_merge($ds->budget, ['llm_budget_monthly_usd' => 1])]);
        // $1.50 of LLM spend late on 30 November, UTC.
        (new FileCostRepository($this->dir . '/cost'))->record(new CostEntry('c1', $ds->id, 'r1', 'LLM', 'llm:tokens', 1500.0, '2026-11-30T18:00:00Z'));

        // 20:00 UTC on 30 November is already 1 December on a server at UTC+14.
        date_default_timezone_set('Pacific/Kiritimati');
        $now = static fn(): int => (int) strtotime('2026-11-30T20:00:00Z');
        $budget = new LlmBudget($this->records(), $this->ledger(), new SettingsStore($this->dir), $now);
        $this->assertTrue($budget->datasetReached($ds->id), 'November (UTC) spend counts in November');

        // Early on 1 December UTC (still 30 November on a server at UTC-10), November no longer counts.
        date_default_timezone_set('Pacific/Honolulu');
        $budget = new LlmBudget($this->records(), $this->ledger(), new SettingsStore($this->dir), static fn(): int => (int) strtotime('2026-12-01T02:00:00Z'));
        $this->assertFalse($budget->datasetReached($ds->id));
    }
}
