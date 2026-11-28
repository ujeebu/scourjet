<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{WorkspaceContext, Dataset, PlanVersion, PlanStatus, RunStatus, RunStage, SearchState};
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{PassSlots, RunService, RunServiceFactory, RunExecutor, RunDispatcher, SearchCopy, SearchLoop};
use App\Test\Production\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The limits on passes running at once (Service\PassSlots): per server and per account, off by
 * default; a search over a limit is queued ("Queued: both search slots are busy") and starts
 * when a pass ends or at the scheduler's tick, oldest first. outlook() says what a new search
 * would get, reserving nothing.
 */
final class PassSlotsTest extends TestCase
{
    private string $dir;
    private int $now;

    protected function setUp(): void
    {
        $this->dir = TempDir::make('sj_slots_');
        mkdir($this->dir . '/runs', 0700, true);
        mkdir($this->dir . '/events', 0700, true);
        $this->now = time();
    }

    protected function tearDown(): void
    {
        putenv(PassSlots::SERVER_ENV);
        putenv(PassSlots::ACCOUNT_ENV);
        TempDir::remove($this->dir, 'sj_slots_');
    }

    // ─── PassSlots itself ────────────────────────────────────────────────────

    /** @param array<string,string> $workspaces dataset => workspace */
    private function slots(int $server, int $account, array $workspaces = []): PassSlots
    {
        return new PassSlots($server, $account, $this->dir, static fn(string $id): ?string => $workspaces[$id] ?? 'w1', fn(): int => $this->now);
    }

    private function seedRun(string $id, string $dataset, string $status, int $startedAgo, ?int $lastEventAgo = null): void
    {
        file_put_contents($this->dir . "/runs/{$id}.json", json_encode(['id' => $id, 'datasetId' => $dataset, 'planVersionId' => 'pv',
            'cycle' => 1, 'status' => $status, 'startedAt' => gmdate('c', $this->now - $startedAgo), 'finishedAt' => null, 'summary' => [], 'haltReason' => null]));
        if ($lastEventAgo !== null) {
            file_put_contents($this->dir . "/events/{$id}.events.jsonl", json_encode(['id' => 'e', 'runId' => $id, 'seq' => 0,
                'ts' => gmdate('c', $this->now - $lastEventAgo), 'stage' => 'search', 'type' => 'progress', 'message' => 'm']) . "\n");
        }
    }

    public function test_the_server_limit_counts_live_passes_only(): void
    {
        $this->seedRun('r1', 'a', 'running', 900, 30);      // live: an event 30 s ago
        $this->seedRun('r2', 'b', 'queued', 20);            // just queued, no event yet
        $this->seedRun('r3', 'c', 'running', 5000, 3000);   // silent for 50 minutes: a dead worker
        $this->seedRun('r4', 'd', 'complete', 600, 500);
        $slots = $this->slots(2, 0);
        $this->assertSame('server', $slots->reserve('x'));
        $this->assertNull($this->slots(3, 0)->reserve('x'), 'the dead worker holds no slot');
        $slots->release('x');
        $this->assertNull($slots->reserve('a'), 'a search is never blocked by its own pass');
    }

    public function test_a_reservation_holds_a_slot_until_the_run_exists_or_it_expires(): void
    {
        $slots = $this->slots(1, 0);
        $this->assertNull($slots->reserve('a'));
        $this->assertSame('server', $slots->reserve('b'), 'two starts at once cannot both take the last slot');
        $slots->release('a');
        $this->assertNull($slots->reserve('b'));
        $this->now += PassSlots::RESERVATION_SECONDS + 1;
        $this->assertNull($slots->reserve('c'), 'a reservation never released expires');
    }

    public function test_the_account_limit_counts_that_account_only(): void
    {
        $this->seedRun('r1', 'a', 'running', 60, 10);
        $ws = ['a' => 'w1', 'b' => 'w1', 'c' => 'w2'];
        $slots = $this->slots(0, 1, $ws);
        $this->assertSame('account', $slots->reserve('b'));
        $this->assertNull($slots->reserve('c'));
    }

    public function test_waiting_searches_go_first_in_their_order_and_one_blocked_by_its_account_takes_no_server_slot(): void
    {
        $ws = ['a' => 'w1', 'q1' => 'w1', 'q2' => 'w2', 'new' => 'w3'];
        $this->seedRun('r1', 'a', 'running', 60, 10);
        $slots = $this->slots(3, 1, $ws);
        $slots->enqueue('q1', 'account');    // w1 is full: it cannot start, so it takes no server slot
        $this->now += 1;
        $slots->enqueue('q2', 'server');
        $this->now += 1;
        $this->assertSame(['q1', 'q2'], $slots->queued());
        $this->assertNull($slots->reserve('new'), 'a, then q2 (q1 cannot start): one server slot is left for it');
        $slots->release('new');
        $this->seedRun('r2', 'new', 'running', 1, 1);
        $this->assertSame('server', $slots->reserve('other'), 'a, new, and q2 ahead of it: full');
        $this->assertNull($slots->reserve('q2'), 'q2 itself starts');
        $this->assertSame(['q1'], $slots->queued(), 'reserving takes it out of the list');
    }

    public function test_the_limits_come_from_harvester_yml_or_the_environment_and_none_means_no_slots(): void
    {
        $cfg = HarvesterConfig::fromFile(dirname(__DIR__, 2) . '/app/Config/harvester.yml');
        $ws = static fn(string $id): ?string => null;
        $this->assertSame(0, $cfg->maxPassesPerServer(), 'the shipped default: no limit');
        $this->assertSame(0, $cfg->maxPassesPerAccount());
        $this->assertNull(PassSlots::fromConfig($cfg, $this->dir, $ws), 'no limit set: no slots at all (self-hosted unchanged)');
        putenv(PassSlots::SERVER_ENV . '=3');
        putenv(PassSlots::ACCOUNT_ENV . '=1');
        $slots = PassSlots::fromConfig($cfg, $this->dir, $ws);
        $this->assertSame([3, 1], [$slots?->perServer, $slots?->perAccount]);
        putenv(PassSlots::SERVER_ENV . '=lots');
        putenv(PassSlots::ACCOUNT_ENV . '=-2');
        $this->assertSame([0, 0], [$cfg->maxPassesPerServer(), $cfg->maxPassesPerAccount()], 'anything but a whole number is no limit');
    }

    public function test_the_outlook_reserves_nothing_and_judges_as_reserve_does(): void
    {
        $ws = ['a' => 'w1', 'b' => 'w1', 'c' => 'w2', 'q' => 'w1'];
        $slots = $this->slots(0, 2, $ws);
        $this->assertSame(['perServer' => 0, 'perAccount' => 2, 'server' => 0, 'account' => 0, 'waiting' => 0, 'full' => null], $slots->outlook('w1'));
        $this->seedRun('r1', 'a', 'running', 60, 10);
        $this->seedRun('r2', 'c', 'running', 60, 10);   // another account's pass: not w1's
        $this->assertSame(['perServer' => 0, 'perAccount' => 2, 'server' => 2, 'account' => 1, 'waiting' => 0, 'full' => null], $slots->outlook('w1'));
        $this->assertSame($slots->outlook('w1'), $slots->outlook('w1'), 'nothing reserved: the same answer twice');
        $this->assertNull($slots->reserve('b'), 'reserve agrees: one slot of w1 is free');
        $slots->release('b');
        $this->seedRun('r3', 'b', 'running', 60, 10);
        $this->assertSame('account', $slots->outlook('w1')['full'], 'both of w1\'s slots busy');
        $this->assertSame(2, $slots->outlook('w1')['account']);
        $this->assertNull($slots->outlook('w2')['full'], 'w2 has room');
        $slots->enqueue('q', 'account');
        $this->assertSame(1, $slots->outlook('w1')['waiting'], "w1's search waiting for a slot");
        $this->assertSame(0, $slots->outlook('w2')['waiting']);
        $this->assertSame('server', $this->slots(2, 0, $ws)->outlook('w2')['full'], "the server's limit full");
    }

    public function test_the_queued_words(): void
    {
        $this->assertSame("Queued: all of ScourJet's search slots are busy right now. It starts when one is free.", SearchCopy::queued('server'));
        $this->assertSame('Queued: both search slots are busy. It starts when one is free.', SearchCopy::queued('account', 2));
        $this->assertSame('Queued: both search slots are busy. Its next run starts when one is free.', SearchCopy::queued('account', 2, true));
        $this->assertSame('Queued: your search slot is busy. It starts when it is free.', SearchCopy::queued('account', 1));
        $this->assertSame('Queued: all 3 search slots are busy. It starts when one is free.', SearchCopy::queued('account', 3));
        $this->assertStringContainsString('another of your searches is running', SearchCopy::queued('account'));
        $s = SearchState::fresh([])->with(['status' => 'running', 'queued' => ['by' => 'server', 'since' => 5]]);
        $this->assertSame(['by' => 'server', 'since' => 5], SearchState::fromArray($s->toArray())->queued);
        $this->assertArrayNotHasKey('queued', SearchState::fresh([])->toArray(), 'nothing stored when not queued');
    }

    // ─── Through the search loop ─────────────────────────────────────────────

    private function executor(): RunExecutor
    {
        return new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $onEvent(RunStage::Search, 'progress', 'searching', 1.0, []);
                $onRow(['name' => 'R-' . bin2hex(random_bytes(3))], ['url' => 'https://h.example/' . bin2hex(random_bytes(3))]);
                return ['credits' => 0.0, 'stopReason' => 'complete'];
            }
        };
    }

    /** @return array{0: RunService, 1: object} */
    private function service(): array
    {
        $dispatcher = new class implements RunDispatcher {
            public array $dispatched = [];
            public function dispatch(string $runId): void { $this->dispatched[] = $runId; }
        };
        $store = $this->dir . '/store';
        return [RunServiceFactory::fileBacked($store, null, $this->executor(), $dispatcher, new FileCancellationStore($store . '/cancel')), $dispatcher];
    }

    private function search(RunService $svc, string $workspace = 'default'): string
    {
        $ds = $svc->createCustomDataset(new WorkspaceContext($workspace), 'find things', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $plans = new FilePlanVersionRepository($this->dir . '/store/plans');
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        $plans->save($pv);
        $svc->approvePlan($pv->id);
        return $ds->id;
    }

    private function state(RunService $svc, string $id): SearchState
    {
        return SearchState::fromArray($svc->getDataset($id)->search);
    }

    public function test_without_a_limit_every_search_starts_at_once(): void
    {
        [$svc, $d] = $this->service();
        $a = $this->search($svc);
        $b = $this->search($svc);
        $svc->searchLoop()->begin($a);
        $svc->searchLoop()->begin($b);
        $this->assertCount(2, $d->dispatched);
        $this->assertNull($this->state($svc, $b)->queued);
    }

    public function test_over_the_server_limit_a_search_is_queued_and_starts_when_the_running_pass_ends(): void
    {
        putenv(PassSlots::SERVER_ENV . '=1');
        [$svc, $d] = $this->service();
        $a = $this->search($svc);
        $b = $this->search($svc);
        $loop = $svc->searchLoop();
        $this->assertInstanceOf(SearchLoop::class, $loop);

        $loop->begin($a, ['max_passes' => 2]);
        $sb = $loop->begin($b, ['max_passes' => 2]);
        $this->assertCount(1, $d->dispatched, 'only one pass process');
        $this->assertSame('running', $sb->status);
        $this->assertSame('server', $sb->queued['by'] ?? null);
        $this->assertSame([], $svc->runs($b), 'no run was made for it');
        $this->assertSame($sb->id, $loop->begin($b)->id, 'starting it again keeps it waiting, as it was');

        // A's pass ends (its worker): B was waiting longer than A's next pass, so B takes the slot.
        $svc->executeRun($svc->runs($a)[0]->id);
        $this->assertCount(2, $d->dispatched);
        $this->assertNull($this->state($svc, $b)->queued);
        $this->assertSame(RunStatus::Queued, $svc->runs($b)[0]->status);
        $this->assertSame('server', $this->state($svc, $a)->queued['by'] ?? null, "A's next pass waits behind B");

        // B's pass ends: A's next pass starts.
        $svc->executeRun($svc->runs($b)[0]->id);
        $this->assertCount(3, $d->dispatched);
        $this->assertNull($this->state($svc, $a)->queued);
    }

    public function test_the_account_limit_queues_a_second_search_of_one_account_only(): void
    {
        putenv(PassSlots::ACCOUNT_ENV . '=1');
        [$svc, $d] = $this->service();
        $a1 = $this->search($svc, 'acct1');
        $a2 = $this->search($svc, 'acct1');
        $b1 = $this->search($svc, 'acct2');
        $svc->searchLoop()->begin($a1);
        $svc->searchLoop()->begin($a2);
        $svc->searchLoop()->begin($b1);
        $this->assertCount(2, $d->dispatched);
        $this->assertSame('account', $this->state($svc, $a2)->queued['by'] ?? null);
        $this->assertNull($this->state($svc, $b1)->queued);
    }

    public function test_pausing_a_queued_search_takes_it_off_the_list_and_the_scheduler_tick_starts_what_waits(): void
    {
        putenv(PassSlots::SERVER_ENV . '=1');
        [$svc, $d] = $this->service();
        $a = $this->search($svc);
        $b = $this->search($svc);
        $c = $this->search($svc);
        $loop = $svc->searchLoop();
        $loop->begin($a);
        $loop->begin($b);
        $loop->begin($c);
        $this->assertCount(1, $d->dispatched);

        $paused = $loop->pause($b);
        $this->assertSame('paused', $paused->status);
        $this->assertNull($paused->queued);

        // A's worker died without a word: once it is stale it holds no slot, and the tick starts C.
        $this->assertSame(0, $loop->startQueuedSearches(), 'A still holds the slot');
        $run = $this->dir . '/store/runs/' . $svc->runs($a)[0]->id . '.json';
        $r = json_decode((string) file_get_contents($run), true);
        $r['startedAt'] = gmdate('c', time() - PassSlots::STALE_SECONDS - 60);
        file_put_contents($run, json_encode($r));
        $this->assertSame(1, $loop->startQueuedSearches());
        $this->assertCount(2, $d->dispatched);
        $this->assertSame(RunStatus::Queued, $svc->runs($c)[0]->status);
        $this->assertSame([], $svc->runs($b), 'the paused one did not start');
    }
}
