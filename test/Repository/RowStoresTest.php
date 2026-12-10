<?php
namespace App\Test\Repository;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Repository\RowStoreConversion;
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The router: a search's rows are read where they are (its database when it has one, else its files), and with the switch
 * on its first write moves them into the database. Reads never convert.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class RowStoresTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_rowstores_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        $db = new SqliteRowRepository($this->dir);
        foreach (glob($this->dir . '/*', GLOB_ONLYDIR) ?: [] as $ds) { $db->forget(basename($ds)); }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function row(string $id, string $ds = 'ds1'): DatasetRow
    {
        return new DatasetRow($id, $ds, 1, ['name' => 'A'], [], [], 50, 'pending', null, 'k:' . $id);
    }

    /** A search on files with rows r1 to r{$n}, revs 1 to $n. */
    private function onFiles(string $ds = 'ds1', int $n = 3): void
    {
        $files = new FileRowRepository($this->dir);
        for ($i = 1; $i <= $n; $i++) { $files->saveWithNextRev($this->row('r' . $i, $ds)); }
    }

    /** A PHP process running $body with the autoloader and $dir, this test's rows folder. @return resource */
    private function child(string $body)
    {
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . '$dir = ' . var_export($this->dir, true) . ';' . $body;
        return proc_open([PHP_BINARY, '-r', $code], [], $pipes);
    }

    public function test_reads_never_convert(): void
    {
        $this->onFiles();
        $stores = new RowStores($this->dir, true);
        $this->assertCount(3, $stores->forDataset('ds1'));
        $this->assertCount(3, $stores->forDataset('ds1', ['cycle' => 1]));
        $this->assertSame('r1', $stores->findIn('ds1', 'r1')?->id);
        $this->assertSame('r2', $stores->find('r2')?->id);
        $this->assertSame([], $stores->tombstones('ds1'));
        $this->assertSame(3, $stores->currentRev('ds1'));
        $this->assertSame(7, $stores->cachedCount('ds1', 'n', static fn(): int => 7));
        $this->assertSame('v', $stores->cachedValue('ds1', 'v', 'k', static fn(): string => 'v'));
        $keys = $stores->dedupKeys('ds1');
        sort($keys);
        $this->assertSame(['k:r1', 'k:r2', 'k:r3'], $keys);
        $this->assertSame('files', $stores->storeOf('ds1'));
        $this->assertFileDoesNotExist($this->dir . '/ds1/' . SqliteRowRepository::FILE);
        $this->assertDirectoryDoesNotExist($this->dir . '/ds1/.files');
        $this->assertCount(3, glob($this->dir . '/ds1/*.json'));
        $this->assertSame([], $stores->forDataset('nothing-here'));
        $this->assertDirectoryDoesNotExist($this->dir . '/nothing-here', 'a read makes nothing');
    }

    public function test_with_the_switch_on_a_first_write_converts(): void
    {
        $writes = [
            'save' => fn(RowStores $s, string $ds) => $s->save($this->row('r4', $ds)),
            'saveWithNextRev' => fn(RowStores $s, string $ds) => $s->saveWithNextRev($this->row('r4', $ds)),
            'modify' => fn(RowStores $s, string $ds) => $s->modify($ds, 'r1', static fn(DatasetRow $r) => $r->with(['reviewState' => 'kept'])),
            'mergeRows' => fn(RowStores $s, string $ds) => $s->mergeRows($ds, 'r1', 'r2', static fn(DatasetRow $a, DatasetRow $b): array => ['save' => [$a], 'remove' => 'r2', 'into' => 'r1']),
            'deleteForDataset' => fn(RowStores $s, string $ds) => $s->deleteForDataset($ds),
        ];
        $stores = new RowStores($this->dir, true);
        foreach ($writes as $name => $write) {
            $ds = 'ds_' . $name;
            $this->onFiles($ds);
            $write($stores, $ds);
            $this->assertSame('db', $stores->storeOf($ds), "$name converts it");
            $this->assertSame([], glob("{$this->dir}/{$ds}/*.json"), "$name: its row files moved");
            $this->assertCount(1, glob("{$this->dir}/{$ds}/.files/*"), "$name: into one folder");
        }
        $db = new SqliteRowRepository($this->dir);
        $this->assertCount(4, $db->forDataset('ds_save'), 'each write landed in the database');
        $this->assertSame(3, $db->currentRev('ds_save'));
        $this->assertSame(4, $db->currentRev('ds_saveWithNextRev'));
        $this->assertSame('kept', $db->findIn('ds_modify', 'r1')?->reviewState);
        $this->assertSame(4, $db->currentRev('ds_modify'));
        $this->assertSame(['r2'], array_keys($db->tombstones('ds_mergeRows')));
        $this->assertSame([], $db->forDataset('ds_deleteForDataset'));
        $this->assertSame(3, $db->currentRev('ds_deleteForDataset'), 'cleared, the counter kept');
    }

    public function test_with_the_switch_off_nothing_converts_and_db_searches_stay_db(): void
    {
        $this->onFiles('ds1');
        $this->onFiles('ds2');
        (new RowStoreConversion($this->dir))->toDb('ds2');
        $stores = new RowStores($this->dir, false);

        $this->assertSame(4, $stores->saveWithNextRev($this->row('r4', 'ds1'))->rev);
        $stores->modify('ds1', 'r1', static fn(DatasetRow $r) => $r->with(['reviewState' => 'kept']));
        $this->assertSame('files', $stores->storeOf('ds1'));
        $this->assertFileExists($this->dir . '/ds1/r4.json');
        $this->assertFileDoesNotExist($this->dir . '/ds1/' . SqliteRowRepository::FILE);
        $this->assertDirectoryDoesNotExist($this->dir . '/ds1/.files');

        $this->assertSame(4, $stores->saveWithNextRev($this->row('r4', 'ds2'))->rev);
        $this->assertSame('kept', $stores->modify('ds2', 'r1', static fn(DatasetRow $r) => $r->with(['reviewState' => 'kept']))?->reviewState);
        $this->assertSame('db', $stores->storeOf('ds2'));
        $this->assertSame([], glob($this->dir . '/ds2/*.json'), 'no file a row');
        $this->assertCount(4, $stores->forDataset('ds2'));
        $this->assertSame(5, (new SqliteRowRepository($this->dir))->currentRev('ds2'));
    }

    public function test_a_new_search_starts_in_the_database_when_on(): void
    {
        $stores = new RowStores($this->dir, true);
        $this->assertSame(1, $stores->saveWithNextRev($this->row('r1'))->rev);
        $this->assertSame('db', $stores->storeOf('ds1'));
        $this->assertSame([], glob($this->dir . '/ds1/*.json'));
        $this->assertDirectoryDoesNotExist($this->dir . '/ds1/.files', 'nothing to keep');
        $this->assertSame(['r1'], array_map(static fn(DatasetRow $r): string => $r->id, (new SqliteRowRepository($this->dir))->forDataset('ds1')));
    }

    /** Review Focus 2: a pass worker and a web mark writing the same search's first rows at once. */
    public function test_two_processes_writing_an_unconverted_search_at_once(): void
    {
        $files = new FileRowRepository($this->dir);
        $files->save($this->row('seed'));
        $files->deleteForDataset('ds1');   // a search on files with nothing but its change count
        $go = $this->dir . '/go';
        $body = '$s = new App\Lib\Harvester\Repository\RowStores($dir, true);'
            . '$until = microtime(true) + 10; while (!file_exists(' . var_export($go, true) . ') && microtime(true) < $until) { usleep(500); }'
            . 'for ($i = 0; $i < 40; $i++) { $s->saveWithNextRev(new App\Lib\Harvester\Domain\DatasetRow("p" . getmypid() . "_" . $i, "ds1", 1, ["name" => "A"], [], [], 50, "pending", null, "k" . $i)); }';
        $procs = [$this->child($body), $this->child($body)];
        touch($go);
        foreach ($procs as $proc) { $this->assertSame(0, proc_close($proc)); }

        $db = new SqliteRowRepository($this->dir);
        $this->assertTrue($db->has('ds1'));
        $revs = array_map(static fn(DatasetRow $r): int => $r->rev, $db->forDataset('ds1'));
        sort($revs);
        $this->assertSame(range(1, 80), $revs, 'every row, every rev once');
        $this->assertSame(80, $db->currentRev('ds1'));
        $this->assertCount(1, glob($this->dir . '/ds1/.files/*'), 'converted once');
        $this->assertSame([], glob($this->dir . '/ds1/*.json'));
    }

    /** Review Focus 4: this process holds an open connection to the database another process puts back on files. */
    public function test_a_write_after_back_from_another_process_lands_in_files(): void
    {
        $stores = new RowStores($this->dir, true);
        $stores->saveWithNextRev($this->row('r1'));
        $stores->saveWithNextRev($this->row('r2'));
        $this->assertCount(2, $stores->forDataset('ds1'));

        $this->assertSame(0, proc_close($this->child('(new App\Lib\Harvester\Repository\RowStoreConversion($dir))->toFiles("ds1");')));

        $this->assertSame(3, $stores->saveWithNextRev($this->row('r3'))->rev);
        $this->assertSame('files', $stores->storeOf('ds1'));
        $this->assertFileExists($this->dir . '/ds1/r3.json');
        $this->assertFileDoesNotExist($this->dir . '/ds1/' . SqliteRowRepository::FILE);
        $this->assertCount(3, $stores->forDataset('ds1'));
        [$kept] = glob($this->dir . '/ds1/.files/*');
        $moved = new \PDO('sqlite:' . $kept . '/' . SqliteRowRepository::FILE);
        $this->assertSame(['r1', 'r2'], $moved->query('select id from rows order by id')->fetchAll(\PDO::FETCH_COLUMN), 'the moved database as it was');
        $this->assertSame('2', $moved->query("select v from meta where k = 'rev'")->fetchColumn());
    }

    /** A read while another process moves the search's rows either way finds every row: it reads again where they went. */
    public function test_a_read_while_the_rows_move_finds_them_all(): void
    {
        $this->onFiles('ds1', 30);
        $stores = new RowStores($this->dir, false);
        $proc = $this->child('$c = new App\Lib\Harvester\Repository\RowStoreConversion($dir);'
            . 'for ($i = 0; $i < 12; $i++) { $c->toDb("ds1"); usleep(20000); $c->toFiles("ds1"); usleep(20000); }');
        // A row file moved away between the folder's listing and its read is logged by the file store as unreadable.
        $was = ini_set('error_log', $this->dir . '/error.log');
        try {
            $reads = 0;
            do {
                $status = proc_get_status($proc);
                $this->assertCount(30, $stores->forDataset('ds1'), 'read ' . ++$reads . ' found every row');
            } while ($status['running']);
        } finally {
            ini_set('error_log', (string) $was);
            if (proc_get_status($proc)['running']) { proc_terminate($proc); }
            proc_close($proc);
        }
        $this->assertSame(0, $status['exitcode']);
    }

    /** Review M2: a failed conversion is noted in the search's folder, so no other process tries it on every write. */
    public function test_a_failed_conversion_is_noted_and_not_tried_again_until_the_command(): void
    {
        $this->onFiles();
        $bad = $this->dir . '/ds1/r2.json';
        $good = (string) file_get_contents($bad);
        file_put_contents($bad, '{"id":');
        $log = $this->dir . '/error.log';
        $was = ini_set('error_log', $log);
        try {
            (new RowStores($this->dir, true))->save($this->row('r4'));
        } finally {
            ini_set('error_log', (string) $was);
        }
        $marker = $this->dir . '/ds1/' . RowStoreConversion::FAILED;
        $this->assertFileExists($marker);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ .*r2\.json/', (string) file_get_contents($marker), 'when and why');
        $this->assertSame(trim((string) file_get_contents($marker)), (new RowStoreConversion($this->dir))->failure('ds1'));

        // Mended, but noted: another process (its own memory of failures empty) still writes to the files.
        file_put_contents($bad, $good);
        $this->assertSame(0, proc_close($this->child('(new App\Lib\Harvester\Repository\RowStores($dir, true))->save('
            . 'new App\Lib\Harvester\Domain\DatasetRow("r5", "ds1", 1, ["name" => "A"], [], [], 50, "pending", null, "k:r5"));')));
        $this->assertFileExists($this->dir . '/ds1/r5.json');
        $this->assertFileDoesNotExist($this->dir . '/ds1/' . SqliteRowRepository::FILE);

        // The command clears it and converts.
        $conversion = new RowStoreConversion($this->dir);
        $this->assertTrue($conversion->clearFailed('ds1'));
        $this->assertFalse($conversion->clearFailed('ds1'));
        $this->assertSame(5, $conversion->toDb('ds1')['rows']);
        $this->assertNull($conversion->failure('ds1'));
    }

    /** Review M6: a process running as another user than the rows folder's owner (a script run as root) never converts. */
    public function test_a_process_not_running_as_the_owner_leaves_searches_on_files(): void
    {
        $this->onFiles();
        $other = (int) fileowner($this->dir) + 1;
        $log = $this->dir . '/error.log';
        $was = ini_set('error_log', $log);
        try {
            $stores = new RowStores($this->dir, true, $other);
            $stores->save($this->row('r4'));
            $stores->saveWithNextRev($this->row('r5'));
            $stores->save($this->row('n1', 'ds2'));
        } finally {
            ini_set('error_log', (string) $was);
        }
        foreach (['ds1', 'ds2'] as $ds) {
            $this->assertSame('files', $stores->storeOf($ds), "$ds stays on files");
            $this->assertFileDoesNotExist("{$this->dir}/{$ds}/" . SqliteRowRepository::FILE);
            $this->assertFileDoesNotExist("{$this->dir}/{$ds}/" . RowStoreConversion::FAILED, 'not a failure to note');
        }
        $this->assertCount(5, $stores->forDataset('ds1'));
        $this->assertSame(4, $stores->currentRev('ds1'));
        $lines = file($log, FILE_IGNORE_NEW_LINES);
        $this->assertCount(2, $lines, 'once a search');
        $this->assertStringContainsString("uid {$other}, not as the owner", $lines[0]);

        // Before the rows folder is made, the storage folder's owner decides.
        $fresh = $this->dir . '/fresh-storage/rows';
        mkdir(dirname($fresh));
        $was = ini_set('error_log', $log);
        try {
            (new RowStores($fresh, true, $other))->save($this->row('n1', 'ds3'));
        } finally {
            ini_set('error_log', (string) $was);
        }
        $this->assertFileDoesNotExist($fresh . '/ds3/' . SqliteRowRepository::FILE);
        $this->assertFileExists($fresh . '/ds3/n1.json');

        (new RowStores($this->dir, true, (int) fileowner($this->dir)))->save($this->row('r6'));
        $this->assertSame('db', (new RowStores($this->dir, false))->storeOf('ds1'), 'the owner converts it');
    }
}
