<?php
namespace App\Test\Repository;

use App\Lib\Harvester\Domain\{Run, RunStatus};
use App\Lib\Harvester\Repository\File\{AtomicFile, FileRunRepository};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * Every search's runs in one read of the runs folder (byDataset): a list of searches (Home, Searches) reads each run file
 * once, not once or twice per search it lists (Simo, 2026-12-10: Home slow signed in). Each search's runs come in the
 * order forDataset gives them: newest first.
 */
final class FileRunRepositoryTest extends TestCase
{
    private string $dir;
    /** @var list<string> the run files read, in order */
    private array $reads = [];

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_run_repo_');
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_run_repo_');
    }

    private function repo(): FileRunRepository
    {
        return new FileRunRepository($this->dir, function (string $path): array {
            $this->reads[] = basename($path, '.json');
            return AtomicFile::readJson($path);
        });
    }

    private static function aRun(string $id, string $ds, int $cycle, string $at): Run
    {
        return new Run($id, $ds, 'p1', $cycle, RunStatus::Complete, $at, $at, [], null);
    }

    public function test_every_searchs_runs_come_from_one_read_newest_first(): void
    {
        $repo = $this->repo();
        $repo->save(self::aRun('a1', 'dsA', 1, '2026-12-01T10:00:00Z'));
        $repo->save(self::aRun('a3', 'dsA', 3, '2026-12-03T10:00:00Z'));
        $repo->save(self::aRun('a2', 'dsA', 2, '2026-12-02T10:00:00Z'));
        $repo->save(self::aRun('b1', 'dsB', 1, '2026-12-01T09:00:00Z'));

        $this->reads = [];
        $all = $repo->byDataset();
        $this->assertCount(4, $this->reads, 'each run file read once');
        $this->assertSame(['a3', 'a2', 'a1'], array_map(static fn(Run $r): string => $r->id, $all['dsA']));
        $this->assertSame(['b1'], array_map(static fn(Run $r): string => $r->id, $all['dsB']));
        $this->assertArrayNotHasKey('dsC', $all, 'a search with no run has no list');
        $this->assertEquals($repo->forDataset('dsA'), $all['dsA'], 'the order forDataset gives');
    }
}
