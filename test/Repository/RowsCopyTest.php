<?php
namespace App\Test\Repository;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\{RowsCopy, RowStoreConversion, RowStores};
use App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository;
use App\Test\Support\TestDir;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * A search's rows folder copied: its database by SQLite, its other files as they are, times kept; never SQLite's own files
 * beside the database, a conversion's unfinished rows.db.new (with its -wal and -shm), the files kept from before (.files/)
 * or a file being written (.*.tmp). A search that moves between its files and its database during its copy is copied again.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class RowsCopyTest extends TestCase
{
    private const ID = 'dddd0000copy0004';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_rowscopy_');
    }

    protected function tearDown(): void
    {
        (new SqliteRowRepository($this->dir . '/live'))->forget(self::ID);
        (new SqliteRowRepository($this->dir . '/copy'))->forget(self::ID);
        TestDir::remove($this->dir, 'sj_rowscopy_');
    }

    public function test_only_the_search_s_own_files_and_its_database_are_copied(): void
    {
        $row = static fn(int $i): DatasetRow => new DatasetRow("r$i", self::ID, 1, ['name' => "Clinic $i"], [], [], 80, 'pending', null, "r$i");
        $onFiles = new RowStores($this->dir . '/live', false);
        foreach ([1, 2] as $i) { $onFiles->saveWithNextRev($row($i)); }
        (new RowStores($this->dir . '/live', true))->saveWithNextRev($row(3));   // the search moves into its database, its files into .files/
        (new SqliteRowRepository($this->dir . '/live'))->forget(self::ID);
        $from = $this->dir . '/live/' . self::ID;
        $this->assertFileExists($from . '/rows.db');
        // A conversion stopped before its rename, and files being written. (The live database's own -wal and -shm are left out
        // too: SearchFilesTest and StorageCopyTest copy one a connection holds open.)
        foreach (['rows.db.new', 'rows.db.new-wal', 'rows.db.new-shm', 'rows.db.new-journal', '.count.json.0a1b2c3d.tmp', '.rows.db.0a1b2c3d.tmp'] as $f) {
            file_put_contents("$from/$f", 'not to be copied');
        }
        file_put_contents("$from/.memo.json", '{}');
        touch("$from/.memo.json", 1700000000);
        $this->assertNotSame([], glob("$from/.files/*/r1.json") ?: [], 'the files kept from before');

        $n = RowsCopy::folder($from, $this->dir . '/copy/' . self::ID);

        $copied = array_values(array_diff(scandir($this->dir . '/copy/' . self::ID) ?: [], ['.', '..']));
        sort($copied);
        $this->assertSame(['.memo.json', '.rev.lock', 'rows.db'], $copied, 'no rows.db.new*, no .files/, no .*.tmp');
        $this->assertSame(3, $n);
        $this->assertSame(1700000000, filemtime($this->dir . '/copy/' . self::ID . '/.memo.json'), 'its time kept');
        $rows = new RowStores($this->dir . '/copy', false);
        $this->assertSame(['db', 3, 3], [$rows->storeOf(self::ID), count($rows->forDataset(self::ID)), $rows->currentRev(self::ID)]);
    }

    /** A search on files with rows r1 to r3 in the live storage: its folder. */
    private function onFiles(): string
    {
        $files = new RowStores($this->dir . '/live', false);
        foreach ([1, 2, 3] as $i) {
            $files->saveWithNextRev(new DatasetRow("r$i", self::ID, 1, ['name' => "Clinic $i"], [], [], 80, 'pending', null, "r$i"));
        }
        return $this->dir . '/live/' . self::ID;
    }

    /** @return array{0: string, 1: int, 2: int, 3: list<string>} the copy's store, rows, rev, and the names in its folder */
    private function copied(): array
    {
        (new SqliteRowRepository($this->dir . '/copy'))->forget(self::ID);
        $rows = new RowStores($this->dir . '/copy', false);
        $names = array_values(array_diff(scandir($this->dir . '/copy/' . self::ID) ?: [], ['.', '..']));
        sort($names);
        return [$rows->storeOf(self::ID), count($rows->forDataset(self::ID)), $rows->currentRev(self::ID), $names];
    }

    /** Review M3: the files listed, then the search moves into its database: copied again, from its database. */
    public function test_a_search_moving_into_its_database_meanwhile_is_copied_again(): void
    {
        $from = $this->onFiles();
        $tries = [];
        RowsCopy::folder($from, $this->dir . '/copy/' . self::ID, function (int $try) use (&$tries): void {
            $tries[] = $try;
            if ($try === 1) { (new RowStoreConversion($this->dir . '/live'))->toDb(self::ID); }
        });
        $this->assertSame([1, 2], $tries);
        $this->assertSame(['db', 3, 3, ['.rev.lock', 'rows.db']], $this->copied(), 'no row file of the first copy left');
    }

    /** Review M3: the database listed, then the search moves back on its files: copied again, from its files. */
    public function test_a_search_moving_back_meanwhile_is_copied_again(): void
    {
        $from = $this->onFiles();
        (new RowStoreConversion($this->dir . '/live'))->toDb(self::ID);
        $tries = [];
        RowsCopy::folder($from, $this->dir . '/copy/' . self::ID, function (int $try) use (&$tries): void {
            $tries[] = $try;
            if ($try === 1) { (new RowStoreConversion($this->dir . '/live'))->toFiles(self::ID); }
        });
        $this->assertSame([1, 2], $tries);
        [$store, $rows, $rev, $names] = $this->copied();
        $this->assertSame(['files', 3, 3], [$store, $rows, $rev]);
        $this->assertNotContains('rows.db', $names);
        $this->assertContains('.store', $names, 'pinned, as the live one');
        $this->assertContains('r1.json', $names);
    }

    /** Review M3: a search that moves again during the second copy stops it. */
    public function test_a_search_moving_twice_stops_the_copy(): void
    {
        $from = $this->onFiles();
        $conversion = new RowStoreConversion($this->dir . '/live');
        try {
            RowsCopy::folder($from, $this->dir . '/copy/' . self::ID, static function (int $try) use ($conversion): void {
                $try === 1 ? $conversion->toDb(self::ID) : $conversion->toFiles(self::ID);
            });
            $this->fail('it moved twice');
        } catch (\RuntimeException $e) {
            $this->assertSame("The rows of {$from} moved between its files and its database during its copy, twice", $e->getMessage());
        }
    }
}
