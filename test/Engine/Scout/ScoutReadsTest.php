<?php

declare(strict_types=1);

namespace App\Test\Engine\Scout;

use App\Lib\Engine\Run\{ActionLoop, ActionModel, Family, PlanPriors, StopRules};
use App\Lib\Engine\Scout\{Scout, ScoutReads};
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use App\Test\Engine\Run\LoopRig;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * A first answer's rows as the pass's starting candidates (the parked scout_answer): each cited page read once as any page,
 * its rows kept through the usual checks from what the page shows with the page as their source, a cited row its page does not
 * name dropped and counted; the reads a family of their own (scout:<host>, one page a step), ranked in turn with the plan's
 * actions. On a made-up web (LoopRig): no live call.
 */
final class ScoutReadsTest extends TestCase
{
    use CommittedSwitches;

    protected function setUp(): void
    {
        $this->clearSwitches();
        putenv('SJ_PARKED_ON=' . Scout::SWITCH);
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    private const LIST = 'https://list.example/best-tea-shops';
    private const OWN = 'https://own.example/tea';
    private const EMPTY = 'https://empty.example/page';
    private const BLOCKED = 'https://blocked.example/';

    /** @return array<string, list<array<string, string>>> */
    private static function pages(): array
    {
        return [
            self::LIST => [['name' => 'Alpha Tea', 'phone' => '1'], ['name' => 'Beta Tea', 'phone' => '2'], ['name' => 'Gamma Tea', 'phone' => '3']],
            self::OWN => [['name' => 'Own Shop', 'phone' => '4']],
            self::EMPTY => [],
            'https://found.example/list' => [['name' => 'Found Shop', 'phone' => '5']],
        ];
    }

    /** The plan body's v2.scout: three rows on the listing (one it does not show), one on its own page, one each on a page of nothing and a blocked one. */
    private static function body(array $actions = []): array
    {
        return ['v2' => ['actions' => $actions, 'scout' => ['from' => 'chatgpt in run x', 'searched' => true, 'rows' => 6, 'pages' => [
            ['url' => self::LIST, 'rows' => ['Alpha Tea', 'Beta Tea', 'Delta Tea']],
            ['url' => self::OWN, 'rows' => ['Own Shop GmbH']],
            ['url' => self::EMPTY, 'rows' => ['Empty Row']],
            ['url' => self::BLOCKED, 'rows' => ['Blocked Row']],
        ]]]];
    }

    /** @return array{0: LoopRig, 1: ActionLoop, 2: ScoutReads} */
    private function pass(array $body, array $serp = ['shops' => ['https://found.example/list']]): array
    {
        $rig = LoopRig::make($serp, self::pages(), [], static function (string $url, CostMeter $meter): void {
            if ($url === self::BLOCKED) { throw new \RuntimeException('Ujeebu /markdown returned HTTP 400: the site answered 403'); }
            $meter->record('ujeebu', 'markdown', 10, 0.0);
        });
        $rig->frontier->add(Cursor::forInput(new DiscoveryInput('query', 'shops'), [], Cursor::FROM_PLAN));
        $scout = ScoutReads::forPass($body);
        $this->assertNotNull($scout);
        $loop = new ActionLoop(new ActionModel(PlanPriors::fromPlanBody($body)), new StopRules(), null, [], null, null, null, null, null, $scout);
        $loop->run($rig->parts());
        return [$rig, $loop, $scout];
    }

    public function test_each_cited_page_is_read_once_and_its_rows_kept_from_what_it_shows_with_the_page_as_their_source(): void
    {
        [$rig] = $this->pass(self::body());
        $reads = array_count_values($rig->read);
        $this->assertSame(1, $reads[self::LIST], 'a page three rows cite is read once');
        $this->assertSame(1, $reads[self::OWN]);
        $this->assertSame(1, $reads[self::EMPTY]);
        $this->assertSame(1, $reads['https://found.example/list'], 'the plan\'s own search still runs: the pass goes deeper');
        $kept = [];
        foreach ($rig->rows->rows as $r) { $kept[(string) $r->fields['name']] = $r->source['url']; }
        $this->assertSame(self::LIST, $kept['Alpha Tea'] ?? null, 'its page is its source');
        $this->assertSame(self::LIST, $kept['Beta Tea'] ?? null);
        $this->assertSame(self::LIST, $kept['Gamma Tea'] ?? null, 'the page read like any page: its other rows too');
        $this->assertSame(self::OWN, $kept['Own Shop'] ?? null, 'kept as the page names it');
        $this->assertArrayNotHasKey('Delta Tea', $kept, 'a cited row its page does not show is never a row');
        $this->assertArrayNotHasKey('Empty Row', $kept);
        $this->assertSame('https://found.example/list', $kept['Found Shop'] ?? null);
    }

    public function test_what_the_pages_gave_is_counted_in_the_trace_and_said_in_the_log(): void
    {
        [$rig, $loop] = $this->pass(self::body());
        $t = $loop->trace()['scout'];
        $this->assertSame(['from' => 'chatgpt in run x', 'searched' => true, 'rows' => 6, 'pages' => 4, 'pages_read' => 3, 'pages_failed' => 1, 'pages_not_reached' => 0,
            'pages_read_before' => 0, 'on_page' => 3, 'not_on_page' => 2, 'named_in_text' => 0, 'unread' => 1],
            array_diff_key($t, ['not_on_page_examples' => 1]));
        $this->assertSame([['name' => 'Delta Tea', 'url' => self::LIST], ['name' => 'Empty Row', 'url' => self::EMPTY]], $t['not_on_page_examples']);
        $this->assertContains("The first answer's pages: 3 of 4 read. Of the 5 rows they cite, 3 were on their page and went through the usual checks, 2 were not and were dropped. "
            . '1 page could not be read or was not reached.', $rig->notices);
        $families = array_column($loop->trace()['families'], null, 'family');
        $this->assertSame(Family::SCOUT, $families['scout:list.example']['type'] ?? null, 'a family of its own');
        $this->assertArrayNotHasKey('page:list.example', $families);
    }

    public function test_the_cited_pages_rank_in_turn_with_the_plans_actions_and_a_page_the_plan_ranks_keeps_its_rank(): void
    {
        $actions = [['tool' => 'web_search', 'query' => 'shops'], ['tool' => 'web_search', 'query' => 'more shops'], ['tool' => 'read_listing', 'url' => self::EMPTY]];
        $p = PlanPriors::fromPlanBody(self::body($actions));
        $this->assertSame(0, $p->rank(ScoutReads::cursor(self::LIST)), "the page most rows cite ranks with the plan's first action");
        $this->assertSame(1, $p->rank(ScoutReads::cursor(self::OWN)));
        $this->assertSame(2, $p->rank(ScoutReads::cursor(self::EMPTY)), 'the plan ranks it itself');
        $this->assertSame(3, $p->rank(ScoutReads::cursor(self::BLOCKED)));
        $this->assertFalse($p->pinned(ScoutReads::cursor(self::LIST)), 'never pinned: the person named none of them');
        putenv('SJ_PARKED_ON');
        $this->assertNull(PlanPriors::fromPlanBody(self::body($actions))->rank(ScoutReads::cursor(self::LIST)), 'off: the plan as it was');
        $this->assertNull(ScoutReads::forPass(self::body()), 'off: no page is read for it');
    }

    public function test_a_cited_page_the_plan_reads_itself_is_read_once_and_its_rows_counted(): void
    {
        $rig = LoopRig::make([], self::pages());
        $rig->frontier->add(new Cursor(Cursor::LISTING, self::LIST, 'list.example', ['query' => 'the plan\'s listing'], Cursor::FROM_PLAN));
        $body = ['v2' => ['scout' => ['from' => 'x', 'searched' => true, 'rows' => 2, 'pages' => [['url' => self::LIST, 'rows' => ['Alpha Tea', 'Delta Tea']]]]]];
        $scout = ScoutReads::forPass($body);
        $loop = new ActionLoop(new ActionModel(PlanPriors::fromPlanBody($body)), new StopRules(), null, [], null, null, null, null, null, $scout);
        $loop->run($rig->parts());
        $this->assertSame([self::LIST], $rig->read);
        $t = $loop->trace()['scout'];
        $this->assertSame([1, 1, 1], [$t['pages_read'], $t['on_page'], $t['not_on_page']]);
    }

    public function test_a_page_an_earlier_pass_read_is_neither_read_nor_counted_again(): void
    {
        $rig = LoopRig::make([], self::pages());
        $done = ScoutReads::cursor(self::LIST);
        $done->pagesRead = 1;
        $done->close(Cursor::EXHAUSTED);
        $rig->frontier->add($done);
        $body = ['v2' => ['scout' => ['from' => 'x', 'searched' => true, 'rows' => 2, 'pages' => [['url' => self::LIST, 'rows' => ['Alpha Tea']], ['url' => self::OWN, 'rows' => ['Own Shop GmbH']]]]]];
        $loop = new ActionLoop(new ActionModel(PlanPriors::fromPlanBody($body)), new StopRules(), null, [], null, null, null, null, null, ScoutReads::forPass($body));
        $loop->run($rig->parts());
        $this->assertSame([self::OWN], $rig->read);
        $t = $loop->trace()['scout'];
        $this->assertSame([1, 1, 1, 0, 0], [$t['pages_read'], $t['pages_read_before'], $t['on_page'], $t['not_on_page'], $t['unread']]);
    }

    public function test_a_scout_page_is_read_one_page_a_step(): void
    {
        $f = new Frontier();
        $f->add(ScoutReads::cursor(self::LIST));
        $this->assertSame(1, (new ActionModel(new PlanPriors()))->next($f, static fn(): bool => true)[1]);
        $g = new Frontier();
        $g->add(new Cursor(Cursor::SEED_URL, self::LIST, 'list.example'));
        $this->assertSame((int) \App\Lib\Engine\Thresholds::get('action.pages_per_step'), (new ActionModel(new PlanPriors()))->next($g, static fn(): bool => true)[1]);
        $this->assertSame(Family::SCOUT, Family::typeOfKey('scout:list.example'));
        $this->assertSame("list.example's pages the first answer cites", Family::of(ScoutReads::cursor('https://www.list.example/x'))->label);
    }

    public function test_a_page_seen_names_its_rows_by_its_entries_and_its_text_and_its_own_version_counts_as_it(): void
    {
        $s = new ScoutReads([['url' => self::LIST, 'rows' => ['Alpha Tea', 'Delta Tea', 'Omega Tea']]], ['from' => 'x', 'searched' => true, 'rows' => 3]);
        // The reader read the page's own version in the search's language: delivered under that address, the cited page's read's first page.
        $s->sawPage([['data' => ['name' => 'Alpha Tea', 'city' => 'Bonn'], 'provenance' => []]],
            ['url' => 'https://list.example/de/best-tea-shops', 'page' => 1, 'page_text' => '<p>Our list: <b>Delta</b> Tea, and more.</p>'], ScoutReads::cursor(self::LIST));
        $t = $s->trace();
        $this->assertSame([1, 1, 2, 1, 0], [$t['pages_read'], $t['on_page'], $t['not_on_page'], $t['named_in_text'], $t['unread']]);
        $this->assertSame(['name' => 'Delta Tea', 'url' => self::LIST, 'named_in_text' => true], $t['not_on_page_examples'][0]);
        // A page no cited row is on, from another cursor: not counted.
        $s->sawPage([['data' => ['name' => 'Omega Tea'], 'provenance' => []]], ['url' => 'https://other.example/', 'page' => 1], new Cursor(Cursor::SEED_URL, 'https://other.example/', 'other.example'));
        $this->assertSame(1, $s->trace()['on_page']);
    }

    public function test_a_page_a_cited_page_handed_on_counts_as_it_once_the_pass_started_its_reads(): void
    {
        $rig = LoopRig::make([], []);
        $s = new ScoutReads([['url' => self::LIST, 'rows' => ['Omega Tea', 'Delta Tea']]], ['from' => 'x', 'searched' => true, 'rows' => 2]);
        $s->start($rig->parts());
        $parent = $rig->frontier->get(ScoutReads::cursor(self::LIST)->id());
        $this->assertNotNull($parent, 'the cited page joined the frontier');
        // Its items are another kind than one row: their own pages are read for the entity, each handed on by the cited page.
        $item = new Cursor(Cursor::SEED_URL, 'https://items.example/omega', 'items.example', ['follow' => true], Cursor::FROM_POLICY, $parent->id());
        $s->sawPage([['data' => ['name' => 'Omega Tea'], 'provenance' => []]], ['url' => 'https://items.example/omega', 'page' => 1, 'source' => 'followed'], $item);
        $s->sawPage([['data' => ['name' => 'Other Item'], 'provenance' => []]], ['url' => 'https://items.example/other', 'page' => 1, 'source' => 'followed'], $item);
        $t = $s->trace();
        $this->assertSame([1, 1, 1], [$t['pages_read'], $t['on_page'], $t['not_on_page']], 'a row once on its page stays on it');
    }
}
