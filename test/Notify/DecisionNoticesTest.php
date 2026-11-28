<?php
namespace Test\Notify;

use App\Lib\Notify\{DecisionNotices as D, NotificationService, NotificationStore};
use PHPUnit\Framework\TestCase;

/**
 * Which decision a notification asks for, when a search waits on one, and how it ended: read
 * exactly from the state the search moved to (transition), or from where it is now (settled).
 */
final class DecisionNoticesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \App\Test\Support\TestDir::make('sj_decisions_');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/notifications/*') ?: [] as $f) { @unlink($f); }
        @rmdir($this->dir . '/notifications');
        @rmdir($this->dir);
    }

    private static function s(string $status, array $more = []): array
    {
        return $more + ['id' => 'S1', 'status' => $status, 'stopReason' => null, 'passes' => 0, 'pending' => null];
    }

    private const PLAN_WAIT = ['pending' => ['step' => 'Pass 1', 'review' => true]];
    private const OK_WAIT = ['pending' => ['step' => 'Pass 2', 'crosses' => 'credits']];

    public function test_the_decision_an_event_and_a_record_ask_for(): void
    {
        $this->assertSame([D::PLAN, D::GO_AHEAD, D::TOP_UP, null, null, null], [
            D::ofEvent('plan_ready'), D::ofEvent('needs_decision'), D::ofEvent('cap_halt', ['stopReason' => 'out_of_credits']),
            D::ofEvent('cap_halt', ['stopReason' => 'monthly_cap']), D::ofEvent('run_complete'), D::ofEvent('run_failed')]);
        $this->assertSame(D::TOP_UP, D::ofRecord(['kind' => 'decision', 'decision' => 'top_up']));
        $this->assertSame(D::PLAN, D::ofRecord(['kind' => 'decision', 'event' => 'plan_ready']), 'a record from before');
        $this->assertSame(D::GO_AHEAD, D::ofRecord(['event' => 'needs_decision']), 'from before kind existed');
        $this->assertNull(D::ofRecord(['kind' => 'stopped', 'event' => 'cap_halt']));
        $this->assertNull(D::ofRecord(['kind' => 'finished', 'event' => 'run_complete']));
    }

    public function test_what_a_search_waits_on(): void
    {
        $this->assertSame(['S1', D::PLAN], D::open(self::s('waiting', self::PLAN_WAIT)));
        $this->assertSame(['S1', D::GO_AHEAD], D::open(self::s('waiting', self::OK_WAIT)));
        $this->assertSame(['S1', D::TOP_UP], D::open(self::s('stopped', ['stopReason' => 'out_of_credits'])));
        foreach ([self::s('running'), self::s('stopped', ['stopReason' => 'worker_died']), self::s('done'), self::s('waiting'), []] as $s) {
            $this->assertNull(D::open($s));
        }
    }

    public function test_transition_says_exactly_how_it_ended(): void
    {
        $t = static fn(string $d, ?array $next) => D::transition($d, 'S1', $next);
        $this->assertNull($t(D::PLAN, self::s('waiting', self::PLAN_WAIT)), 'still waiting');
        $this->assertSame('approved', $t(D::PLAN, self::s('running')));
        $this->assertSame('cancelled', $t(D::PLAN, self::s('done', ['stopReason' => 'stopped_by_user'])));
        $this->assertSame('approved', $t(D::GO_AHEAD, self::s('running')));
        $this->assertSame('stopped', $t(D::GO_AHEAD, self::s('done', ['stopReason' => 'stopped_by_user'])));
        $this->assertSame('finished', $t(D::GO_AHEAD, self::s('done', ['stopReason' => 'finished_by_user'])));
        $this->assertSame('finished', $t(D::GO_AHEAD, self::s('done', ['stopReason' => 'max_rows'])), 'a declined fill keeps its reason');
        $this->assertSame('retried', $t(D::TOP_UP, self::s('waiting', self::PLAN_WAIT)));
        $this->assertSame('retried', $t(D::TOP_UP, self::s('running')));
        $this->assertNull($t(D::TOP_UP, self::s('stopped', ['stopReason' => 'out_of_credits'])));
        $this->assertSame('started_over', $t(D::PLAN, []));
        $this->assertSame('restarted', $t(D::TOP_UP, ['id' => 'S2', 'status' => 'running']));
        $this->assertSame('deleted', $t(D::GO_AHEAD, null));
    }

    public function test_settled_reads_only_what_the_state_proves(): void
    {
        $s = static fn(string $d, ?array $now, string $sid = 'S1') => D::settled($d, $sid, $now);
        $this->assertSame('approved', $s(D::PLAN, self::s('done', ['stopReason' => 'max_rows', 'passes' => 3])), 'it ran: the plan was approved');
        $this->assertSame('approved', $s(D::PLAN, self::s('waiting', self::OK_WAIT)));
        $this->assertSame('cancelled', $s(D::PLAN, self::s('done', ['stopReason' => 'stopped_by_user'])));
        $this->assertSame('handled', $s(D::PLAN, self::s('done', ['stopReason' => 'stopped_by_user', 'passes' => 2])), 'approved then stopped, or cancelled: not said');
        $this->assertSame('handled', $s(D::GO_AHEAD, self::s('done', ['stopReason' => 'max_rows'])));
        $this->assertSame('approved', $s(D::PLAN, self::s('running'), ''), 'a record from before reads the search now');
        $this->assertNull($s(D::PLAN, self::s('waiting', self::PLAN_WAIT), ''));
    }

    public function test_the_record_keeps_the_search_and_decision_and_out_of_credits_asks_for_a_top_up(): void
    {
        $ds = ['id' => 'd1', 'name' => 'Dentists in Rabat', 'search' => ['id' => 'S1']];
        $plan = NotificationService::inappRecord('plan_ready', $ds, ['id' => '', 'summary' => ['newRows' => 0]]);
        $this->assertSame(['S1', D::PLAN, 'Dentists in Rabat'], [$plan['searchId'], $plan['decision'], $plan['name']]);
        $out = NotificationService::inappRecord('cap_halt', $ds, ['summary' => ['search_id' => 'S1', 'newRows' => 4, 'stopReason' => 'out_of_credits']]);
        $this->assertSame(['decision', "You're out of credits", 'Dentists in Rabat: Stopped at 4 rows. Top up, then Retry to carry on.', D::TOP_UP],
            [$out['kind'], $out['title'], $out['body'], $out['decision']]);
        $legacy = NotificationService::inappRecord('cap_halt', $ds, ['summary' => ['newRows' => 4, 'stopReason' => 'out_of_credits']]);
        $this->assertSame(['stopped', 'Your search stopped'], [$legacy['kind'], $legacy['title']], 'a run outside a search only informs');
        $this->assertArrayNotHasKey('decision', $legacy);
    }

    public function test_the_store_resolves_by_search_and_decision_and_only_once(): void
    {
        $store = new NotificationStore($this->dir);
        $store->add('w', ['kind' => 'decision', 'event' => 'plan_ready', 'title' => 'Your plan is ready', 'body' => 'X: b', 'name' => 'X', 'datasetId' => 'd1', 'searchId' => 'S1', 'decision' => D::PLAN]);
        $store->add('w', ['kind' => 'decision', 'event' => 'plan_ready', 'title' => 'Your plan is ready', 'body' => 'Y: b', 'name' => 'Y', 'datasetId' => 'd2', 'searchId' => 'S9', 'decision' => D::PLAN]);
        $this->assertSame(0, $store->resolve('w', 'd1', 'S2', D::PLAN, 'approved'), 'another search of the dataset');
        $this->assertSame(0, $store->resolve('w', 'd1', 'S1', D::GO_AHEAD, 'approved'), 'another decision');
        $this->assertSame(1, $store->resolve('w', 'd1', 'S1', D::PLAN, 'approved'));
        $this->assertSame(0, $store->resolve('w', 'd1', 'S1', D::PLAN, 'cancelled'), 'it keeps how it ended');
        $feed = $store->feed('w');
        $this->assertSame(1, $feed['unread']);
        $this->assertSame([['Needs you', false], ['Plan approved', true]], array_map(static fn(array $n): array => [$n['pill'], $n['resolved']], $feed['items']));
        $this->assertSame('X: you approved the plan.', $feed['items'][1]['body']);

        $this->assertSame(1, $store->markOnScreen('w', 'd2', 'S9', D::PLAN));
        $this->assertSame(['unseen' => 0, 'unread' => 0], array_intersect_key($store->feed('w'), ['unseen' => 1, 'unread' => 1]), 'on screen: read, so seen too');
        $this->assertSame([D::PLAN], array_map([D::class, 'ofRecord'], $store->openDecisions('w')), 'read, still open');
    }

    public function test_reconcile_settles_the_open_ones_and_asks_the_balance_only_for_a_top_up(): void
    {
        $store = new NotificationStore($this->dir);
        $store->add('w', ['kind' => 'decision', 'title' => 'T', 'body' => 'A: b', 'datasetId' => 'gone', 'searchId' => 'S1', 'decision' => D::PLAN]);
        $store->add('w', ['kind' => 'decision', 'title' => 'T', 'body' => 'B: b', 'datasetId' => 'oc', 'searchId' => 'S1', 'decision' => D::TOP_UP]);
        $store->add('w', ['kind' => 'decision', 'title' => 'T', 'body' => 'C: b', 'datasetId' => 'bad', 'searchId' => 'S1', 'decision' => D::GO_AHEAD]);
        $searches = ['oc' => self::s('stopped', ['stopReason' => 'out_of_credits'])];
        $searchOf = static function (string $id) use ($searches): ?array {
            if ($id === 'bad') { throw new \RuntimeException('unreadable'); }
            return $searches[$id] ?? null;
        };
        $asked = 0;
        $this->assertSame(1, D::reconcile($store, 'w', $searchOf, function () use (&$asked): bool { $asked++; return false; }));
        $this->assertSame(1, $asked);
        $this->assertSame(['Needs you', 'Needs you', 'Deleted'], array_column($store->feed('w')['items'], 'pill'), 'an unreadable dataset decides nothing');
        $this->assertSame(1, D::reconcile($store, 'w', $searchOf, static fn(string $ds): bool => $ds === 'oc'));
        $this->assertSame(['Needs you', 'Credits available', 'Deleted'], array_column($store->feed('w')['items'], 'pill'));
        $this->assertSame('B: your credits cover it again. Open it and Retry to carry on.', $store->feed('w')['items'][1]['body']);
    }
}
