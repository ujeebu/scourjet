<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FilePlanVersionRepository;
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Service\{DuplicateCheck, RunExecutor, RunService, RunServiceFactory, Workbook};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The look for duplicates after each pass (DuplicateCheck): it keeps the pairs a dry run of the re-match finds, with when
 * and the row rev it read, and none on a clean search; it looks again only when a row changed, within its time; the line's
 * count follows the rows still there; a dismissed pair is never offered again nor merged by a re-match; Review's merge
 * empties the pairs. Fixtures are made up.
 */
final class DuplicateCheckTest extends TestCase
{
    private string $dir;
    private RunService $svc;
    private RowStores $repo;
    private string $ds;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_dupcheck_');
        $this->start(null);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_dupcheck_');
    }

    /** The service (with $exec as its passes, run in this process) and a search of workshops with contacts. */
    private function start(?RunExecutor $exec): void
    {
        $this->svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false);
        $this->repo = new RowStores($this->dir . '/rows');
        $this->ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Ateliers', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'email', 'type' => 'email', 'role' => 'contact'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
        ], ['mode' => 'search', 'serp_location' => 'MA'])->id;
    }

    private function row(string $id, array $fields, string $host, string $state = 'pending', ?string $ds = null): DatasetRow
    {
        $seen = ['host' => $host, 'url' => "https://$host/list/$id", 'at' => '2026-11-10T09:00:00Z'];
        $fs = [];
        foreach ($fields as $k => $v) { if ($v !== '') { $fs[$k] = [['value' => $v] + $seen]; } }
        return $this->repo->saveWithNextRev(new DatasetRow($id, $ds ?? $this->ds, 1, $fields + ['email' => '', 'website' => ''], $seen, [], 50, $state, null, 'raw:' . $id, $fs, [$seen]));
    }

    /** r1 and r2 share a phone that came to r1 after r2 was saved (never compared); r3 is apart. */
    private function pair(): void
    {
        $this->row('r1', ['name' => 'Atelier Karim Benali', 'phone' => '0522 12 34 56'], 'dir-a.example');
        $this->row('r2', ['name' => 'Karim Benali', 'phone' => '+212522123456'], 'dir-b.example');
        $this->row('r3', ['name' => 'Sara Haddad', 'phone' => '0522 99 99 99'], 'dir-b.example');
    }

    private function stored(): array
    {
        return DuplicateCheck::of($this->svc->getDataset($this->ds));
    }

    private function lineCount(): int
    {
        return DuplicateCheck::count($this->svc->getDataset($this->ds), $this->svc->rows($this->ds, ['includeCut' => true]));
    }

    public function test_the_look_after_a_pass_keeps_its_pairs_when_and_the_rev_it_read(): void
    {
        $this->pair();
        $rev = $this->svc->rowRev($this->ds);
        $this->svc->duplicateCheck()->afterPass($this->ds);

        $c = $this->stored();
        $this->assertSame([['r1', 'r2']], $c['pairs'], 'the pair a dry run finds, and nothing merged');
        $this->assertSame($rev, $c['rev']);
        $this->assertTrue($c['complete']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $c['at']);
        $this->assertCount(3, $this->svc->rows($this->ds), 'a look changes no row');
        $this->assertSame(1, $this->lineCount());
        $this->assertSame($this->svc->rematch($this->ds)['merges'][0]['merged'], $c['pairs'][0][1], 'the pair Review lists');
    }

    public function test_a_clean_search_has_no_pairs_and_no_line(): void
    {
        $this->row('c1', ['name' => 'Atelier Benali', 'phone' => '0522 11 11 11'], 'dir-a.example');
        $this->row('c2', ['name' => 'Studio Haddad', 'phone' => '0522 22 22 22'], 'dir-b.example');
        $this->svc->duplicateCheck()->afterPass($this->ds);

        $this->assertSame([], $this->stored()['pairs']);
        $this->assertTrue($this->stored()['complete']);
        $this->assertSame(0, $this->lineCount());
        $wb = (new Workbook($this->svc))->snapshot($this->ds)['state'];
        $this->assertSame(0, $wb['dupes']);
    }

    public function test_it_looks_again_only_when_a_row_changed_and_stops_at_its_time(): void
    {
        $this->pair();
        $check = $this->svc->duplicateCheck();
        $check->afterPass($this->ds);
        $at = $this->stored();
        // A look that would find something else, made up: the same rev is never looked at again.
        $this->svc->patchDataset($this->ds, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, [DuplicateCheck::KEY => ['pairs' => []] + DuplicateCheck::of($d)])]);
        $check->afterPass($this->ds);
        $this->assertSame([], $this->stored()['pairs'], 'no row changed: no look');
        $this->assertSame($at['rev'], $this->stored()['rev']);

        $this->row('r4', ['name' => 'Maison Amrani', 'phone' => '0522 44 44 44'], 'dir-c.example');
        $check->afterPass($this->ds);
        $this->assertSame([['r1', 'r2']], $this->stored()['pairs'], 'a row came: looked again');
        $this->assertSame($this->svc->rowRev($this->ds), $this->stored()['rev']);

        // No time at all: it stops before the first row, says so, and keeps what it found (nothing).
        $cut = (new \App\Lib\Harvester\Service\Rematch(...$this->rematchDeps()))->check($this->ds, 0.0);
        $this->assertSame(['pairs' => [], 'complete' => false, 'rows' => 4], $cut);
    }

    /** @return array{0: \App\Lib\Harvester\Service\Rows, 1: \App\Lib\Harvester\Service\DatasetRecords} */
    private function rematchDeps(): array
    {
        $rows = (new \ReflectionProperty(RunService::class, 'rows'))->getValue($this->svc);
        $records = (new \ReflectionProperty(RunService::class, 'records'))->getValue($this->svc);
        return [$rows, $records];
    }

    public function test_the_line_counts_the_pairs_whose_rows_are_still_shown(): void
    {
        $this->pair();
        $this->svc->duplicateCheck()->afterPass($this->ds);
        $this->assertSame(1, (new Workbook($this->svc))->snapshot($this->ds)['state']['dupes']);

        // Cut since: the person sees one of them only.
        $this->svc->markRows($this->ds, ['r2'], 'cut');
        $this->assertSame(0, $this->lineCount());
        $this->svc->markRows($this->ds, ['r2'], 'restore');
        $this->assertSame(1, $this->lineCount());

        // Merged from Review (restored, r2 is kept: it is the one that stays): the line goes, and one row with it.
        $m = $this->svc->rematch($this->ds)['merges'][0];
        $this->assertSame(['r2', 'r1'], [$m['keep'], $m['merged']]);
        $this->assertCount(1, $this->svc->mergeDuplicatePairs($this->ds, [[$m['keep'], $m['merged']]])['merges']);
        $this->svc->duplicateCheck()->merged($this->ds);
        $this->assertSame([], $this->stored()['pairs']);
        $this->assertSame(0, $this->lineCount());
        $this->assertCount(2, $this->svc->rows($this->ds));
    }

    public function test_a_dismissed_pair_is_never_offered_again_nor_merged_by_a_rematch(): void
    {
        $this->pair();
        $check = $this->svc->duplicateCheck();
        $check->afterPass($this->ds);
        $this->assertSame(1, $check->dismiss($this->ds, [['r1', 'r2']]));
        $this->assertSame(0, $this->lineCount(), 'the line goes at once');
        $this->assertSame(['r1|r2'], $this->stored()['dismissed']);
        $this->assertSame(DuplicateCheck::pairKey('r2', 'r1'), 'r1|r2', 'one key, whichever row comes first');

        // A later pass: rows changed, the look again, and the pair is not offered.
        $this->row('r4', ['name' => 'Maison Amrani', 'phone' => '0522 44 44 44'], 'dir-c.example');
        $check->afterPass($this->ds);
        $this->assertSame([], $this->stored()['pairs']);
        $this->assertSame(['r1|r2'], $this->stored()['dismissed'], 'a look keeps the dismissed pairs');
        // Review's dry run does not list it, and the re-match at a pass's start does not merge it.
        $this->assertSame([], $this->svc->rematch($this->ds)['merges']);
        $this->svc->rematch($this->ds, false);
        $this->assertCount(4, $this->svc->rows($this->ds), 'two entities, as the person said');
        $this->assertSame([], $this->svc->mergeDuplicatePairs($this->ds, [['r1', 'r2']])['merges'], 'nor a stale preview of it');

        // A third row of that name joins one of the two, never both: r5 is offered with one of them, and merged so.
        $this->row('r5', ['name' => 'Karim Benali', 'phone' => '+212 522 12 34 56'], 'dir-c.example');
        $check->afterPass($this->ds);
        $this->assertCount(1, $this->stored()['pairs']);
        $this->assertContains('r5', $this->stored()['pairs'][0]);
        $this->svc->rematch($this->ds, false);
        $ids = array_map(static fn(DatasetRow $r): string => $r->id, $this->svc->rows($this->ds));
        sort($ids);
        $this->assertSame(['r1', 'r2', 'r3', 'r4'], $ids, 'r5 went into one of them, and the two stayed apart');
        $this->assertSame([], $this->svc->rematch($this->ds)['merges'], 'settled: the row holding r5 is still not r1 and r2 together');
    }

    public function test_a_pass_that_ends_leaves_its_look_for_the_search_to_show(): void
    {
        // The pass saves two rows that turn out to be one entity, as a detail read that brings the shared phone later would.
        $exec = new class implements RunExecutor {
            public ?\Closure $write = null;
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                ($this->write)($d->id);
                return ['credits' => 0.0, 'stopReason' => 'complete'];
            }
        };
        $this->start($exec);
        $exec->write = function (string $ds): void {
            $this->row('p1', ['name' => 'Atelier Karim Benali', 'phone' => '0522 12 34 56'], 'dir-a.example', 'pending', $ds);
            $this->row('p2', ['name' => 'Karim Benali', 'phone' => '+212522123456'], 'dir-b.example', 'pending', $ds);
        };
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $this->ds, 1, 1, ['queries' => ['ateliers']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);

        $this->svc->searchLoop()->begin($this->ds);

        $this->assertNotSame('running', SearchState::fromArray($this->svc->getDataset($this->ds)->search)->status, 'the pass ran and the search moved on');
        $this->assertSame([['p1', 'p2']], $this->stored()['pairs'], 'looked at the pass end, before the search said where it stands');
        $this->assertSame($this->svc->rowRev($this->ds), $this->stored()['rev']);
        $this->assertSame(1, (new Workbook($this->svc))->snapshot($this->ds)['state']['dupes']);
    }
}
