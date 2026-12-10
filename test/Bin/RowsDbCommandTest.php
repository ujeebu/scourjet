<?php
namespace App\Test\Bin;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\RowStores;
use App\Test\Support\TestDir;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * bin/rows-db.php, run as a process on a temp storage of two searches: status says where each search's rows are kept and
 * how many, convert moves them into their database (one search or all), back puts one or all on their files and pins them
 * there, and the counts stay the same each way. A bad id or a bad command is a usage error (exit 2); a search that cannot
 * move is left as it was and named, the others moved (exit 1). convert waits for another release's pass workers.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class RowsDbCommandTest extends TestCase
{
    private const A = 'aaaa000000000001';
    private const B = 'bbbb000000000002';

    private string $dir;
    private string $storage;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_rowsdb_');
        $this->storage = $this->dir . '/storage';
        mkdir($this->storage . '/datasets', 0777, true);
        $files = new RowStores($this->storage . '/rows', false);
        foreach ([self::A => 3, self::B => 2] as $id => $n) {
            file_put_contents($this->storage . '/datasets/' . $id . '.json', json_encode(['id' => $id]));
            for ($i = 1; $i <= $n; $i++) {
                $files->saveWithNextRev(new DatasetRow($id . '-r' . $i, $id, 1, ['name' => 'Clinic ' . $i], ['url' => 'https://clinic.example/' . $i],
                    [], 80, 'pending', null, $id . '-r' . $i));
            }
        }
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_rowsdb_');
    }

    /** @param list<string> $args @return array{0: int, 1: string, 2: string} exit code, stdout, stderr */
    private function command(array $args, bool $storageFromEnv = false): array
    {
        $env = ['PATH' => (string) getenv('PATH'), 'HOME' => $this->dir];
        if (getenv('PHP_INI_SCAN_DIR') !== false) { $env['PHP_INI_SCAN_DIR'] = (string) getenv('PHP_INI_SCAN_DIR'); }
        if ($storageFromEnv) { $env['SCOURJET_STORAGE'] = $this->storage; } else { $args[] = '--storage=' . $this->storage; }
        $p = proc_open([PHP_BINARY, 'bin/rows-db.php', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2),
            \App\Lib\Net\NoNetwork::childEnv($env));
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        return [proc_close($p), $out, $err];
    }

    /**
     * status, its lines as [id, store, rows, rev, leftover files, what else it says ('' when nothing)].
     * @param bool $quiet whether it says nothing on stderr (the file store logs a row file it cannot read, and goes on)
     * @return list<array{0: string, 1: string, 2: int, 3: int, 4: int, 5: string}>
     */
    private function stores(bool $quiet = true): array
    {
        [$code, $out, $err] = $this->command(['status'], true);
        $this->assertSame([0, ''], [$code, $quiet ? $err : '']);
        $lines = [];
        $line = '/^(\S+)  (db|files)\s+(\d+) rows  rev (\d+)  (\d+) leftover files((?:  pinned to files)?(?:  conversion failed: .+)?)$/';
        foreach (explode("\n", trim($out)) as $l) {
            $this->assertMatchesRegularExpression($line, $l);
            preg_match($line, $l, $m);
            $lines[] = [$m[1], $m[2], (int) $m[3], (int) $m[4], (int) $m[5], trim($m[6])];
        }
        return $lines;
    }

    /** A pass worker of another release over this storage: `php <old release>/bin/scourjet-run.php <run> <storage>`. @return resource */
    private function oldWorker()
    {
        $bin = $this->dir . '/releases/old/bin';
        if (!is_dir($bin)) { mkdir($bin, 0777, true); }
        file_put_contents($bin . '/scourjet-run.php', '<?php echo "up\n"; sleep(30);');
        $p = proc_open([PHP_BINARY, $bin . '/scourjet-run.php', 'run1', $this->storage], [1 => ['pipe', 'w']], $pipes);
        $this->assertSame("up\n", fgets($pipes[1]), 'running');
        return $p;
    }

    public function test_status_convert_and_back(): void
    {
        $this->assertSame([[self::A, 'files', 3, 3, 0, ''], [self::B, 'files', 2, 2, 0, '']], $this->stores());

        [$code, $out, $err] = $this->command(['convert', '--all']);
        $this->assertSame([0, ''], [$code, $err]);
        $this->assertMatchesRegularExpression('/^' . self::A . '  db\s+3 rows  rev 3  \d+ ms\n' . self::B . '  db\s+2 rows  rev 2  \d+ ms\n$/', $out);
        $this->assertSame([[self::A, 'db', 3, 3, 0, ''], [self::B, 'db', 2, 2, 0, '']], $this->stores());
        $this->assertSame([], glob($this->storage . '/rows/' . self::A . '/*.json') ?: [], 'the files moved aside');
        $this->assertCount(3, glob($this->storage . '/rows/' . self::A . '/.files/*/*.json') ?: [], 'kept, not deleted');

        // A file a stopped conversion left beside the database: status counts it, convert moves it aside.
        copy((glob($this->storage . '/rows/' . self::A . '/.files/*/*.json') ?: [])[0], $this->storage . '/rows/' . self::A . '/left.json');
        $this->assertSame([self::A, 'db', 3, 3, 1, ''], $this->stores()[0]);
        [$code, $out] = $this->command(['convert', self::A], true);
        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/^' . self::A . '  db\s+3 rows  rev 3  \d+ ms\n$/', $out);
        $this->assertSame([self::A, 'db', 3, 3, 0, ''], $this->stores()[0]);

        [$code, $out, $err] = $this->command(['back', self::B]);
        $this->assertSame([0, ''], [$code, $err]);
        $this->assertMatchesRegularExpression('/^' . self::B . '  files\s+2 rows  rev 2  \d+ ms\n$/', $out);
        $this->assertSame('files', trim((string) file_get_contents($this->storage . '/rows/' . self::B . '/.store')), 'pinned on its files');
        $this->assertFileDoesNotExist($this->storage . '/rows/' . self::B . '/rows.db');
        $this->assertSame([[self::A, 'db', 3, 3, 0, ''], [self::B, 'files', 2, 2, 0, 'pinned to files']], $this->stores());
        $this->assertSame('files', (new RowStores($this->storage . '/rows', true))->storeOf(self::B));

        // Review M5: --all leaves a pinned search where it is, and says so; convert <search> unpins it.
        [$code, $out, $err] = $this->command(['convert', '--all']);
        $this->assertSame([0, ''], [$code, $err]);
        $this->assertMatchesRegularExpression('/^' . self::A . '  db\s+3 rows  rev 3  \d+ ms\n' . self::B . '  pinned to files: left there \(convert ' . self::B . ' moves it\)\n$/', $out);
        $this->assertSame([self::B, 'files', 2, 2, 0, 'pinned to files'], $this->stores()[1]);

        // Review I1: back --all puts every search in its database back on its files, pinned.
        [$code, $out, $err] = $this->command(['back', '--all']);
        $this->assertSame([0, ''], [$code, $err]);
        $this->assertMatchesRegularExpression('/^' . self::A . '  files\s+3 rows  rev 3  \d+ ms\n$/', $out, 'only the one in its database');
        $this->assertSame([[self::A, 'files', 3, 3, 0, 'pinned to files'], [self::B, 'files', 2, 2, 0, 'pinned to files']], $this->stores());

        [$code] = $this->command(['convert', self::B]);
        $this->assertSame(0, $code);
        $this->assertSame([self::B, 'db', 2, 2, 0, ''], $this->stores()[1]);
    }

    public function test_a_bad_id_or_command_is_a_usage_error(): void
    {
        foreach ([['convert', '../' . self::A], ['back', 'nosuchsearch0001'], ['convert'], ['back'], ['move', self::A], [], ['status', self::A], ['back', self::A, self::B]] as $args) {
            [$code, $out, $err] = $this->command($args);
            $this->assertSame(2, $code, implode(' ', $args));
            $this->assertSame('', $out);
            $this->assertStringContainsString('usage: php bin/rows-db.php status|convert <search>|convert --all|back <search>|back --all [--storage=DIR]', $err);
        }
        [, , $err] = $this->command(['back', 'nosuchsearch0001']);
        $this->assertStringContainsString('No search nosuchsearch0001 in ' . $this->storage, $err);
        $this->assertSame([[self::A, 'files', 3, 3, 0, ''], [self::B, 'files', 2, 2, 0, '']], $this->stores(), 'nothing moved');
    }

    /** Queued from Task 5's review: a storage with no rows yet gets none made by the command (as the wrong user, or at all). */
    public function test_with_no_searches_nothing_is_made(): void
    {
        $empty = $this->dir . '/empty';
        mkdir($empty);
        foreach ([['status'], ['convert', '--all'], ['back', '--all']] as $args) {
            $p = proc_open([PHP_BINARY, 'bin/rows-db.php', ...$args, '--storage=' . $empty], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
                dirname(__DIR__, 2), \App\Lib\Net\NoNetwork::childEnv(['PATH' => (string) getenv('PATH'), 'HOME' => $this->dir]
                    + (getenv('PHP_INI_SCAN_DIR') !== false ? ['PHP_INI_SCAN_DIR' => (string) getenv('PHP_INI_SCAN_DIR')] : [])));
            $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $this->assertSame([0, ''], [proc_close($p), $out], implode(' ', $args));
        }
        $this->assertSame(['.', '..'], scandir($empty), 'no rows/ made');
    }

    /** Review M1 and M2: --all goes on past a search that cannot move, lists it at the end, and notes it for status. */
    public function test_a_search_that_cannot_move_is_named_and_the_others_move(): void
    {
        file_put_contents($this->storage . '/rows/' . self::A . '/broken.json', '{');
        [$code, $out, $err] = $this->command(['convert', '--all']);
        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('/^' . self::B . '  db\s+2 rows  rev 2  \d+ ms\n$/', $out, 'the search after it moved');
        $this->assertStringContainsString(self::A . ': The rows of search ' . self::A . ' were not moved into its database', $err);
        $this->assertStringEndsWith("1 search(es) could not move, left as they were: " . self::A . "\n", $err);
        $this->assertFileDoesNotExist($this->storage . '/rows/' . self::A . '/rows.db', 'left as it was');
        $this->assertFileExists($this->storage . '/rows/' . self::A . '/' . self::A . '-r1.json');
        [$a, $b] = $this->stores(false);
        $this->assertSame([self::A, 'files', 3, 3, 0], array_slice($a, 0, 5));
        $this->assertMatchesRegularExpression('/^conversion failed: \d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ .*broken\.json/', $a[5]);
        $this->assertSame([self::B, 'db', 2, 2, 0, ''], $b);
        $this->assertSame('files', (new RowStores($this->storage . '/rows', true))->storeOf(self::A));

        // Mended: convert <search> removes the note and moves it.
        unlink($this->storage . '/rows/' . self::A . '/broken.json');
        [$code, $out, $err] = $this->command(['convert', self::A]);
        $this->assertSame([0, ''], [$code, $err]);
        $this->assertSame([self::A, 'db', 3, 3, 0, ''], $this->stores()[0]);
    }

    /** Review I1: back --all goes on past a search that cannot go back (here its folder cannot be written), names it, exit 1. */
    public function test_back_all_goes_on_past_a_failure(): void
    {
        $this->assertSame(0, $this->command(['convert', '--all'])[0]);
        $a = $this->storage . '/rows/' . self::A;
        unlink($a . '/.rev.lock');
        chmod($a, 0555);
        try {
            [$code, $out, $err] = $this->command(['back', '--all']);
        } finally {
            chmod($a, 0755);
        }
        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('/' . self::B . '  files\s+2 rows  rev 2  \d+ ms\n$/', $out);
        $this->assertStringContainsString(self::A . ': Could not take the row lock of ' . $a, $err, 'any error, not only a failed move');
        $this->assertStringEndsWith("1 search(es) could not move, left as they were: " . self::A . "\n", $err);
        $this->assertSame([[self::A, 'db', 3, 3, 0, ''], [self::B, 'files', 2, 2, 0, 'pinned to files']], $this->stores());
    }

    /** Review C1: convert waits while a pass worker of another release runs over this storage; status and back do not. */
    public function test_convert_refuses_while_another_releases_worker_runs(): void
    {
        $worker = $this->oldWorker();
        try {
            $pid = proc_get_status($worker)['pid'];
            foreach ([['convert', '--all'], ['convert', self::A]] as $args) {
                [$code, $out, $err] = $this->command($args);
                $this->assertSame([1, ''], [$code, $out], implode(' ', $args));
                $this->assertStringContainsString("Not converting: these pass workers run another release's code over this storage", $err);
                $this->assertStringContainsString("process {$pid}  release {$this->dir}/releases/old  " . PHP_BINARY . " {$this->dir}/releases/old/bin/scourjet-run.php run1 {$this->storage}", $err);
            }
            $this->assertSame([[self::A, 'files', 3, 3, 0, ''], [self::B, 'files', 2, 2, 0, '']], $this->stores(), 'nothing moved');
            $this->assertSame(0, $this->command(['back', self::B])[0], 'back is not held');
        } finally {
            proc_terminate($worker, 9);
            proc_close($worker);
        }
        [$code, , $err] = $this->command(['convert', self::A]);
        $this->assertSame([0, ''], [$code, $err], 'once it has ended');
    }
}
