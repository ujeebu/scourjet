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

    /**
     * A page and its live stream read a search's rows many times while nothing changes: the rows read are kept, keyed on the
     * rows' change stamp and their folder, and read again from the files only after a change, whoever made it (this process,
     * another one, or a file written straight into the folder).
     */
    /**
     * A costly figure over the rows (the next search's estimate) is worked out once per change: given again while the rows and
     * its key stay as they were, worked out again after a row changes or its key moves; null is a value like any other.
     */
    public function test_a_stored_value_is_worked_out_again_only_after_a_change(): void
    {
        $repo = new FileRowRepository($this->dir);
        $repo->save($this->row('r1'));
        $calls = 0;
        $value = function (string $key, mixed $v = ['pages' => 3]) use ($repo, &$calls): mixed {
            return (new FileRowRepository($this->dir))->cachedValue('ds1', 'estimate', $key, function () use (&$calls, $v): mixed { $calls++; return $v; });
        };
        $this->assertSame(['pages' => 3], $value('k1'));
        $this->assertSame(['pages' => 3], $value('k1', ['pages' => 9]), 'nothing changed: the stored value');
        $this->assertSame(1, $calls);
        $this->assertSame(['pages' => 9], $value('k2', ['pages' => 9]), 'its key moved');
        $repo->save($this->row('r2'));
        $this->assertSame(['pages' => 4], $value('k2', ['pages' => 4]), 'a row added');
        $repo->modify('ds1', 'r1', static fn(DatasetRow $r): DatasetRow => $r->with(['reviewState' => 'cut']), false);
        $this->assertSame(['pages' => 5], $value('k2', ['pages' => 5]), 'a row changed in place');
        $this->assertSame(4, $calls);
        $this->assertNull($value('k3', null));
        $this->assertNull($value('k3', ['pages' => 1]), 'null is stored too');
        $this->assertSame(5, $calls);
        $this->assertSame(['r1', 'r2'], array_map(static fn(DatasetRow $r): string => $r->id, $repo->forDataset('ds1')), 'never read as a row');
    }

    public function test_rows_are_read_again_only_after_a_change(): void
    {
        $repo = new FileRowRepository($this->dir);
        $repo->save($this->row('r1'));
        $repo->save($this->row('r2'));
        $ids = static function (array $rows): array { $a = array_map(static fn(DatasetRow $r): string => $r->id, $rows); sort($a); return $a; };
        $first = $repo->forDataset('ds1');
        $again = (new FileRowRepository($this->dir))->forDataset('ds1');
        $this->assertSame($first[0], $again[0], 'nothing changed: the rows already read, not read again');
        $this->assertSame(['r1', 'r2'], $ids($repo->forDataset('ds1', ['cycle' => 1])), 'a filter, on the rows kept');
        $this->assertSame([], $repo->forDataset('ds1', ['cycle' => 9]));

        $other = new FileRowRepository($this->dir);
        $other->save($this->row('r3'));
        $this->assertSame(['r1', 'r2', 'r3'], $ids($repo->forDataset('ds1')), 'a save, by another reader');
        $other->modify('ds1', 'r1', static fn(DatasetRow $r) => $r->with(['fields' => ['name' => 'B']]), false);
        $this->assertSame('B', array_values(array_filter($repo->forDataset('ds1'), static fn(DatasetRow $r): bool => $r->id === 'r1'))[0]->fields['name'], 'a change in place');
        $other->saveWithNextRev($this->row('r1', ['name' => 'C']));
        $this->assertSame('C', array_values(array_filter($repo->forDataset('ds1'), static fn(DatasetRow $r): bool => $r->id === 'r1'))[0]->fields['name'], 'a save with a rev');
        $other->delete('r2');
        $this->assertSame(['r1', 'r3'], $ids($repo->forDataset('ds1')), 'a delete');

        // Another process saves: the stamp on disk moved.
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '(new App\Lib\Harvester\Repository\File\FileRowRepository(' . var_export($this->dir, true) . '))->save(new App\Lib\Harvester\Domain\DatasetRow("r4", "ds1", 1, ["name" => "D"], [], [], 50, "pending", null, "k:r4"));';
        $this->assertSame(0, proc_close(proc_open([PHP_BINARY, '-r', $code], [], $pipes)));
        $this->assertSame(['r1', 'r3', 'r4'], $ids($repo->forDataset('ds1')), 'a save by another process');

        // A row file written straight into the folder (no stamp moved): the folder's count says so.
        file_put_contents($this->dir . '/ds1/r5.json', json_encode($this->row('r5')->toArray()));
        $this->assertSame(['r1', 'r3', 'r4', 'r5'], $ids($repo->forDataset('ds1')), 'a file written straight in');

        $other->deleteForDataset('ds1');
        $this->assertSame([], $repo->forDataset('ds1'), 'Clear rows');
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
