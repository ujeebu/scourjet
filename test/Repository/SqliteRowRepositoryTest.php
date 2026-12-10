<?php
namespace App\Test\Repository;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * What the SQLite store does beyond the contract both stores pass: one WAL file a search, a row and its rev in one
 * transaction, rows read again only after a change, a whole database written for a conversion, and reads that never make
 * a file.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class SqliteRowRepositoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_sqliterows_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        $repo = new SqliteRowRepository($this->dir);
        foreach (['ds1', 'ds2'] as $ds) { $repo->forget($ds); }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function row(string $id, array $fields = ['name' => 'A'], string $ds = 'ds1'): DatasetRow
    {
        return new DatasetRow($id, $ds, 1, $fields, [], [], 50, 'pending', null, 'k:' . $id);
    }

    /** @return list<string> */
    private static function ids(array $rows): array
    {
        $ids = array_map(static fn(DatasetRow $r): string => $r->id, $rows);
        sort($ids);
        return $ids;
    }

    /** A PHP process running $body with $r the store over this test's folder. @return resource */
    private function child(string $body)
    {
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '$r = new App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository(' . var_export($this->dir, true) . ');' . $body;
        return proc_open([PHP_BINARY, '-r', $code], [], $pipes);
    }

    public function test_a_reader_never_sees_a_rev_without_its_row(): void
    {
        $repo = new SqliteRowRepository($this->dir);
        $proc = $this->child('for ($i = 1; $i <= 200; $i++) { $r->saveWithNextRev(new App\Lib\Harvester\Domain\DatasetRow("r" . $i, "ds1", 1, ["name" => "A"], [], [], 50, "pending", null, "k" . $i)); }');
        try {
            do {
                $status = proc_get_status($proc);
                $rev = $repo->currentRev('ds1');
                $revs = array_map(static fn(DatasetRow $r): int => $r->rev, $repo->forDataset('ds1'));
                $missing = array_values(array_diff($rev > 0 ? range(1, $rev) : [], $revs));
                $this->assertSame([], $missing, "rev $rev read: every row up to it is there");
            } while ($status['running']);
        } finally {
            if (proc_get_status($proc)['running']) { proc_terminate($proc); }   // a failure: the child stops writing before tearDown
            proc_close($proc);
        }
        $this->assertSame(0, $status['exitcode']);
        $this->assertSame(200, $repo->currentRev('ds1'));
        $this->assertCount(200, $repo->forDataset('ds1'));
    }

    public function test_the_file_is_wal_and_rows_are_one_table(): void
    {
        $repo = new SqliteRowRepository($this->dir);
        $first = $this->row('r1', ['name' => 'Crème brûlée', 'url' => 'https://a.example/x']);
        $repo->save($first);
        $repo->saveWithNextRev($this->row('r2'));
        $path = $this->dir . '/ds1/' . SqliteRowRepository::FILE;
        $this->assertTrue($repo->has('ds1'));
        $this->assertSame([], glob($this->dir . '/ds1/*.json'), 'no file a row');
        $pdo = new \PDO('sqlite:' . $path);
        $this->assertSame('wal', $pdo->query('PRAGMA journal_mode')->fetchColumn());
        $this->assertSame(2, (int) $pdo->query('select count(*) from rows')->fetchColumn());
        $this->assertSame(
            json_encode($first->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $pdo->query("select data from rows where id = 'r1'")->fetchColumn(),
            'the row as JSON, its text as written',
        );
    }

    public function test_rows_are_read_again_only_after_a_change(): void
    {
        $repo = new SqliteRowRepository($this->dir);
        $repo->save($this->row('r1'));
        $repo->save($this->row('r2'));
        $first = $repo->forDataset('ds1');
        $again = (new SqliteRowRepository($this->dir))->forDataset('ds1');
        $this->assertSame($first[0], $again[0], 'nothing changed: the rows already read, not read again');
        $this->assertSame(['r1', 'r2'], self::ids($repo->forDataset('ds1', ['cycle' => 1])), 'a filter, on the rows kept');

        (new SqliteRowRepository($this->dir))->modify('ds1', 'r1', static fn(DatasetRow $r) => $r->with(['fields' => ['name' => 'B']]), false);
        $this->assertSame('B', $repo->findIn('ds1', 'r1')->fields['name']);
        $this->assertSame('B', array_values(array_filter($repo->forDataset('ds1'), static fn(DatasetRow $r): bool => $r->id === 'r1'))[0]->fields['name'], 'a change in place');

        $this->assertSame(0, proc_close($this->child('$r->save(new App\Lib\Harvester\Domain\DatasetRow("r3", "ds1", 1, ["name" => "C"], [], [], 50, "pending", null, "k:r3"));')));
        $kept = $repo->forDataset('ds1');
        $this->assertSame(['r1', 'r2', 'r3'], self::ids($kept), 'a save by another process');

        $repo->forget('ds1');
        $read = $repo->forDataset('ds1');
        $this->assertNotSame($kept[0], $read[0], 'forgotten: read again');
        $this->assertSame($kept[0]->toArray(), $read[0]->toArray());
    }

    public function test_import_writes_a_whole_database_at_the_path_and_nothing_beside_it(): void
    {
        $repo = new SqliteRowRepository($this->dir);
        mkdir($this->dir . '/ds1');
        $new = $this->dir . '/ds1/' . SqliteRowRepository::FILE . '.new';
        file_put_contents($new, 'left by an attempt that stopped');
        $rows = [$this->row('a')->with(['rev' => 7]), $this->row('c')->with(['rev' => 39, 'fields' => ['name' => 'מרפאת']])];
        $tombs = ['b' => ['merged_into' => 'a', 'rev' => 40, 'cycle' => 1]];
        $repo->import('ds1', $rows, $tombs, 40, 5, $new);

        $this->assertSame([SqliteRowRepository::FILE . '.new'], array_values(array_diff(scandir($this->dir . '/ds1'), ['.', '..'])), 'one file, no -wal or -shm beside it');
        $this->assertFalse($repo->has('ds1'), 'written where asked, not as the search\'s database');
        $pdo = new \PDO('sqlite:' . $new);
        $this->assertSame('wal', $pdo->query('PRAGMA journal_mode')->fetchColumn());
        $this->assertSame(['gen' => '5', 'rev' => '40'], $pdo->query('select k, v from meta order by k')->fetchAll(\PDO::FETCH_KEY_PAIR));
        $pdo = null;

        rename($new, $this->dir . '/ds1/' . SqliteRowRepository::FILE);
        $this->assertSame(array_map(static fn(DatasetRow $r): array => $r->toArray(), $rows), array_map(static fn(DatasetRow $r): array => $r->toArray(), $repo->forDataset('ds1')));
        $this->assertSame($tombs, $repo->tombstones('ds1'));
        $this->assertSame(40, $repo->currentRev('ds1'));
        $this->assertSame(41, $repo->saveWithNextRev($this->row('d'))->rev);
    }

    /** import() replaces whatever is at its path: never the search's own database, however the path is spelled. */
    public function test_import_never_writes_over_the_live_database(): void
    {
        $repo = new SqliteRowRepository($this->dir);
        $repo->saveWithNextRev($this->row('r1'));
        foreach (['/ds1/', '/ds1/./', '//ds1/'] as $spelled) {
            try {
                $repo->import('ds1', [], [], 0, 0, $this->dir . $spelled . SqliteRowRepository::FILE);
                $this->fail("refused: {$spelled}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('live', $e->getMessage());
            }
        }
        $this->assertSame(['r1'], self::ids($repo->forDataset('ds1')), 'the database as it was');
        $this->assertSame(1, $repo->currentRev('ds1'));
    }

    public function test_reads_never_make_a_database(): void
    {
        $repo = new SqliteRowRepository($this->dir);
        $this->assertSame([], $repo->forDataset('ds1'));
        $this->assertSame(0, $repo->currentRev('ds1'));
        $this->assertSame([], $repo->tombstones('ds1'));
        $this->assertSame([], $repo->dedupKeys('ds1'));
        $this->assertNull($repo->findIn('ds1', 'r1'));
        $this->assertNull($repo->find('r1'));
        $this->assertSame(3, $repo->cachedCount('ds1', 'n', static fn(): int => 3));
        $this->assertNull($repo->modify('ds1', 'r1', static fn(DatasetRow $r) => $r));
        $this->assertNull($repo->mergeRows('ds1', 'r1', 'r2', static fn() => ['save' => []]));
        $this->assertSame(0, $repo->deleteForDataset('ds1'));
        $this->assertFalse($repo->delete('r1'));
        $this->assertFalse($repo->has('ds1'));
        $this->assertFalse(file_exists($this->dir . '/ds1/' . SqliteRowRepository::FILE));
        $this->assertSame([], $repo->forDataset('../ds1'), 'ids are checked');
    }

    /** The search put back on files by another process between a read's check that its database exists and the open. */
    public function test_a_database_moved_away_before_the_open_is_never_made_again(): void
    {
        (new SqliteRowRepository($this->dir))->saveWithNextRev($this->row('r1'));
        (new SqliteRowRepository($this->dir))->forget('ds1');
        $live = $this->dir . '/ds1/' . SqliteRowRepository::FILE;
        mkdir($this->dir . '/moved');
        $repo = new SqliteRowRepository($this->dir, function (string $path) use ($live): void {
            $this->assertSame($live, $path);
            foreach (['', '-wal', '-shm'] as $s) { if (file_exists($live . $s)) { rename($live . $s, $this->dir . '/moved/' . SqliteRowRepository::FILE . $s); } }
        });
        $this->assertSame([], $repo->forDataset('ds1'), 'an absent search');
        $this->assertFalse(file_exists($live), 'no empty database made where it was');
        $this->assertFalse($repo->has('ds1'));
        $this->assertSame(0, $repo->currentRev('ds1'));
    }

    /** Another process put the search back on files, then converted it again: the old file is never read or written. */
    public function test_a_database_replaced_underneath_is_opened_again(): void
    {
        $repo = new SqliteRowRepository($this->dir);
        $repo->saveWithNextRev($this->row('old'));
        $this->assertSame(['old'], self::ids($repo->forDataset('ds1')));

        $live = $this->dir . '/ds1/' . SqliteRowRepository::FILE;
        mkdir($this->dir . '/moved');
        foreach (['', '-wal', '-shm'] as $s) { if (file_exists($live . $s)) { rename($live . $s, $this->dir . '/moved/' . SqliteRowRepository::FILE . $s); } }
        $repo->import('ds1', [$this->row('new')->with(['rev' => 9])], [], 9, 0, $live . '.new');
        rename($live . '.new', $live);

        $this->assertSame(['new'], self::ids($repo->forDataset('ds1')));
        $this->assertSame(10, $repo->saveWithNextRev($this->row('next'))->rev);
        $moved = new \PDO('sqlite:' . $this->dir . '/moved/' . SqliteRowRepository::FILE);
        $this->assertSame(['old'], $moved->query('select id from rows')->fetchAll(\PDO::FETCH_COLUMN), 'the moved file as it was');
    }
}
