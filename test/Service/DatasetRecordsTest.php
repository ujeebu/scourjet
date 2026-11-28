<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FileFrontierRepository, FileRowRepository, FileRunRepository};
use App\Lib\Harvester\Service\{ConfigTemplateStore, DatasetRecords, SearchLoop};
use PHPUnit\Framework\TestCase;

/** DatasetRecords owns the record lock, and code holding it takes no other lock. */
final class DatasetRecordsTest extends TestCase
{
    private string $dir;
    private FileRowRepository $rows;
    private DatasetRecords $records;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_records_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->rows = new FileRowRepository($this->dir . '/rows');
        $this->records = new DatasetRecords(new ConfigTemplateStore(), new FileDatasetRepository($this->dir . '/datasets'),
            $this->rows, new FileRunRepository($this->dir . '/runs'), $this->dir . '/locks');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function dataset(): string
    {
        return $this->records->createCustom(WorkspaceContext::default(), 'find things', [['name' => 'name', 'type' => 'string']])->id;
    }

    /** @return list<array{string, callable(string):void}> each lock another owner takes */
    public static function otherLocks(): array
    {
        return [
            'row lock' => ['row', static function (string $id, string $dir): void {
                (new FileRowRepository($dir . '/rows'))->saveWithNextRev(new DatasetRow('r1', $id, 1, ['name' => 'A'], [], [], 50, 'pending', null, 'a'));
            }],
            'frontier lock' => ['frontier', static function (string $id, string $dir): void {
                (new FileFrontierRepository($dir . '/frontier'))->update($id, static fn(array $f): array => $f);
            }],
            'search lock' => ['search', static function (string $id, string $dir): void {
                (new SearchLoop(static fn() => throw new \LogicException('unused'), $dir . '/locks'))->withLock($id, static fn() => null);
            }],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('otherLocks')]
    public function test_a_patch_callback_cannot_take_another_lock(string $lock, callable $take): void
    {
        $id = $this->dataset();
        try {
            $this->records->patch($id, function () use ($take, $id): array { $take($id, $this->dir); return []; });
            $this->fail('expected the lock order guard to refuse');
        } catch (\LogicException $e) {
            $this->assertStringContainsString("the {$lock} lock", $e->getMessage());
        }
        // Outside the record lock the same lock is fine, and the guard was released.
        $take($id, $this->dir);
        $this->assertSame('find things', $this->records->get($id)->objective);
    }

    public function test_patch_rereads_under_the_lock_and_changes_only_its_keys(): void
    {
        $id = $this->dataset();
        $this->records->update($id, ['name' => 'Renamed']);
        $d = $this->records->patch($id, static fn($fresh): array => ['output' => ['seen' => $fresh->name]]);
        $this->assertSame(['seen' => 'Renamed'], $d->output);
        $this->assertSame('Renamed', $this->records->get($id)->name);
    }

    public function test_reconcile_row_stats_counts_rows_that_are_not_cut(): void
    {
        $id = $this->dataset();
        $this->rows->saveWithNextRev(new DatasetRow('r1', $id, 1, ['name' => 'A'], [], [], 80, 'kept', null, 'a'));
        $this->rows->saveWithNextRev(new DatasetRow('r2', $id, 1, ['name' => 'B'], [], [], 20, 'cut', null, 'b'));
        $this->records->reconcileRowStats($id);
        $stats = $this->records->get($id)->stats;
        $this->assertSame([1, 80, 2], [$stats['rows'], $stats['avgQuality'], $stats['rev']]);
    }
}
