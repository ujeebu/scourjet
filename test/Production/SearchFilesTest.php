<?php
namespace App\Test\Production;

use App\Lib\Harvester\Domain\{CostEntry, DatasetRow};
use App\Lib\Harvester\Repository\File\FileCostRepository;
use App\Lib\Harvester\Repository\{RowStoreConversion, RowStores};
use App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Harvester\Steering\SteeringProfile;
use App\Lib\Production\SearchFiles;
use App\Test\Support\{SearchStates, TestDir};
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * One search copied out of a storage as plain files (Production\SearchFiles), for the assistant's live check
 * (bin/assist-answer-check.php) to run on a copy (review fix 1): the copy reads as the search (its rows, runs and their lines,
 * notes, messages and cost lines, and nothing of another search), and the source storage is only read: every file and folder
 * of it, its contents and its times, are as they were, the live check's whole run included.
 */
final class SearchFilesTest extends TestCase
{
    private const PREFIX = 'sj_search_files_';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make(self::PREFIX);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, self::PREFIX);
    }

    /**
     * Every path under $root, folders too => [its modification time, its size, its contents' md5]. A database's -wal and -shm
     * are SQLite's own and left out: any reader of the database may make, change and remove them (the copy's VACUUM INTO
     * reads it). Without $folderTimes, folders are listed without their time, which a -wal made and removed moves.
     *
     * @return array<string, array{0: int, 1: int, 2: string}>
     */
    private static function snapshot(string $root, bool $folderTimes = true): array
    {
        clearstatcache();
        $out = [];
        $all = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($all as $f) {
            $p = $f->getPathname();
            if (preg_match('/\.db-(wal|shm)$/', $p) === 1) { continue; }
            $out[substr($p, strlen($root))] = [$f->isDir() && !$folderTimes ? 0 : (int) filemtime($p), $f->isDir() ? 0 : (int) filesize($p), $f->isDir() ? '' : (string) md5_file($p)];
        }
        ksort($out);
        return $out;
    }

    /** Every file and folder under $dir an hour old, so that a write, even within this second, would show in its time. */
    private static function age(string $dir): void
    {
        $all = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($all as $f) { touch($f->getPathname(), time() - 3600); }
    }

    /** A storage with a done search (its run, lines, rows, a note, a message and an answer's cost line) and another search: [storage, id, other id]. */
    private function source(): array
    {
        $src = $this->dir . '/src';
        mkdir($src);
        $svc = RunServiceFactory::fileBacked($src);
        $id = SearchStates::done($svc, $src, 12, 4, ['cut' => 2]);
        $other = SearchStates::paused($svc, $src);
        $svc->saveSteering($id, new SteeringProfile('Only rows with a phone'), 'Only rows with a phone');
        $svc->noteAssist($id, 'Why only 12 rows?', ['kind' => 'answer', 'text' => 'Run 1 reached its row limit.'], 0.002, 900);
        (new FileCostRepository($src . '/cost'))->record(new CostEntry('ai_answer1', $id, '', 'LLM', 'llm:assist:answer', 2.0, gmdate('Y-m-d\TH:i:s\Z')));
        self::age($src);
        return [$src, $id, $other];
    }

    public function test_a_search_is_copied_and_its_storage_is_only_read(): void
    {
        [$src, $id, $other] = $this->source();
        $before = self::snapshot($src);

        $n = (new SearchFiles($src))->copyTo($this->dir . '/copy', $id);

        $this->assertSame($before, self::snapshot($src), 'not one file or folder of the source written, made or touched');
        $this->assertSame(count(array_filter(self::snapshot($this->dir . '/copy'), static fn(array $f): bool => $f[2] !== '')), $n, 'the files it says it copied');
        $this->assertFileDoesNotExist($this->dir . '/copy/datasets/' . $other . '.json', 'nothing of another search');
        $this->assertDirectoryDoesNotExist($this->dir . '/copy/rows/' . $other);

        $svc = RunServiceFactory::fileBacked($src);
        $copy = RunServiceFactory::fileBacked($this->dir . '/copy');
        $this->assertSame($svc->getDataset($id)->toArray(), $copy->getDataset($id)->toArray());
        $this->assertCount(14, $copy->rows($id, ['includeCut' => true]), 'its 12 rows and the 2 cut');
        $this->assertSame(array_map(static fn($r) => $r->id, $svc->runs($id)), array_map(static fn($r) => $r->id, $copy->runs($id)));
        $run = $copy->runs($id)[0]->id;
        $this->assertSame(count($svc->runEvents($run, 0)), count($copy->runEvents($run, 0)), 'its run\'s lines');
        $this->assertSame(['Only rows with a phone'], array_column($copy->steeringNotes($id), 'text'));
        $this->assertSame(['Why only 12 rows?'], array_map(static fn(array $e): string => (string) $e['metrics']['words'], $copy->assistEvents($id)));
        $ids = static fn($s): array => array_map(static fn($e) => $e->id, $s->cost('dataset', $id)->entries);
        $this->assertSame($ids($svc), $ids($copy), 'its cost lines, the answer\'s among them');
        $this->assertContains('ai_answer1', $ids($copy));
    }

    /**
     * A search whose rows moved into its database: the copy holds the database as SQLite reads it (VACUUM INTO, never the
     * file), so a row still only in its -wal is in it, without the files the move kept (.files/); the source's files are as
     * they were, SQLite's own -wal and -shm aside, whether a writer has the database open or not.
     */
    #[RequiresPhpExtension('pdo_sqlite')]
    public function test_a_search_whose_rows_are_in_its_database_is_copied_through_sqlite(): void
    {
        [$src, $id, $other] = $this->source();
        (new RowStoreConversion($src . '/rows'))->toDb($id);
        // This process keeps the database open: the newest row is in its -wal until a checkpoint.
        (new RowStores($src . '/rows'))->saveWithNextRev(new DatasetRow('newest1', $id, 2, ['name' => 'Newest clinic'], [], [], 80, 'pending', null, 'newest1'));
        $this->assertGreaterThan(0, filesize($src . '/rows/' . $id . '/rows.db-wal'), 'the newest row is in the -wal only');
        $this->assertDirectoryExists($src . '/rows/' . $id . '/.files');
        self::age($src);
        $before = self::snapshot($src);

        $n = (new SearchFiles($src))->copyTo($this->dir . '/copy', $id);

        $this->assertSame($before, self::snapshot($src), 'not one file or folder of the source written, made or touched, while a writer has it open');
        $rows = $this->dir . '/copy/rows/' . $id;
        $this->assertFileExists($rows . '/rows.db');
        $this->assertFileDoesNotExist($rows . '/rows.db-wal');
        $this->assertDirectoryDoesNotExist($rows . '/.files', 'the files the move kept stay behind');
        $this->assertSame(count(array_filter(self::snapshot($this->dir . '/copy'), static fn(array $f): bool => $f[2] !== '')), $n, 'the files it says it copied');
        $copied = RunServiceFactory::fileBacked($this->dir . '/copy')->rows($id, ['includeCut' => true]);
        $this->assertCount(15, $copied, 'its 12 rows, the 2 cut and the newest');
        $this->assertContains('Newest clinic', array_map(static fn(DatasetRow $r): string => (string) $r->fields['name'], $copied));
        $this->assertDirectoryDoesNotExist($this->dir . '/copy/rows/' . $other);

        // No connection open: the copy's own makes the -wal and -shm and removes them again.
        (new SqliteRowRepository($src . '/rows'))->forget($id);
        $this->assertFileDoesNotExist($src . '/rows/' . $id . '/rows.db-wal', 'the last connection closed');
        $before = self::snapshot($src, false);
        (new SearchFiles($src))->copyTo($this->dir . '/copy2', $id);
        $this->assertSame($before, self::snapshot($src, false), 'the source\'s files as they were');
        $this->assertFileDoesNotExist($src . '/rows/' . $id . '/rows.db-wal');
        $this->assertCount(15, RunServiceFactory::fileBacked($this->dir . '/copy2')->rows($id, ['includeCut' => true]));
    }

    public function test_an_unknown_search_is_refused_and_nothing_is_copied(): void
    {
        [$src] = $this->source();
        try {
            (new SearchFiles($src))->copyTo($this->dir . '/copy', 'nope');
            $this->fail('refused');
        } catch (\InvalidArgumentException) {
        }
        $this->assertDirectoryDoesNotExist($this->dir . '/copy');
    }

    /**
     * The search is live while Start over copies it: a temp file a repository is writing (a dot name ending in .tmp, AtomicFile)
     * is passed over. But what can't be read stops the copy: an unreadable folder is not an empty one, nor an unreadable file
     * a missing one.
     */
    public function test_temp_files_are_passed_over_and_what_cannot_be_read_stops_the_copy(): void
    {
        [$src, $id] = $this->source();
        file_put_contents($src . '/rows/' . $id . '/.count.json.0a1b2c3d.tmp', '{');
        $n = (new SearchFiles($src))->copyTo($this->dir . '/copy', $id);
        $this->assertGreaterThan(0, $n);
        $this->assertFileDoesNotExist($this->dir . '/copy/rows/' . $id . '/.count.json.0a1b2c3d.tmp');

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) { $this->markTestSkipped('root reads every folder'); }
        $row = (glob($src . '/rows/' . $id . '/*.json') ?: [])[0];
        foreach ([$src . '/rows/' . $id => 'rows/' . $id, $src . '/runs' => 'runs', $row => 'rows/' . $id . '/' . basename($row)] as $path => $said) {
            chmod($path, 0);
            try {
                (new SearchFiles($src))->copyTo($this->dir . '/copy-' . md5($path), $id);
                $this->fail($said . ' unreadable: refused');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($said, $e->getMessage());
            } finally {
                chmod($path, is_dir($path) ? 0777 : 0666);
            }
        }
    }

    /** The live check's whole run, stopped by its cap before any call: the source storage is as it was, and its scratch copy gone. */
    public function test_the_live_check_leaves_the_source_storage_as_it_was(): void
    {
        \App\Test\Support\PrivateData::need('bin/assist-answer-check.php');
        [$src, $id] = $this->source();
        $before = self::snapshot($src);
        $tmp = $this->dir . '/tmp';
        mkdir($tmp);
        $p = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/assist-answer-check.php', '--storage=' . $src, '--search=' . $id, '--max-usd=0.000001', 'Why only 12 rows?'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            \App\Lib\Net\NoNetwork::childEnv(['PATH' => (string) getenv('PATH'), 'TMPDIR' => $tmp, 'HOME' => $this->dir, 'ANTHROPIC_API_KEY' => 'test-key-never-sent']));
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($p);

        $this->assertSame(1, $code, $out . $err);
        $this->assertStringContainsString('Stopped before question 1', $out, 'its cap stops it before any call');
        $this->assertSame($before, self::snapshot($src), 'not one file or folder of the source written, made or touched');
        $this->assertSame([], glob($tmp . '/sj_assist_check_*') ?: [], 'its copy removed');
    }
}
