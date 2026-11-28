<?php
namespace App\Test\Repository;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\CostEntry;
use App\Lib\Harvester\Repository\File\{AtomicFile, FileCostIndex, FileCostRepository};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * A dataset's ledger reads that dataset's lines only, never the whole install's (every search of every account hosted):
 * record lists each line under its dataset, and the lines already in the folder, or put there by a writer that does not
 * list them (a pass worker of the release before, a release rolled back), are listed by a reconcile: once at the first
 * read, then at most once a FileCostIndex::RECONCILE seconds. The write mark moves for each line written, and can leave
 * one run's lines out (the live pass's, which its own events already count).
 */
final class FileCostRepositoryTest extends TestCase
{
    private string $dir;
    /** @var list<string> the entry files read, in order */
    private array $reads = [];

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_cost_repo_');
    }

    protected function tearDown(): void
    {
        Clock::runFrom(null);
        TestDir::remove($this->dir, 'sj_cost_repo_');
    }

    private function repo(): FileCostRepository
    {
        return new FileCostRepository($this->dir, function (string $path): array {
            $this->reads[] = basename($path, '.json');
            return AtomicFile::readJson($path);
        });
    }

    private static function line(string $id, string $ds, string $run = 'r1', float $credits = 1.0): CostEntry
    {
        return new CostEntry($id, $ds, $run, 'ujeebu', 'discover:page', $credits, '2026-11-21T10:01:00Z');
    }

    /** A line put in the folder as a writer that lists nothing would (a release before this one). */
    private function oldWriter(CostEntry $e): void
    {
        if (!is_dir($this->dir . '/entries')) { mkdir($this->dir . '/entries', 0777, true); }
        AtomicFile::writeJson($this->dir . '/entries/' . $e->id . '.json', $e->toArray());
    }

    /** @return list<string> */
    private static function ids(FileCostRepository $r, string $ds): array
    {
        return array_map(static fn(CostEntry $e): string => $e->id, $r->ledger('dataset', $ds)->entries);
    }

    public function test_a_datasets_read_touches_its_own_lines_only(): void
    {
        $r = $this->repo();
        foreach (range(1, 30) as $i) { $r->record(self::line('b' . sprintf('%02d', $i), 'ds-b', 'rb')); }
        $r->record(self::line('a1', 'ds-a', 'r1', 5.0));
        $r->record(self::line('a2', 'ds-a', '', 2.0));
        $r->record(self::line('a1', 'ds-a', 'r1', 5.0));   // the same line written again is one line

        $this->assertSame(['a1', 'a2'], self::ids($r, 'ds-a'));
        $this->reads = [];
        $led = $r->ledger('dataset', 'ds-a');
        $this->assertSame(['a1', 'a2'], $this->reads, 'two files read, not the 32 in the folder');
        $this->assertSame(7.0, $led->used);
        $this->assertSame(['ujeebu' => 7.0], $led->byProvider);
        $this->assertCount(30, $r->ledger('dataset', 'ds-b')->entries);
        $this->assertSame([], $r->ledger('dataset', 'nobody')->entries);
        $this->assertSame(['a1'], array_map(static fn(CostEntry $e): string => $e->id, $r->ledger('run', 'r1')->entries), 'a run\'s ledger as before');
    }

    public function test_lines_written_before_the_lists_existed_are_found(): void
    {
        $this->oldWriter(self::line('old1', 'ds-a', 'r0', 40.0));
        $this->oldWriter(self::line('old2', 'ds-b', 'r0', 3.0));
        $r = $this->repo();
        $r->record(self::line('new1', 'ds-a'));
        $this->assertSame(['new1', 'old1'], self::ids($r, 'ds-a'), 'listed by the first read');
        $this->assertSame(['old2'], self::ids($r, 'ds-b'));

        $this->reads = [];
        self::ids($r, 'ds-a');
        $this->assertSame(['new1', 'old1'], $this->reads, 'listed once: the next read reads its own lines only');
    }

    public function test_a_line_no_list_holds_is_found_at_the_next_reconcile(): void
    {
        $r = $this->repo();
        $r->record(self::line('a1', 'ds-a'));
        $this->assertSame(['a1'], self::ids($r, 'ds-a'));
        $this->oldWriter(self::line('a2', 'ds-a'));   // a pass worker still on the release before
        $this->assertSame(['a1'], self::ids($r, 'ds-a'), 'within the reconcile\'s minute: the lists as they are');

        Clock::runFrom(Clock::now() + FileCostIndex::RECONCILE + 1);
        try {
            $this->assertSame(['a1', 'a2'], self::ids($r, 'ds-a'));
            $this->assertSame(['a1', 'a2'], self::ids($this->repo(), 'ds-a'), 'listed for good, for every reader');
        } finally {
            Clock::runFrom(null);
        }
    }

    public function test_a_line_whose_file_is_gone_is_left_out(): void
    {
        $r = $this->repo();
        $r->record(self::line('a1', 'ds-a'));
        $r->record(self::line('a2', 'ds-a'));
        unlink($this->dir . '/entries/a1.json');
        $this->assertSame(['a2'], self::ids($r, 'ds-a'));
    }

    public function test_the_write_mark_moves_with_each_line_and_can_leave_one_run_out(): void
    {
        $r = $this->repo();
        $this->assertSame('', $r->writeMark('ds-a'), 'no line yet');
        $r->record(self::line('a1', 'ds-a', 'live'));
        $all = $r->writeMark('ds-a');
        $but = $r->writeMark('ds-a', 'live');
        $this->assertNotSame('', $all);

        $r->record(self::line('a2', 'ds-a', 'live'));   // the live pass's own line
        $this->assertNotSame($all, $r->writeMark('ds-a'));
        $this->assertSame($but, $r->writeMark('ds-a', 'live'), 'the live pass\'s lines leave it as it was');

        $r->record(self::line('a3', 'ds-a', ''));       // a message's AI, outside any run
        $this->assertNotSame($but, $r->writeMark('ds-a', 'live'));
        $before = $r->writeMark('ds-b');
        $r->record(self::line('b1', 'ds-b'));
        $this->assertNotSame($before, $r->writeMark('ds-b'));
        $this->assertSame($r->writeMark('ds-a'), $r->writeMark('ds-a'), 'another dataset\'s line leaves it as it was');
    }
}
