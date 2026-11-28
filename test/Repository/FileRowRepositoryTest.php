<?php
namespace App\Test\Repository;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use PHPUnit\Framework\TestCase;

/** In-place row changes and Clear rows serialise on the dataset's row lock. */
final class FileRowRepositoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_rowrepo_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    private function row(string $id, array $fields = ['name' => 'A']): DatasetRow
    {
        return new DatasetRow($id, 'ds1', 1, $fields, [], [], 50, 'pending', null, 'k:' . $id);
    }

    public function test_saves_from_many_processes_at_once_count_every_change(): void
    {
        // Review N3: the change counter (.gen) is incremented under the row lock, so no increment is lost and a stored count
        // keyed on it is never read after a change it missed.
        (new FileRowRepository($this->dir))->save($this->row('r0'));
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '$r = new App\Lib\Harvester\Repository\File\FileRowRepository(' . var_export($this->dir, true) . ');'
            . 'for ($i = 0; $i < 40; $i++) { $r->save(new App\Lib\Harvester\Domain\DatasetRow("r" . getmypid() . "_" . $i, "ds1", 1, ["name" => "A"], [], [], 50, "pending", null, "k" . $i)); }';
        $procs = [];
        for ($p = 0; $p < 6; $p++) { $procs[] = proc_open([PHP_BINARY, '-r', $code], [], $pipes); }
        foreach ($procs as $proc) { $this->assertSame(0, proc_close($proc)); }
        $this->assertSame((string) (1 + 6 * 40), trim((string) file_get_contents($this->dir . '/ds1/.gen')), 'every save counted');
    }

    /** The filters RunService::rows passes on (the cut sheet's reviewState among them), kept under test when /v1's rows route went. */
    public function test_rows_filter_by_quality_missing_field_review_state_and_pass(): void
    {
        $repo = new FileRowRepository($this->dir);
        $repo->save(new DatasetRow('r1', 'ds1', 1, ['name' => 'A', 'phone' => '1'], [], [], 80, 'pending', null, 'k:r1'));
        $repo->save(new DatasetRow('r2', 'ds1', 2, ['name' => 'B'], [], [], 30, 'cut', 'not one', 'k:r2'));
        $repo->save(new DatasetRow('r3', 'ds1', 2, ['name' => 'C', 'phone' => ''], [], [], 60, 'kept', null, 'k:r3'));
        $ids = static fn(array $rows): array => array_values(array_map(static fn(DatasetRow $r): string => $r->id, $rows));
        $sorted = static function (array $a): array { sort($a); return $a; };
        $this->assertSame(['r1', 'r3'], $sorted($ids($repo->forDataset('ds1', ['minQuality' => 60]))));
        $this->assertSame(['r2', 'r3'], $sorted($ids($repo->forDataset('ds1', ['missingField' => 'phone']))));
        $this->assertSame(['r2'], $ids($repo->forDataset('ds1', ['reviewState' => 'cut'])));
        $this->assertSame(['r2', 'r3'], $sorted($ids($repo->forDataset('ds1', ['cycle' => 2]))));
        $this->assertSame([], $repo->forDataset('ds1', ['cycle' => 9]));
        $this->assertCount(3, $repo->forDataset('ds1'));
    }

    public function test_modify_changes_the_stored_row_not_a_stale_copy(): void
    {
        $repo = new FileRowRepository($this->dir);
        $stale = $repo->saveWithNextRev($this->row('r1'));
        $repo->modify('ds1', 'r1', static fn(DatasetRow $r) => $r->with(['reviewState' => 'cut']), false);
        // A writer holding the stale copy changes only its own keys through modify.
        $repo->modify('ds1', 'r1', static fn(DatasetRow $r) => $r->with(['fields' => $stale->fields + ['phone' => '1']]));
        $row = $repo->find('r1');
        $this->assertSame('cut', $row->reviewState);
        $this->assertSame('1', $row->fields['phone']);
        $this->assertSame(2, $row->rev);
    }

    public function test_modify_never_writes_back_a_cleared_row(): void
    {
        $repo = new FileRowRepository($this->dir);
        $repo->saveWithNextRev($this->row('r1'));
        $this->assertSame(1, $repo->deleteForDataset('ds1'));
        $this->assertNull($repo->modify('ds1', 'r1', static fn(DatasetRow $r) => $r->with(['reviewState' => 'kept'])));
        $this->assertSame([], $repo->forDataset('ds1'));
        $this->assertNull($repo->modify('ds1', '../x', static fn(DatasetRow $r) => $r), 'ids are checked');
    }

    public function test_clear_waits_for_the_row_lock(): void
    {
        $repo = new FileRowRepository($this->dir);
        $repo->saveWithNextRev($this->row('r1'));
        // Hold the lock as a running modify would; Clear in another process must wait for it.
        $h = fopen($this->dir . '/ds1/.rev.lock', 'c');
        $this->assertTrue(flock($h, LOCK_EX));
        $code = sprintf('require %s; (new %s(%s))->deleteForDataset("ds1");',
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true), FileRowRepository::class, var_export($this->dir, true));
        $proc = proc_open([PHP_BINARY, '-r', $code], [], $pipes);
        usleep(400_000);
        $this->assertCount(1, $repo->forDataset('ds1'), 'Clear is blocked while the lock is held');
        flock($h, LOCK_UN);
        fclose($h);
        $this->assertSame(0, proc_close($proc));
        $this->assertSame([], $repo->forDataset('ds1'));
    }
}
