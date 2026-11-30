<?php
namespace App\Test\Service\Usage;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FilePlanVersionRepository;
use App\Lib\Harvester\Service\{RunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Service\Usage\StorageMeter;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The stored storage figures (StorageMeter): a search is measured again when a run of it ends, every search once a day by
 * the scheduler's tick (a search deleted since drops out, a workspace left with none is emptied), and the page reads what
 * was stored.
 */
final class StorageMeterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_meter_');
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_meter_');
    }

    /** A service whose passes save $bytes of page each, inline. */
    private function service(int $bytes): RunService
    {
        $dir = $this->dir;
        $exec = new class($dir, $bytes) implements RunExecutor {
            public function __construct(private string $dir, private int $bytes) {}
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                @mkdir("{$this->dir}/cache/{$d->id}", 0777, true);
                file_put_contents("{$this->dir}/cache/{$d->id}/" . bin2hex(random_bytes(20)) . '-abcdefabcdef.json.gz', str_repeat('p', $this->bytes));
                return ['credits' => 0.0];
            }
        };
        return RunServiceFactory::fileBacked($this->dir, null, $exec, false);
    }

    private function search(RunService $svc, string $name, ?WorkspaceContext $in = null): string
    {
        $ds = $svc->createCustomDataset($in ?? WorkspaceContext::default(), $name, [['name' => 'name', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return $ds->id;
    }

    public function test_a_search_is_measured_again_when_its_run_ends(): void
    {
        $svc = $this->service(4000);
        $id = $this->search($svc, 'Dentists in Rabat');
        $meter = StorageMeter::inStorage($this->dir);
        $this->assertSame([], $meter->read('default'), 'nothing measured before a run');

        $svc->startRun($id);
        $first = $meter->read('default')[$id] ?? null;
        $this->assertNotNull($first, 'the run\'s end measured its search');
        $this->assertSame(4000, $first->parts['pages']);
        $this->assertGreaterThan(0, $first->parts['data'], 'its record, plan and run');
        $this->assertSame($first->total() - 4000, $first->kept, 'its pages go 30 days after they were read (cache.delete_after_days)');
        $this->assertSame(4000, $first->expiringBytes());

        $svc->startRun($id);
        $second = $meter->read('default')[$id];
        $this->assertSame(8000, $second->parts['pages'], 'measured again after the second run');
        $this->assertGreaterThan($first->parts['data'], $second->parts['data'], 'the second run and its log');
        $this->assertFileExists($this->dir . '/storage-meter/default.json');
    }

    public function test_the_daily_refresh_measures_every_search_and_drops_the_deleted_ones(): void
    {
        $svc = $this->service(1000);
        $a = $this->search($svc, 'Bakeries in Porto');
        $b = $this->search($svc, 'Florists in Lyon');
        $c = $this->search($svc, 'Cafes in Ghent', new WorkspaceContext('ws_other', 'cloud'));
        $svc->startRun($a);
        $now = time();
        $meter = StorageMeter::inStorage($this->dir, null, static fn(): int => $now);

        // A page saved by hand after the run: only a refresh sees it.
        file_put_contents("{$this->dir}/cache/$a/" . str_repeat('9', 40) . '-abcdefabcdef.json.gz', str_repeat('p', 500));
        $this->assertSame(1000, $meter->read('default')[$a]->parts['pages']);

        $this->assertSame(3, $meter->daily($now), 'due: never ran');
        $this->assertSame(1500, $meter->read('default')[$a]->parts['pages']);
        $this->assertEqualsCanonicalizing([$a, $b], array_keys($meter->read('default')), 'B is measured though it never ran');
        $this->assertArrayHasKey($c, $meter->read('ws_other'), 'each workspace has its own');
        $this->assertArrayNotHasKey($c, $meter->read('default'));
        $this->assertNull($meter->daily($now + 3600), 'not again within the day');

        // B and C are deleted: the next day's refresh drops B, and empties the other workspace.
        $svc->deleteDataset($b);
        $svc->deleteDataset($c);
        $this->assertSame(1, $meter->daily($now + 23 * 3600));
        $this->assertSame([$a], array_keys($meter->read('default')));
        $this->assertSame([], $meter->read('ws_other'));
    }

    public function test_a_line_a_run_wrote_after_the_refresh_measured_is_kept(): void
    {
        $svc = $this->service(1000);
        $a = $this->search($svc, 'Bakeries in Porto');
        $later = StorageMeter::inStorage($this->dir, null, static fn(): int => 2_000_000_000);
        $later->refresh($svc->getDataset($a), []);
        $earlier = StorageMeter::inStorage($this->dir, null, static fn(): int => 1_900_000_000);
        $earlier->refreshAll();
        $this->assertSame(2_000_000_000, $earlier->read('default')[$a]->at);
    }
}
