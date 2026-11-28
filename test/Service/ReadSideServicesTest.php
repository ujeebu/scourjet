<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{WorkspaceContext, Dataset, DatasetRow};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FileFrontierRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Service\{BudgetLedger, ConfigTemplateStore, DatasetRecords, Estimates, ExportService, FrontierService, PageCacheService, Rows, RunJournal, RunQueries, RunServiceFactory};
use PHPUnit\Framework\TestCase;

final class ReadSideServicesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_rs_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    /** @return array{0: \App\Lib\Harvester\Service\RunService, 1: Dataset} a dataset with two rows (one complete) */
    private function seeded(): array
    {
        $svc = RunServiceFactory::fileBacked($this->dir, null, null, false);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find dentists', [['name' => 'name'], ['name' => 'phone']]);
        $rows = new FileRowRepository($this->dir . '/rows');
        $rows->save(new DatasetRow('r1', $ds->id, 1, ['name' => 'Dr A', 'phone' => '+212522000001'], ['host' => 'a.ma', 'url' => 'https://a.ma'], [], 80, 'ok', null, 'a'));
        $rows->save(new DatasetRow('r2', $ds->id, 1, ['name' => 'Dr B'], ['host' => 'b.ma', 'url' => 'https://b.ma'], [], 50, 'ok', null, 'b'));
        return [$svc, $ds];
    }

    /** The read side over the same storage, built from its repositories (no RunService). */
    private function readSide(HarvesterConfig $cfg): array
    {
        $runs = new FileRunRepository($this->dir . '/runs');
        $rowRepo = new FileRowRepository($this->dir . '/rows');
        $records = new DatasetRecords(new ConfigTemplateStore(), new FileDatasetRepository($this->dir . '/datasets'), $rowRepo, $runs);
        $frontiers = new FrontierService(new FileFrontierRepository(null), $records);
        $rows = new Rows($rowRepo, $runs, $records, $frontiers);
        $journal = new RunJournal(new FileDatasetRepository($this->dir . '/datasets'), $runs, new FileRunEventRepository($this->dir . '/events'));
        $queries = new RunQueries(new ConfigTemplateStore());
        $estimates = new Estimates($cfg, $records, $rows, $frontiers, new HostKnowledge(null),
            new PageCacheService(), $journal, new BudgetLedger(null, $runs, $journal));
        return [$queries, new ExportService($records, $rows), $estimates];
    }

    public function test_queries_lists_templates(): void
    {
        [$svc] = $this->seeded();
        [$q] = $this->readSide(HarvesterConfig::defaults());
        $this->assertNotEmpty($q->templates());
        $this->assertSame(count($svc->templates()), count($q->templates()));
    }

    public function test_estimates_pass_estimate_is_null_before_any_run_recorded_pages(): void
    {
        [$svc, $ds] = $this->seeded();
        [, , $estimates] = $this->readSide(HarvesterConfig::defaults());
        $this->assertNull($estimates->passEstimate($ds->id));
        $this->assertNull($svc->passEstimate($ds->id, true));
    }

    public function test_page_cache_service_without_a_directory_saves_nothing(): void
    {
        [, $ds] = $this->seeded();
        $c = new PageCacheService();
        $this->assertNull($c->pageCache($ds));
        $this->assertSame(7, $c->ttlDays());
        $c->clearPageCache($ds->id);   // no-op, no error
    }

    public function test_page_cache_service_uses_the_search_ttl_and_a_dataset_directory(): void
    {
        [, $ds] = $this->seeded();
        $c = new PageCacheService($this->dir . '/cache', 0, 0);
        $this->assertSame(1, $c->ttlDays(), 'ttl is at least one day');
        $this->assertNotNull($c->pageCache($ds));
        $bad = new Dataset('../x', 'w', 'n', 't', 'o', [], [], [], [], [], [], $ds->status, []);
        $this->assertNull($c->pageCache($bad), 'an unsafe id is never a path');
    }

    public function test_run_service_delegates_page_cache_to_the_attached_service(): void
    {
        [$svc, $ds] = $this->seeded();
        $this->assertSame(7, $svc->pageCacheTtlDays());   // factory attaches the yml values
        $this->assertNotNull($svc->pageCache($ds));
    }

    public function test_export_service_rows_table_and_target(): void
    {
        [$svc, $ds] = $this->seeded();
        [, $x] = $this->readSide(HarvesterConfig::defaults());
        $this->assertCount(2, $x->exportRows($ds->id));
        $this->assertSame(['r1'], array_map(static fn($r) => $r->id, $x->exportRows($ds->id, true)));
        $table = $x->exportTable($ds->id, true);
        $this->assertSame(
            ['header' => ['name', 'phone', 'source_host', 'source_url'], 'rows' => [['Dr A', '+212522000001', 'a.ma', 'https://a.ma']]],
            array_diff_key($table, ['options' => true]),
        );
        // The xlsx sheet's options (M7b): every column text here, left to right.
        $this->assertSame(['string', 'string', 'string', 'string'], $table['options']['types']);
        $this->assertFalse($table['options']['rtl']);
        $this->assertSame(2, $x->export($ds->id, 'csv', ['path' => $this->dir . '/o.csv'])['count']);
        $this->assertSame(1, $x->export($ds->id, 'csv', ['path' => $this->dir . '/c.csv', 'completeOnly' => true])['count']);
        $this->expectException(\RuntimeException::class);
        $x->resolveDeliveryTarget('nope');
    }
}
