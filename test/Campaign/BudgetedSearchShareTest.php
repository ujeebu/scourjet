<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\Campaign\BudgetedSearchShare;
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use PHPUnit\Framework\TestCase;

/**
 * The parked budgeted_frontier: a round starts as many of the plan's searches not run yet as the credits left for
 * discovery cover, at the cost a search with the pages it led to was measured at, and at least one. Counted on a frontier
 * of cursors alone: started means read once (pagesRead 1).
 */
final class BudgetedSearchShareTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void { $this->clearSwitches(); }

    protected function tearDown(): void { $this->restoreSwitches(); }

    private static function all(): \Closure
    {
        return static fn(Cursor $c): bool => true;
    }

    /** A frontier of $n plan searches not run yet, q01, q02, ... in the plan's order. */
    private static function waiting(int $n, ?Frontier $f = null): Frontier
    {
        $f ??= new Frontier('s');
        $from = count($f->all());
        for ($i = 1; $i <= $n; $i++) {
            $f->add(new Cursor(Cursor::SERP_QUERY, sprintf('q%02d', $from + $i)));
        }
        return $f;
    }

    /**
     * A plan search already run, its own credits $credits, and a listing it found per entry of $listings (their credits),
     * read once each, or with $read false waiting unread.
     */
    private static function started(Frontier $f, string $query, float $credits, array $listings = [], bool $read = true): Cursor
    {
        $q = new Cursor(Cursor::SERP_QUERY, $query);
        $q->pagesRead = 1;
        $q->credits = $credits;
        $q->state = Cursor::EXHAUSTED;
        $f->add($q);
        foreach ($listings as $i => $c) {
            $l = new Cursor(Cursor::LISTING, "https://{$query}-{$i}.test/list", "{$query}-{$i}.test", ['query' => $query], Cursor::FROM_PLAN, $q->id());
            $l->pagesRead = $read ? 1 : 0;
            $l->credits = (float) $c;
            $f->add($l);
        }
        return $q;
    }

    public function test_the_searches_the_credits_cover_are_counted_in_rank_order(): void
    {
        $f = self::waiting(60);
        $this->assertSame(['waiting' => 60, 'covered' => 10, 'per_search' => 60.0], BudgetedSearchShare::covered($f, self::all(), 600.0));
        $this->assertSame(10, (new BudgetedSearchShare())->perRound($f, self::all(), 600.0, 1), 'the first 10 of the plan\'s order: the frontier picks them in that order');
        $this->assertSame(10, (new BudgetedSearchShare())->perRound($f, self::all(), 600.0, 0), 'asked before the first round, worked out too');
    }

    public function test_the_cost_per_search_is_measured_once_three_started(): void
    {
        $f = new Frontier('s');
        self::started($f, 'a', 5.0, [40]);
        self::started($f, 'b', 5.0, [70]);
        $this->assertSame(BudgetedSearchShare::PRIOR_CREDITS, BudgetedSearchShare::perSearch($f), 'two measured: the prior still stands');
        self::started($f, 'c', 5.0, [25]);
        $this->assertSame(50.0, BudgetedSearchShare::perSearch($f), '(45 + 75 + 30) / 3: a search with the pages it led to');
    }

    public function test_cheap_searches_whose_listings_wait_unread_do_not_shrink_the_cost_per_search(): void
    {
        // Round 1 ran three searches at 5 credits each; the listings they found wait for their read. Measured on the searches
        // alone, a search would cost 5 and 600 credits would start 120 more, whose pages the budget could not read.
        $f = self::waiting(60);
        foreach (['a', 'b', 'c'] as $q) { self::started($f, $q, 5.0, [0], false); }
        $this->assertSame(BudgetedSearchShare::PRIOR_CREDITS, BudgetedSearchShare::perSearch($f));
        $this->assertSame(['waiting' => 60, 'covered' => 10, 'per_search' => 60.0], BudgetedSearchShare::covered($f, self::all(), 600.0));
    }

    public function test_searches_read_with_their_pages_give_the_share(): void
    {
        $f = self::waiting(60);
        foreach (['a', 'b', 'c'] as $q) { self::started($f, $q, 5.0, [25]); }
        $this->assertSame(['waiting' => 60, 'covered' => 20, 'per_search' => 30.0], BudgetedSearchShare::covered($f, self::all(), 600.0),
            'a search and the page it found, 30 credits: 600 cover 20');
        self::started($f, 'd', 5.0, [0], false);
        $this->assertSame(30.0, BudgetedSearchShare::perSearch($f), 'a search whose page waits unread is left out of the mean');
        $blocked = self::started($f, 'e', 6.0);
        $off = new Cursor(Cursor::LISTING, 'https://off.test/list', 'off.test', ['query' => 'e'], Cursor::FROM_PLAN, $blocked->id());
        $off->close(Cursor::BLOCKED, 'blocked for scraping');
        $f->add($off);
        $this->assertSame(24.0, BudgetedSearchShare::perSearch($f), 'a page never to be read leaves nothing waiting: (30 + 30 + 30 + 6) / 4');
    }

    public function test_the_pages_a_lead_led_to_count_toward_the_search_that_found_it(): void
    {
        $f = new Frontier('s');
        foreach (['a', 'b'] as $q) { self::started($f, $q, 10.0, [20]); }
        $c = self::started($f, 'c', 10.0, [20]);
        // A lead the listing under c found, followed on its own page: its credits are c's search's too, through its listing.
        $listing = array_values(array_filter($f->all(), static fn(Cursor $x): bool => $x->parent === $c->id()))[0];
        $lead = new Cursor(Cursor::SEED_URL, 'https://own.test/', 'own.test', ['follow' => true, 'lead' => 'Own'], Cursor::FROM_PLAN, $listing->id());
        $lead->pagesRead = 1;
        $lead->credits = 30.0;
        $f->add($lead);
        $this->assertSame(40.0, BudgetedSearchShare::perSearch($f), '(30 + 30 + 60) / 3');
    }

    public function test_searches_that_cost_nothing_are_all_covered(): void
    {
        $f = self::waiting(8);
        foreach (['a', 'b', 'c'] as $q) { self::started($f, $q, 0.0); }
        $this->assertSame(['waiting' => 8, 'covered' => 8, 'per_search' => 0.0], BudgetedSearchShare::covered($f, self::all(), 100.0));
    }

    public function test_no_credit_cap_covers_every_search_and_a_spent_budget_leaves_one(): void
    {
        $f = self::waiting(60);
        $this->assertSame(60, (new BudgetedSearchShare())->perRound($f, self::all(), null, 1), 'no cap: every search the plan has');
        $this->assertSame(1, (new BudgetedSearchShare())->perRound($f, self::all(), 0.0, 1), 'a spent budget: one a round, never none');
        $this->assertSame(1, (new BudgetedSearchShare())->perRound(new Frontier('s'), self::all(), 600.0, 1), 'nothing waiting: the floor');
    }

    public function test_a_rolled_over_frontier_counts_only_the_searches_not_run_yet(): void
    {
        $earlier = new Frontier('earlier');
        foreach (['r1', 'r2', 'r3', 'r4', 'r5'] as $q) { self::started($earlier, $q, 20.0); }
        self::waiting(20, $earlier);
        // Find more: the stored frontier of an earlier search, loaded for this one.
        $f = Frontier::fromArray($earlier->toArray(), 'now');
        $this->assertTrue($f->rolledOver);
        $this->assertSame(['waiting' => 20, 'covered' => 10, 'per_search' => 20.0], BudgetedSearchShare::covered($f, self::all(), 200.0),
            'the searches run before are measured, not counted again');
    }

    public function test_the_share_is_kept_for_its_round_and_the_notice_said_once_a_pass(): void
    {
        $said = [];
        $share = new BudgetedSearchShare(static function (string $m) use (&$said): void { $said[] = $m; });
        $f = self::waiting(60);
        $this->assertSame(10, $share->perRound($f, self::all(), 600.0, 1));
        $this->assertSame(10, $share->perRound($f, self::all(), 0.0, 1), 'worked out on the round\'s first call');
        $this->assertSame(5, $share->perRound($f, self::all(), 300.0, 2));
        $this->assertSame(["The budget left covers 10 of the plan's 60 searches not run yet, at about 60 credits each with the pages they find. They run first, in the plan's order, and the others only while the budget lasts."], $said);
    }

    public function test_a_budget_that_covers_no_search_says_one_runs_a_round(): void
    {
        $said = [];
        $share = new BudgetedSearchShare(static function (string $m) use (&$said): void { $said[] = $m; });
        $this->assertSame(1, $share->perRound(self::waiting(30), self::all(), 30.0, 1));
        $this->assertSame(["The budget left covers none of the plan's 30 searches not run yet, at about 60 credits a search with the pages it finds. One runs a round, in the plan's order, while the budget lasts."], $said);
    }

    public function test_a_budget_that_covers_every_search_says_nothing(): void
    {
        $said = [];
        $share = new BudgetedSearchShare(static function (string $m) use (&$said): void { $said[] = $m; });
        $this->assertSame(12, $share->perRound(self::waiting(12), self::all(), 6000.0, 1));
        $this->assertSame(12, $share->perRound(self::waiting(12), self::all(), null, 2));
        $this->assertSame([], $said);
    }

    public function test_listings_lead_follow_ups_and_searches_the_pass_may_not_read_are_not_waiting(): void
    {
        $f = self::waiting(3);
        $q = self::started($f, 'run', 10.0);
        $f->add(new Cursor(Cursor::LISTING, 'https://list.test/', 'list.test', ['query' => 'run'], Cursor::FROM_PLAN, $q->id()));
        $f->add(new Cursor(Cursor::SERP_QUERY, '"Acme" company', '', ['lead' => 'Acme']));
        $f->add(new Cursor(Cursor::SERP_QUERY, 'paused'));
        $blocked = new Cursor(Cursor::SERP_QUERY, 'blocked');
        $blocked->close(Cursor::BLOCKED, 'failed');
        $f->add($blocked);
        $eligible = static fn(Cursor $c): bool => $c->value !== 'paused';
        $this->assertSame(3, BudgetedSearchShare::covered($f, $eligible, null)['waiting'], 'q01 to q03 only');
    }

    public function test_off_there_is_no_share(): void
    {
        $this->assertNull(BudgetedSearchShare::parked());
        putenv('SJ_PARKED_ON=budgeted_frontier');
        $this->assertInstanceOf(BudgetedSearchShare::class, BudgetedSearchShare::parked());
    }
}
