<?php
namespace App\Test\Repository;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\RowRepository;
use App\Lib\Harvester\Service\Workbook;
use PHPUnit\Framework\TestCase;

/**
 * What every row store promises, observed through RowRepository alone (never a file on disk), so each store
 * (files, SQLite) runs the same tests. A store's test class says how to build it.
 */
abstract class RowStoreContract extends TestCase
{
    protected string $dir;

    /** The store under test, over $baseDir; two calls with the same folder are two handles on the same rows. */
    abstract protected function store(string $baseDir): RowRepository;

    /** PHP code that builds that same store over $baseDir, for the processes the concurrency test starts. */
    abstract protected function storeExpr(string $baseDir): string;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_rowstore_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    protected function row(string $id, array $fields = ['name' => 'A'], string $ds = 'ds1'): DatasetRow
    {
        return new DatasetRow($id, $ds, 1, $fields, [], [], 50, 'pending', null, 'k:' . $id);
    }

    /** @return list<string> */
    private function ids(array $rows): array
    {
        $ids = array_map(static fn(DatasetRow $r): string => $r->id, $rows);
        sort($ids);
        return array_values($ids);
    }

    /** A count over the rows, given again while nothing changes: the number of times it was worked out so far. */
    private function counted(RowRepository $repo, int &$calls): int
    {
        return $repo->cachedCount('ds1', 'n', function () use (&$calls): int { $calls++; return 1; });
    }

    public function test_save_keeps_the_rev_and_counts_a_change(): void
    {
        $repo = $this->store($this->dir);
        $repo->save($this->row('r0'));
        $calls = 0;
        $this->counted($repo, $calls);
        $this->counted($repo, $calls);
        $this->assertSame(1, $calls, 'nothing changed: the stored count');
        $repo->save($this->row('r1'));
        $this->assertSame(0, $repo->currentRev('ds1'), 'a save takes no rev');
        $this->counted($repo, $calls);
        $this->assertSame(2, $calls, 'a save is a change');
    }

    public function test_next_rev_only_grows_and_the_row_carries_it(): void
    {
        $repo = $this->store($this->dir);
        $revs = [];
        foreach (['r1', 'r2', 'r3'] as $id) { $revs[] = $repo->saveWithNextRev($this->row($id))->rev; }
        $this->assertSame([1, 2, 3], $revs);
        $stored = $repo->forDataset('ds1');
        $byId = [];
        foreach ($stored as $r) { $byId[$r->id] = $r->rev; }
        ksort($byId);
        $this->assertSame(['r1' => 1, 'r2' => 2, 'r3' => 3], $byId);
        $this->assertSame(3, $repo->currentRev('ds1'));
    }

    public function test_modify_reads_fresh_and_null_writes_nothing(): void
    {
        $repo = $this->store($this->dir);
        $stale = $repo->saveWithNextRev($this->row('r1'));
        $repo->modify('ds1', 'r1', static fn(DatasetRow $r) => $r->with(['reviewState' => 'cut']), false);
        $this->assertSame(1, $repo->currentRev('ds1'), 'no rev asked for: the counter stays');
        // A writer holding the stale copy changes only its own keys through modify.
        $repo->modify('ds1', 'r1', static fn(DatasetRow $r) => $r->with(['fields' => $stale->fields + ['phone' => '1']]));
        $row = $repo->find('r1');
        $this->assertSame('cut', $row->reviewState);
        $this->assertSame('1', $row->fields['phone']);
        $this->assertSame(2, $row->rev);
        $this->assertSame(2, $repo->currentRev('ds1'));

        $calls = 0;
        $this->counted($repo, $calls);
        $this->assertNull($repo->modify('ds2', 'r1', static fn(DatasetRow $r) => $r), 'no such row in that search');
        $this->assertSame($row->toArray(), $repo->modify('ds1', 'r1', static fn(DatasetRow $r) => null)->toArray(), 'null: the row as stored');
        $this->assertSame(2, $repo->currentRev('ds1'));
        $this->assertSame($row->toArray(), $repo->find('r1')->toArray());
        $this->counted($repo, $calls);
        $this->assertSame(1, $calls, 'null changed nothing');
    }

    public function test_merge_saves_removes_and_tombstones_with_a_rev_of_its_own(): void
    {
        $repo = $this->store($this->dir);
        $repo->save($this->row('a'));
        $repo->save($this->row('b', ['name' => 'B']));
        $saved = $repo->mergeRows('ds1', 'a', 'b', fn(DatasetRow $a, DatasetRow $b): array => [
            'save' => [$a->with(['fields' => $a->fields + ['phone' => '1']])], 'remove' => 'b', 'into' => 'a',
        ]);
        $this->assertSame(['a'], array_map(static fn(DatasetRow $r): string => $r->id, $saved));
        $this->assertSame(1, $repo->find('a')->rev);
        $this->assertSame('1', $repo->find('a')->fields['phone']);
        $this->assertSame(['b' => ['merged_into' => 'a', 'rev' => 2, 'cycle' => 1]], $repo->tombstones('ds1'));
        $this->assertSame(2, $repo->currentRev('ds1'));
        $this->assertNull($repo->find('b'));
        $this->assertNull($repo->findIn('ds1', 'b'));
        $this->assertSame(['a'], $this->ids($repo->forDataset('ds1')));
        $this->assertNull($repo->mergeRows('ds1', 'a', 'zz', fn() => ['save' => []]), 'a missing row: nothing merged');
    }

    public function test_clear_removes_rows_and_tombstones_and_revs_keep_growing(): void
    {
        $repo = $this->store($this->dir);
        $repo->saveWithNextRev($this->row('a'));
        $repo->saveWithNextRev($this->row('b'));
        $repo->mergeRows('ds1', 'a', 'b', fn(DatasetRow $a, DatasetRow $b): array => ['save' => [$a], 'remove' => 'b', 'into' => 'a']);
        $before = $repo->currentRev('ds1');
        $this->assertSame(1, $repo->deleteForDataset('ds1'));
        $this->assertSame([], $repo->forDataset('ds1'));
        $this->assertSame([], $repo->tombstones('ds1'));
        $this->assertSame($before + 1, $repo->saveWithNextRev($this->row('c'))->rev, 'the counter only grows');
        $this->assertSame($before + 1, $repo->currentRev('ds1'));
        $this->assertSame(0, $repo->deleteForDataset('nothing-here'));
    }

    public function test_stored_values_are_computed_again_after_each_kind_of_change(): void
    {
        $repo = $this->store($this->dir);
        $repo->save($this->row('r1'));
        $repo->save($this->row('r2'));
        $calls = 0;
        $value = function (string $key) use ($repo, &$calls): mixed {
            return $repo->cachedValue('ds1', 'v', $key, function () use (&$calls): int { return ++$calls; });
        };
        $value('k1');
        $value('k1');
        $this->assertSame(1, $calls, 'nothing changed: the stored value');
        $changes = [
            'save' => fn() => $repo->save($this->row('r3')),
            'saveWithNextRev' => fn() => $repo->saveWithNextRev($this->row('r4')),
            'modify' => fn() => $repo->modify('ds1', 'r1', static fn(DatasetRow $r) => $r->with(['reviewState' => 'kept']), false),
            'mergeRows' => fn() => $repo->mergeRows('ds1', 'r1', 'r2', fn(DatasetRow $a, DatasetRow $b): array => ['save' => [], 'remove' => 'r2', 'into' => 'r1']),
            'delete' => fn() => $repo->delete('r3'),
            'deleteForDataset' => fn() => $repo->deleteForDataset('ds1'),
        ];
        foreach ($changes as $name => $change) {
            $change();
            $before = $calls;
            $value('k1');
            $this->assertSame($before + 1, $calls, "computed again after $name");
            $value('k1');
            $this->assertSame($before + 1, $calls, "and kept again after $name");
        }
        $before = $calls;
        $value('k2');
        $this->assertSame($before + 1, $calls, 'computed again when the key moves');
    }

    public function test_filters_and_dedup_keys(): void
    {
        $repo = $this->store($this->dir);
        $repo->save(new DatasetRow('r1', 'ds1', 1, ['name' => 'A', 'phone' => '1'], [], [], 80, 'pending', null, 'k:r1'));
        $repo->save(new DatasetRow('r2', 'ds1', 2, ['name' => 'B'], [], [], 30, 'cut', 'not one', 'k:r2'));
        $repo->save(new DatasetRow('r3', 'ds1', 2, ['name' => 'C', 'phone' => ''], [], [], 60, 'kept', null, 'k:r3'));
        $repo->save(new DatasetRow('r4', 'ds1', 2, ['name' => 'D'], [], [], 60, 'kept', null, 'k:r3'));
        $this->assertSame(['r1', 'r3', 'r4'], $this->ids($repo->forDataset('ds1', ['minQuality' => 60])));
        $this->assertSame(['r2', 'r3', 'r4'], $this->ids($repo->forDataset('ds1', ['missingField' => 'phone'])));
        $this->assertSame(['r2'], $this->ids($repo->forDataset('ds1', ['reviewState' => 'cut'])));
        $this->assertSame(['r2', 'r3', 'r4'], $this->ids($repo->forDataset('ds1', ['cycle' => 2])));
        $this->assertSame([], $repo->forDataset('ds1', ['cycle' => 9]));
        $this->assertCount(4, $repo->forDataset('ds1'));
        $keys = $repo->dedupKeys('ds1');
        sort($keys);
        $this->assertSame(['k:r1', 'k:r2', 'k:r3'], $keys, 'each key once');
        $this->assertSame([], $repo->dedupKeys('ds2'));
    }

    public function test_find_in_names_the_search(): void
    {
        $repo = $this->store($this->dir);
        $repo->save($this->row('r1'));
        $this->assertSame('r1', $repo->findIn('ds1', 'r1')?->id);
        $this->assertNull($repo->findIn('ds2', 'r1'));
        $this->assertNull($repo->findIn('ds1', 'nope'));
        $this->assertNull($repo->findIn('ds1', '../r1'), 'ids are checked');
    }

    /** Text that is not UTF-8 (a page's bytes cut mid-character) is stored with U+FFFD in its place: the row is kept and counted. */
    public function test_a_value_that_is_not_utf8_is_saved_with_the_substitute(): void
    {
        $repo = $this->store($this->dir);
        $repo->saveWithNextRev($this->row('r1'));
        $saved = $repo->saveWithNextRev($this->row('r2', ['name' => "Caf\xC3", 'city' => "F\xE8s", 'ok' => 'été']));
        $this->assertSame(2, $saved->rev);
        $this->assertSame(2, $repo->currentRev('ds1'), 'the rev moved');
        $back = $this->store($this->dir)->findIn('ds1', 'r2');
        $this->assertNotNull($back, 'the row is there');
        $this->assertSame(['name' => "Caf\u{FFFD}", 'city' => "F\u{FFFD}s", 'ok' => 'été'], $back->fields);
        $this->assertSame(2, $back->rev);
        $this->assertCount(2, $this->store($this->dir)->forDataset('ds1'));
    }

    public function test_values_and_ids_round_trip_exactly(): void
    {
        $repo = $this->store($this->dir);
        $fields = ['name' => 'מרפאת שיניים', 'ville' => 'الدار البيضاء', 'note' => 'Crème brûlée "x" \\ /'];
        // Two ids of digits around one "e": numeric strings, which must never be compared as numbers.
        $saved = [$this->row('6605187966e21655', $fields), $this->row('6605187966e21654', $fields)];
        foreach ($saved as $r) { $repo->save($r); }
        $byId = [];
        foreach ($repo->forDataset('ds1') as $r) { $byId[$r->id] = $r->toArray(); }
        foreach ($saved as $r) { $this->assertSame($r->toArray(), $byId[$r->id]); }
        $order = static fn(array $rows): array => array_map(static fn(DatasetRow $r): string => $r->id, Workbook::arrivalOrder($rows));
        $this->assertSame(['6605187966e21654', '6605187966e21655'], $order($repo->forDataset('ds1')));
    }

    public function test_saves_from_many_processes_at_once_count_every_change(): void
    {
        // No increment of the change counter is lost, so a stored count is never read after a change it missed.
        $this->store($this->dir)->save($this->row('r0'));
        $repo = $this->store($this->dir);
        $calls = 0;
        $this->counted($repo, $calls);
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '$r = ' . $this->storeExpr($this->dir) . ';'
            . 'for ($i = 0; $i < 40; $i++) { $r->save(new App\Lib\Harvester\Domain\DatasetRow("r" . getmypid() . "_" . $i, "ds1", 1, ["name" => "A"], [], [], 50, "pending", null, "k" . $i)); }';
        $procs = [];
        for ($p = 0; $p < 6; $p++) { $procs[] = proc_open([PHP_BINARY, '-r', $code], [], $pipes); }
        foreach ($procs as $proc) { $this->assertSame(0, proc_close($proc)); }
        $this->assertCount(1 + 6 * 40, $this->store($this->dir)->forDataset('ds1'), 'every row saved');
        $this->counted($repo, $calls);
        $this->assertSame(2, $calls, 'the changes were counted');
    }
}
