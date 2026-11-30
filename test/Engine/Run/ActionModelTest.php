<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Run\ActionModel;
use App\Lib\Engine\Run\Family;
use App\Lib\Engine\Run\PlanPriors;
use App\Lib\Engine\Run\StepOutcome;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Frontier\Frontier;
use PHPUnit\Framework\TestCase;

final class ActionModelTest extends TestCase
{
    private static function query(string $q, array $params = []): Cursor
    {
        return Cursor::forInput(new \App\Lib\Harvester\Discovery\DiscoveryInput('query', $q, $params));
    }

    private static function page(string $url, ?Cursor $parent = null): Cursor
    {
        return new Cursor($parent === null ? Cursor::SEED_URL : Cursor::LISTING, $url, Cursor::hostOf($url), [], Cursor::FROM_PLAN, $parent?->id());
    }

    private static function all(): callable
    {
        return static fn(Cursor $c): bool => true;
    }

    /** Runs the model's picks, each step closing its action, and says what ran in order. @return list<string> */
    private static function order(ActionModel $m, Frontier $f, int $steps): array
    {
        $out = [];
        for ($i = 0; $i < $steps; $i++) {
            $next = $m->next($f, self::all());
            if ($next === null) { break; }
            [$c] = $next;
            $c->pagesRead++;
            $c->close(Cursor::EXHAUSTED);
            $m->observe($c, $f, new StepOutcome(5.0, 0, 1, 0, true, true));
            $out[] = $c->value;
        }
        return $out;
    }

    public function test_the_cold_start_tries_each_kind_of_tool_before_more_of_one(): void
    {
        $f = new Frontier();
        foreach (['https://a.test/list', 'https://b.test/list', 'https://c.test/list'] as $u) { $f->add(self::page($u)); }
        $f->add(self::query('web words'));
        $f->add(self::query('maps words', ['search_type' => 'maps']));
        $order = self::order(new ActionModel(new PlanPriors()), $f, 3);
        // One of each kind first, in the plan's order.
        $this->assertSame(['https://a.test/list', 'web words', 'maps words'], $order);
    }

    public function test_a_named_source_runs_first(): void
    {
        $f = new Frontier();
        $f->add(self::query('first words'));
        $f->add(self::page('https://named.test/list'));
        $priors = new PlanPriors([['tool' => 'web_search', 'query' => 'first words'], ['tool' => 'read_listing', 'url' => 'https://named.test/list', 'pinned' => true]]);
        $this->assertSame(['https://named.test/list', 'first words'], self::order(new ActionModel($priors), $f, 2));
    }

    public function test_the_plans_rank_orders_actions_of_one_kind(): void
    {
        $f = new Frontier();
        foreach (['words a', 'words b', 'words c'] as $q) { $f->add(self::query($q)); }
        $priors = new PlanPriors([['tool' => 'web_search', 'query' => 'words c'], ['tool' => 'web_search', 'query' => 'words a'], ['tool' => 'web_search', 'query' => 'words b']]);
        $this->assertSame(['words c', 'words a', 'words b'], self::order(new ActionModel($priors), $f, 3));
    }

    public function test_a_family_that_keeps_rows_goes_before_one_that_does_not(): void
    {
        $f = new Frontier();
        $web = [self::query('web one'), self::query('web two')];
        $maps = [self::query('maps one', ['search_type' => 'maps']), self::query('maps two', ['search_type' => 'maps'])];
        foreach ([...$web, ...$maps] as $c) { $f->add($c); }
        $m = new ActionModel(new PlanPriors());
        // The cold start: one of each; maps keeps 10 rows, the web search's one result page keeps none.
        $this->step($m, $f, $web[0], 0);
        $this->step($m, $f, $maps[0], 10);
        [$next] = $m->next($f, self::all());
        $this->assertSame('maps two', $next->value);
    }

    public function test_a_family_of_bare_names_ranks_below_one_whose_rows_fill_the_request_at_the_same_cost(): void
    {
        $f = new Frontier();
        $en = [self::query('words one', ['lang' => 'en']), self::query('words two', ['lang' => 'en'])];
        $fr = [self::query('mots un', ['lang' => 'fr']), self::query('mots deux', ['lang' => 'fr'])];
        foreach ([...$en, ...$fr] as $c) { $f->add($c); }
        $m = new ActionModel(new PlanPriors());
        // The same kept rows for the same credits: the English searches' rows are bare names (a fifth of the columns), the
        // French ones' fill every wanted column.
        $this->step($m, $f, $en[0], 5, 1.0);
        $this->step($m, $f, $fr[0], 5, 5.0);
        [$next] = $m->next($f, self::all());
        $this->assertSame('mots deux', $next->value);
        $this->assertSame(1.0, $m->families()['search:search:en']->value);
        $this->assertSame(5, $m->families()['search:search:en']->rows, 'rows stay what the stop rules count');
    }

    public function test_a_learned_prior_is_worth_less_evidence_than_the_memorys_own(): void
    {
        $own = new PlanPriors([], ['page:a.test' => ['rows' => 10.0, 'cost' => 10.0, 'value' => 8.0]]);
        $learned = new PlanPriors([], ['page:a.test' => ['rows' => 10.0, 'cost' => 10.0, 'value' => 8.0, 'weight' => 0.25]]);
        $p = $own->prior('page:a.test', Family::PAGE);
        $q = $learned->prior('page:a.test', Family::PAGE);
        $this->assertEqualsWithDelta($p['value'] / $p['cost'], $q['value'] / $q['cost'], 1e-9, 'the same rate');
        $this->assertSame($p['cost'] * 0.25, $q['cost'], 'a quarter of the evidence');
        // An older memory entry with no value: its rows at the default fill.
        $old = (new PlanPriors([], ['page:a.test' => ['rows' => 10.0, 'cost' => 10.0]]))->prior('page:a.test', Family::PAGE);
        $this->assertEqualsWithDelta((float) \App\Lib\Engine\Thresholds::get('action.default_fill'), $old['value'] / $old['cost'], 1e-9);
    }

    /**
     * @covers-rule R6
     */
    public function test_a_family_is_left_after_its_empty_streak_and_says_so(): void
    {
        $f = new Frontier();
        $searches = [];
        foreach (range(1, 6) as $i) { $f->add($searches[] = self::query('news ' . $i, ['search_type' => 'news'])); }
        $f->add(self::query('web words'));
        $m = new ActionModel(new PlanPriors());
        foreach (array_slice($searches, 0, 4) as $c) { $this->step($m, $f, $c, 0); }
        $stats = $m->families()['search:news'];
        $this->assertTrue($stats->left());
        $this->assertStringContainsString('news searches', implode(' ', $m->drainNotices()));
        $left = [];
        while (($n = $m->next($f, self::all())) !== null) { $left[] = $n[0]->value; $n[0]->close(Cursor::EXHAUSTED); }
        $this->assertSame(['web words'], $left, 'the left family\'s other searches no longer run');
    }

    public function test_a_named_family_is_never_left_by_code(): void
    {
        $f = new Frontier();
        $searches = [];
        foreach (range(1, 5) as $i) { $f->add($searches[] = self::query('news ' . $i, ['search_type' => 'news'])); }
        $m = new ActionModel(new PlanPriors([['tool' => 'news_search', 'query' => 'news 1', 'pinned' => true]]));
        foreach (array_slice($searches, 0, 4) as $c) {
            $m->next($f, self::all());
            $this->step($m, $f, $c, 0);
        }
        $this->assertFalse($m->families()['search:news']->left());
    }

    public function test_a_search_settles_once_its_pages_are_read_and_their_rows_are_its_own(): void
    {
        $f = new Frontier();
        $q = self::query('web words');
        $f->add($q);
        $m = new ActionModel(new PlanPriors());
        $q->pagesRead++;
        $q->close(Cursor::EXHAUSTED);
        $f->add($p1 = self::page('https://a.test/1', $q));
        $f->add($p2 = self::page('https://b.test/1', $q));
        $m->observe($q, $f, new StepOutcome(5.0, 0, 1, 2, true, true));
        $this->assertSame(0, $m->families()['search:search']->settled, 'not settled while its pages wait');
        $this->step($m, $f, $p1, 3);
        $this->step($m, $f, $p2, 0);
        $s = $m->families()['search:search'];
        $this->assertSame(1, $s->settled);
        $this->assertSame(1, $s->paid, 'its pages kept rows: it paid');
        $this->assertSame(3, $s->rows);
    }

    public function test_a_hosts_pages_are_spread_over_its_listings_and_an_unread_one_goes_first(): void
    {
        $f = new Frontier();
        $q = self::query('web words');
        $q->pagesRead++;
        $q->close(Cursor::EXHAUSTED);
        $f->add($q);
        $f->add($a = self::page('https://one.test/a', $q));
        $f->add($b = self::page('https://one.test/b', $q));
        $m = new ActionModel(new PlanPriors());
        $m->observe($q, $f, new StepOutcome(5.0, 0, 1, 2, true, true));
        [$c, $pages] = $m->next($f, self::all());
        $this->assertSame($a, $c);
        $this->assertSame(1, $pages, 'two listings wait on the host: one page each');
        $a->pagesRead++;   // read, still open (a next page)
        $m->observe($a, $f, new StepOutcome(10.0, 2, 1, 0, true, true));
        [$c2] = $m->next($f, self::all());
        $this->assertSame($b, $c2, 'the host\'s unread listing before the next page of the read one');
    }

    public function test_a_search_whose_links_wait_to_resolve_does_not_settle_dry(): void
    {
        $f = new Frontier();
        $m = new ActionModel(new PlanPriors());
        $q = self::query('web words');
        $f->add($q);
        $q->pagesRead++;
        $q->close(Cursor::EXHAUSTED);
        $m->observe($q, $f, new StepOutcome(5.0, 0, 1, 0, true, true), [$q->id() => true]);
        $this->assertSame(0, $m->families()['search:search']->settled, 'its pages are still to come');
        // The links resolve: its page joins, is read and keeps rows; the search settles as paid.
        $f->add($p = self::page('https://a.test/1', $q));
        $this->step($m, $f, $p, 2);
        $this->assertSame(1, $m->families()['search:search']->paid);
    }

    public function test_a_page_of_its_roots_own_family_is_counted_once(): void
    {
        $f = new Frontier();
        $m = new ActionModel(new PlanPriors());
        $seed = self::page('https://one.test/list');
        $f->add($seed);
        $this->step($m, $f, $seed, 0);
        $f->add($next = self::page('https://one.test/list?page=2', $seed));
        $this->step($m, $f, $next, 3);
        $this->assertSame(3, $m->families()['page:one.test']->rows);
        $this->assertSame(10.0, $m->families()['page:one.test']->cost);
    }

    public function test_breadth_is_done_once_every_action_that_may_run_was_started(): void
    {
        $f = new Frontier();
        $m = new ActionModel(new PlanPriors());
        $f->add($a = self::query('a'));
        $f->add($b = self::query('b'));
        $this->assertFalse($m->breadthDone($f, self::all()));
        $a->pagesRead++;
        $b->pagesRead++;
        $this->assertTrue($m->breadthDone($f, self::all()));
    }

    public function test_leads_take_every_other_step(): void
    {
        $f = new Frontier();
        foreach (['w1', 'w2'] as $q) { $f->add(self::query($q)); }
        foreach (['https://l.test/1', 'https://l.test/2'] as $u) { $f->add(new Cursor(Cursor::SEED_URL, $u, 'l.test', ['follow' => true, 'lead' => 'X'])); }
        $order = self::order(new ActionModel(new PlanPriors()), $f, 4);
        $this->assertSame(['https://l.test/1', 'w1', 'https://l.test/2', 'w2'], $order);
    }

    public function test_a_searchs_result_pages_go_in_the_order_found(): void
    {
        $f = new Frontier();
        $search = self::query('yoga studios barcelona');
        $f->add($search);
        $m = new ActionModel(new PlanPriors());
        [$c] = $m->next($f, self::all());
        $c->pagesRead++;
        $c->close(Cursor::EXHAUSTED);
        foreach (['https://pizza.test/best', 'https://retreats.test/spain', 'https://guide.test/yoga'] as $u) {
            $f->add(new Cursor(Cursor::LISTING, $u, Cursor::hostOf($u), ['query' => $search->value], Cursor::FROM_PLAN, $search->id()));
        }
        $m->observe($c, $f, new StepOutcome(5.0, 0, 1, 0, true, true));
        $this->assertSame(['https://pizza.test/best', 'https://retreats.test/spain', 'https://guide.test/yoga'], self::order($m, $f, 5));
    }

    public function test_families_are_keyed_by_tool_language_and_host_only(): void
    {
        $this->assertSame('search:maps:fr', Family::of(self::query('x', ['search_type' => 'maps', 'lang' => 'fr']))->key);
        $this->assertSame('page:shop.test', Family::of(self::page('https://www.shop.test/a'))->key);
        $this->assertSame('search:maps', Family::of(self::query('x', ['search_type' => 'maps', 'lang' => 'fr']))->tool);
    }

    private function step(ActionModel $m, Frontier $f, Cursor $c, int $rows, ?float $value = null): void
    {
        $first = !$c->started();
        $c->pagesRead++;
        $c->close(Cursor::EXHAUSTED);
        $m->observe($c, $f, new StepOutcome(5.0, $rows, 1, 0, $first, true, $value));
    }
}
