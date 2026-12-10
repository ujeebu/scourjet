<?php
namespace App\Test\Repository;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Repository\RowStoreConversion;
use App\Lib\Harvester\Repository\RowStoreConversionFailed;
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * A search's rows moved from its JSON files into its SQLite file and back: everything copied and checked before the move
 * takes effect, the old files kept in .files/, and nothing changed when anything is wrong.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class RowStoreConversionTest extends TestCase
{
    /** The rows folder (storage/rows). */
    private string $dir;

    /** The search's folder. */
    private string $ds;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_rowconv_' . bin2hex(random_bytes(4));
        $this->ds = $this->dir . '/ds1';
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        (new SqliteRowRepository($this->dir))->forget('ds1');
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function row(string $id, array $fields = ['name' => 'A']): DatasetRow
    {
        return new DatasetRow($id, 'ds1', 1, $fields, [], [], 50, 'pending', null, 'k:' . $id);
    }

    /**
     * A search on files: 30 rows (33 saved, 3 merged into others: tombstones), its rev counter at 40, 5 changes without a
     * rev, and a stored count.
     */
    private function onFiles(): FileRowRepository
    {
        $files = new FileRowRepository($this->dir);
        for ($i = 1; $i <= 33; $i++) {
            $files->saveWithNextRev($this->row(sprintf('r%02d', $i), ['name' => 'Row ' . $i, 'ville' => 'الدار البيضاء']));
        }
        foreach ([[1, 31], [2, 32], [3, 33]] as [$a, $b]) {
            $files->mergeRows('ds1', sprintf('r%02d', $a), sprintf('r%02d', $b), static fn(DatasetRow $x, DatasetRow $y): array => [
                'save' => [$x->with(['fields' => $x->fields + ['phone' => '1']])], 'remove' => $y->id, 'into' => $x->id,
            ]);
        }
        file_put_contents($this->ds . '/.rev', '40');
        file_put_contents($this->ds . '/.gen', '5');
        $files->cachedCount('ds1', 'n', static fn(): int => 30);
        return $files;
    }

    /** @return array<string, array> each row as an array, by id */
    private static function byId(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) { $out[$r->id] = $r->toArray(); }
        ksort($out);
        return $out;
    }

    private static function sorted(array $a): array
    {
        ksort($a);
        return $a;
    }

    /** @return list<string> the names in a folder */
    private static function names(string $dir): array
    {
        return array_values(array_diff(scandir($dir), ['.', '..']));
    }

    /** @return list<string> every path under a folder with its size: what a move or a stray file would change */
    private static function tree(string $dir): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $path => $f) { $out[] = substr($path, strlen($dir)) . ($f->isDir() ? '/' : ' ' . $f->getSize()); }
        sort($out);
        return $out;
    }

    private static function gen(string $db): string
    {
        return (string) (new \PDO('sqlite:' . $db))->query("select v from meta where k = 'gen'")->fetchColumn();
    }

    public function test_to_db_copies_everything_and_keeps_the_files(): void
    {
        $files = $this->onFiles();
        $rows = self::byId($files->forDataset('ds1'));
        $tombs = self::sorted($files->tombstones('ds1'));
        $this->assertCount(30, $rows);
        $this->assertCount(3, $tombs);
        $before = self::names($this->ds);

        $out = (new RowStoreConversion($this->dir))->toDb('ds1');

        $this->assertSame(['rows' => 30, 'rev' => 40], ['rows' => $out['rows'], 'rev' => $out['rev']]);
        $this->assertIsInt($out['ms']);
        $kept = glob($this->ds . '/.files/*');
        $this->assertCount(1, $kept);
        $this->assertMatchesRegularExpression('/^\d{8}T\d{6}Z$/', basename($kept[0]), 'a UTC stamp');
        $this->assertSame(array_values(array_diff($before, ['.rev.lock'])), self::names($kept[0]), 'every row file and dotfile but the lock, kept');
        $this->assertSame(['.files', '.rev.lock', 'rows.db'], self::names($this->ds), 'the database in their place, nothing beside it');

        $db = new SqliteRowRepository($this->dir);
        $this->assertSame($rows, self::byId($db->forDataset('ds1')));
        $this->assertSame($tombs, self::sorted($db->tombstones('ds1')));
        $this->assertSame(40, $db->currentRev('ds1'));
        $this->assertSame('5', self::gen($this->ds . '/rows.db'));
        $this->assertSame(41, $db->saveWithNextRev($this->row('r99'))->rev, 'the counter goes on from the files\'');
    }

    /** Review Focus 3. */
    public function test_an_unreadable_row_stops_it_and_moves_nothing(): void
    {
        $this->onFiles();
        $bad = $this->ds . '/r07.json';
        file_put_contents($bad, substr((string) file_get_contents($bad), 0, 40));
        $before = self::tree($this->ds);
        try {
            (new RowStoreConversion($this->dir))->toDb('ds1');
            $this->fail('an unreadable row stops it');
        } catch (RowStoreConversionFailed $e) {
            $this->assertStringContainsString('r07.json', $e->getMessage(), 'the error names the file');
        }
        $this->assertSame($before, self::tree($this->ds), 'nothing moved: no database, no temp file');

        // The search stays on files and keeps working: with the switch on, its writes go to the files, the error logged once.
        $log = $this->dir . '/error.log';
        $was = ini_set('error_log', $log);
        try {
            $stores = new RowStores($this->dir, true);
            $this->assertSame(41, $stores->saveWithNextRev($this->row('r40'))->rev);
            $stores->save($this->row('r41'));
        } finally {
            ini_set('error_log', (string) $was);
        }
        $this->assertSame('files', $stores->storeOf('ds1'));
        $this->assertFileExists($this->ds . '/r40.json');
        $this->assertFileExists($this->ds . '/r41.json');
        $this->assertFileDoesNotExist($this->ds . '/' . SqliteRowRepository::FILE);
        $lines = file($log, FILE_IGNORE_NEW_LINES);
        $this->assertCount(1, $lines, 'logged once for the search in this process');
        $this->assertStringContainsString('r07.json', $lines[0]);
    }

    public function test_a_mismatch_found_by_the_check_stops_it(): void
    {
        $this->onFiles();
        $before = self::tree($this->ds);
        $conversion = new RowStoreConversion($this->dir, static function (string $new): void {
            (new \PDO('sqlite:' . $new))->exec("update rows set data = json_set(data, '$.fields.name', 'Not as read') where id = 'r05'");
        });
        try {
            $conversion->toDb('ds1');
            $this->fail('a row that differs stops it');
        } catch (RowStoreConversionFailed $e) {
            $this->assertStringContainsString('r05', $e->getMessage(), 'the error names the row');
        }
        $this->assertSame($before, self::tree($this->ds), 'nothing moved, the new file gone');
    }

    /** Review Focus 1: rows.db in place, three row files not moved yet. */
    public function test_leftover_files_after_an_interruption_are_ignored_then_moved(): void
    {
        $this->onFiles();
        $conversion = new RowStoreConversion($this->dir);
        $conversion->toDb('ds1');
        [$kept] = glob($this->ds . '/.files/*');
        foreach (['r04', 'r05', 'r06'] as $id) { rename("{$kept}/{$id}.json", "{$this->ds}/{$id}.json"); }
        // One left behind older than its row: a read from it would show it.
        file_put_contents("{$this->ds}/r05.json", json_encode($this->row('r05', ['name' => 'Stale'])->toArray()));

        $stores = new RowStores($this->dir, true);
        $this->assertSame('db', $stores->storeOf('ds1'));
        $this->assertCount(30, $stores->forDataset('ds1'));
        $this->assertSame('Row 5', $stores->findIn('ds1', 'r05')->fields['name']);
        $this->assertSame('Row 5', $stores->find('r05')->fields['name']);
        $this->assertSame(40, $stores->currentRev('ds1'));
        $this->assertFileExists("{$this->ds}/r05.json", 'a read moves nothing');

        $this->assertSame(41, $stores->saveWithNextRev($this->row('r50'))->rev);
        $this->assertSame([], glob($this->ds . '/*.json'), 'the next write moved them');
        $moved = array_values(array_diff(glob($this->ds . '/.files/*'), [$kept]));
        $this->assertCount(1, $moved);
        $this->assertSame(['r04.json', 'r05.json', 'r06.json'], self::names($moved[0]));
        $this->assertCount(31, $stores->forDataset('ds1'));

        // And so does converting it again (the command).
        rename("{$kept}/r07.json", "{$this->ds}/r07.json");
        $out = $conversion->toDb('ds1');
        $this->assertSame([31, 41], [$out['rows'], $out['rev']]);
        $this->assertSame([], glob($this->ds . '/*.json'));
        $this->assertCount(3, glob($this->ds . '/.files/*'));
    }

    /**
     * Review I2: a row file found beside a converted search's database (a worker of an older release still writing files)
     * is moved aside by the next write as any leftover, and said in the error log: the search, how many, where.
     */
    public function test_row_files_moved_aside_are_logged(): void
    {
        $this->onFiles();
        $conversion = new RowStoreConversion($this->dir);
        $conversion->toDb('ds1');
        file_put_contents("{$this->ds}/r90.json", json_encode($this->row('r90')->toArray()));
        file_put_contents("{$this->ds}/r91.json", json_encode($this->row('r91')->toArray()));
        file_put_contents("{$this->ds}/.rev", '2');
        $log = $this->dir . '/error.log';
        $was = ini_set('error_log', $log);
        try {
            $this->assertSame(3, $conversion->moveLeftovers('ds1'));
            $this->assertSame(0, $conversion->moveLeftovers('ds1'), 'nothing left: nothing said');
            file_put_contents("{$this->ds}/.gen", '3');
            $this->assertSame(1, $conversion->moveLeftovers('ds1'), 'no row file: nothing said');
        } finally {
            ini_set('error_log', (string) $was);
        }
        $lines = file($log, FILE_IGNORE_NEW_LINES);
        $this->assertCount(1, $lines);
        $archive = array_values(array_filter(glob($this->ds . '/.files/*'), static fn(string $d): bool => is_file($d . '/r90.json')));
        $this->assertCount(1, $archive);
        $this->assertStringContainsString("SJ rows of search ds1: 2 row file(s) found beside its database, moved into {$archive[0]}", $lines[0]);
    }

    /** SQLite reads a -wal it finds beside a database as that database's: one left where the new database goes is moved aside first. */
    public function test_a_journal_left_where_the_database_goes_is_moved_aside(): void
    {
        $this->onFiles();
        // Another database's write-ahead log, with rows in it, where rows.db is about to go (a move back stopped half way).
        mkdir($this->dir . '/other');
        $other = new \PDO('sqlite:' . $this->dir . '/other/' . SqliteRowRepository::FILE);
        $other->exec('PRAGMA journal_mode=WAL');
        $other->exec('create table rows (id text primary key, data text)');
        $other->exec("insert into rows values ('x1', '{}'), ('x2', '{}')");
        copy($this->dir . '/other/rows.db-wal', $this->ds . '/rows.db-wal');
        copy($this->dir . '/other/rows.db-shm', $this->ds . '/rows.db-shm');
        $other = null;

        (new RowStoreConversion($this->dir))->toDb('ds1');

        [$kept] = glob($this->ds . '/.files/*');
        $this->assertContains('rows.db-wal', self::names($kept), 'kept aside with the files');
        $db = new SqliteRowRepository($this->dir);
        $this->assertCount(30, $db->forDataset('ds1'), 'the files\' rows, and nothing of the other database\'s');
        $this->assertSame(40, $db->currentRev('ds1'));
    }

    public function test_back_writes_the_files_and_pins_the_search(): void
    {
        $this->onFiles();
        $conversion = new RowStoreConversion($this->dir);
        $conversion->toDb('ds1');
        $db = new SqliteRowRepository($this->dir);
        $this->assertSame(41, $db->saveWithNextRev($this->row('r40'))->rev);
        $db->modify('ds1', 'r10', static fn(DatasetRow $r) => $r->with(['reviewState' => 'kept']), false);
        $rows = self::byId($db->forDataset('ds1'));
        $tombs = self::sorted($db->tombstones('ds1'));
        // Another connection still open, as another process's would be: the database's -wal and -shm stay beside it.
        $other = new \PDO('sqlite:' . $this->ds . '/rows.db');
        $this->assertSame(31, (int) $other->query('select count(*) from rows')->fetchColumn());
        $this->assertFileExists($this->ds . '/rows.db-wal');

        $out = $conversion->toFiles('ds1');

        $this->assertSame([31, 41], [$out['rows'], $out['rev']]);
        $files = new FileRowRepository($this->dir);
        $this->assertSame($rows, self::byId($files->forDataset('ds1')));
        $this->assertSame(41, $files->currentRev('ds1'));
        $this->assertSame($tombs, self::sorted($files->tombstones('ds1')));
        $this->assertSame('6', trim((string) file_get_contents($this->ds . '/.gen')), 'the changes without a rev counted on');
        foreach (['', '-wal', '-shm'] as $s) { $this->assertFileDoesNotExist($this->ds . '/rows.db' . $s); }
        $kept = glob($this->ds . '/.files/*');
        $this->assertCount(2, $kept);
        $back = array_values(array_filter($kept, static fn(string $d): bool => is_file($d . '/rows.db')));
        $this->assertCount(1, $back);
        $this->assertSame(['rows.db', 'rows.db-shm', 'rows.db-wal'], self::names($back[0]), 'the database moved whole');
        $this->assertSame('files', trim((string) file_get_contents($this->ds . '/.store')), 'pinned to its files');

        $other = null;
        $moved = new \PDO('sqlite:' . $back[0] . '/rows.db');
        $this->assertSame(31, (int) $moved->query('select count(*) from rows')->fetchColumn(), 'the moved database holds every row');
        $moved = null;

        $stores = new RowStores($this->dir, true);
        $this->assertSame('files', $stores->storeOf('ds1'));
        $this->assertSame(42, $stores->saveWithNextRev($this->row('r42'))->rev);
        $this->assertFileExists($this->ds . '/r42.json');
        $this->assertFileDoesNotExist($this->ds . '/rows.db', 'pinned: the switch does not convert it again');
    }
}
