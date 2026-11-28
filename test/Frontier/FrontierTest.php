<?php
namespace Test\Frontier;

use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Frontier\FrontierStore;
use PHPUnit\Framework\TestCase;

final class FrontierTest extends TestCase
{
    private static function listing(string $url, ?string $parent = null): Cursor
    {
        return new Cursor(Cursor::LISTING, $url, Cursor::hostOf($url), ['query' => 'q'], Cursor::FROM_PLAN, $parent);
    }

    /** Runs one round, answering each step with $read(cursor, pages) => pages read. @return list<array{0:string,1:int}> */
    private static function round(Frontier $f, int $perRound, ?callable $read = null): array
    {
        $steps = [];
        $f->beginRound();
        while (($s = $f->nextStep($perRound, static fn() => true)) !== null) {
            [$c, $pages] = $s;
            $n = $read !== null ? $read($c, $pages) : $pages;
            $c->pagesRead += $n;
            $f->stepped($c, $n);
            $steps[] = [$c->value, $pages];
        }
        return $steps;
    }

    public function test_a_sellers_customer_page_search_goes_before_the_plans_other_new_searches(): void
    {
        // buyer_sources (parked): a vendor search's sellers are each searched for their customer pages, where the rows are; those
        // searches are the vendor search's follow-up, never behind the plan's other new searches (a plan may hold a hundred).
        $f = new Frontier('s1');
        foreach (['web data API providers', 'q1', 'q2', 'q3', 'q4', 'q5'] as $q) { $f->add(new Cursor(Cursor::SERP_QUERY, $q)); }
        $f->add(new Cursor(Cursor::SERP_QUERY, 'site:vendor-a.test (customers)', '', ['vendor' => 'vendor-a.test', 'search_type' => 'search']));
        $f->add(new Cursor(Cursor::SERP_QUERY, 'site:vendor-b.test (customers)', '', ['vendor' => 'vendor-b.test', 'search_type' => 'search']));
        $f->beginRound();
        $picked = [];
        while (($s = $f->nextStep(2, static fn() => true, 4)) !== null) { $picked[] = $s[0]->value; $s[0]->close(Cursor::EXHAUSTED); }
        $this->assertSame(['site:vendor-a.test (customers)', 'site:vendor-b.test (customers)', 'web data API providers', 'q1', 'q2', 'q3', 'q4', 'q5'], $picked);
    }

    public function test_lead_follow_ups_are_interleaved_cheapest_first_and_wait_for_no_host_share(): void
    {
        // A listing gave four leads on its own host: their own pages are read between the other steps,
        // a lead's link before a search for a lead, and the host's round share does not hold them back.
        $f = new Frontier('s1');
        $f->add(self::listing('https://dir.test/list1'));
        $f->add(self::listing('https://other.test/list'));
        $f->add(self::listing('https://third.test/list'));
        $f->add(new Cursor(Cursor::SERP_QUERY, '"Paper D" paper', '', ['lead' => 'Paper D'], Cursor::FROM_PLAN));
        foreach (['a', 'b', 'c'] as $x) { $f->add(new Cursor(Cursor::SEED_URL, "https://dir.test/p/$x", 'dir.test', ['follow' => true, 'lead' => "Paper $x"], Cursor::FROM_PLAN)); }
        $this->assertSame(4, $f->openLeads());
        $steps = array_column(self::round($f, 1), 0);
        $this->assertSame(['https://dir.test/p/a', 'https://dir.test/list1', 'https://dir.test/p/b', 'https://other.test/list', 'https://dir.test/p/c',
            'https://third.test/list', '"Paper D" paper'], $steps);
        $this->assertSame(0, $f->openLeads());
    }

    public function test_round_caps_pages_per_host(): void
    {
        // One query found 8 links on the same directory: the host still gets 2 pages a round,
        // spread over its cursors, while another host gets its own 2.
        $f = new Frontier('s1');
        foreach (range(1, 8) as $i) { $f->add(self::listing("https://dir.test/list{$i}")); }
        $f->add(self::listing('https://other.test/list'));

        $steps = self::round($f, 2);

        $dir = array_values(array_filter($steps, static fn($s) => str_contains($s[0], 'dir.test')));
        $this->assertSame([['https://dir.test/list1', 1], ['https://dir.test/list2', 1]], $dir, 'two pages for the host, one per cursor');
        $this->assertContains(['https://other.test/list', 2], $steps, 'a host with one cursor gets both pages');

        // The next round goes on with the cursors not yet started.
        $next = array_values(array_filter(self::round($f, 2), static fn($s) => str_contains($s[0], 'dir.test')));
        $this->assertSame(['https://dir.test/list3', 'https://dir.test/list4'], array_column($next, 0));
    }

    public function test_new_cursors_before_known_ones(): void
    {
        $f = new Frontier('s1');
        $low = self::listing('https://a.test/x');
        $high = self::listing('https://b.test/x');
        $fresh = self::listing('https://c.test/x');
        foreach ([$low, $high, $fresh] as $c) { $f->add($c); }
        $low->pagesRead = 2; $low->lastYield = 1.0;
        $high->pagesRead = 2; $high->lastYield = 9.0;

        $order = array_column(self::round($f, 2), 0);

        $this->assertSame(['https://c.test/x', 'https://b.test/x', 'https://a.test/x'], $order,
            'not yet started first, then by recent yield');
    }

    public function test_plan_version_adds_and_prunes_cursors(): void
    {
        $f = new Frontier('s1');
        $kept = Cursor::forInput(new DiscoveryInput('query', 'kept query'));
        $dropped = Cursor::forInput(new DiscoveryInput('query', 'dropped query'));
        $f->syncRoots([$kept, $dropped]);
        $f->add(self::listing('https://dir.test/a', $dropped->id()));
        $f->add(self::listing('https://dir.test/b', $kept->id()));
        $f->add(Cursor::forInput(new DiscoveryInput('query', 'follow-up'), [], Cursor::FROM_EVALUATOR));
        $kept->pagesRead = 1;
        $kept->close(Cursor::EXHAUSTED);

        // The next plan version drops one query and adds a seed URL.
        $f->syncRoots([
            Cursor::forInput(new DiscoveryInput('query', 'kept query')),
            Cursor::forInput(new DiscoveryInput('url', 'https://seed.test/list')),
        ]);

        $values = array_map(static fn(Cursor $c) => $c->value, $f->all());
        $this->assertSame(['kept query', 'https://dir.test/b', 'follow-up', 'https://seed.test/list'], $values,
            'the dropped query and its listing are pruned; the evaluator query stays; the seed joins');
        $this->assertSame(Cursor::EXHAUSTED, $f->get($kept->id())->state, 'a kept cursor keeps its state');
        $this->assertSame(Cursor::SEED_URL, $f->all()[3]->kind);
    }

    public function test_a_query_that_is_a_url_is_a_seed_and_shares_the_listing_id(): void
    {
        $seed = Cursor::forInput(new DiscoveryInput('query', 'https://dir.test/list'));
        $this->assertSame(Cursor::SEED_URL, $seed->kind);
        $this->assertSame($seed->id(), self::listing('https://dir.test/list')->id(), 'one source, one cursor');
        $this->assertSame(Cursor::MAPS_QUERY, Cursor::forInput(new DiscoveryInput('query', 'q'), ['search_type' => 'maps'])->kind);
    }

    public function test_store_round_trip_keeps_the_walk_position(): void
    {
        $store = FrontierStore::inMemory('s1');
        $f = $store->load();
        $c = self::listing('https://dir.test/list');
        $f->add($c);
        $c->next = 'https://dir.test/list?page=3';
        $c->page = 3;
        $c->pagesRead = 2;
        $c->newEntities = 7;
        $c->page1Hash = 'abc';
        $c->remember('sig');
        $c->rememberNames(['quillpad', 'autoscrape']);
        $store->save($f);

        $again = $store->load()->get($c->id());

        $this->assertSame('s1', $store->stored()['search_id']);
        $this->assertSame(['https://dir.test/list?page=3', 3, 2, 7, 'abc', ['sig' => true]],
            [$again->next, $again->page, $again->pagesRead, $again->newEntities, $again->page1Hash, $again->seen]);
        $this->assertFalse($again->remember('sig'), 'a signature seen before is known after the round trip');
        $this->assertTrue($again->knowsAll(['autoscrape']), 'the names the walk gave are known after the round trip');
        $this->assertFalse($again->knowsAll(['autoscrape', 'brightplume']));
        $this->assertFalse($again->knowsAll([]), 'a page of no names is never a repeat by its names');
    }

    public function test_another_search_rewinds_exhausted_cursors_and_keeps_the_others(): void
    {
        $f = new Frontier('s1');
        $states = [Cursor::OPEN, Cursor::EXHAUSTED, Cursor::DEAD, Cursor::BLOCKED];
        foreach ($states as $i => $state) {
            $c = self::listing("https://h{$i}.test/x");
            $c->page = 4; $c->next = "https://h{$i}.test/x?page=4"; $c->pagesRead = 3; $c->page1Hash = 'h';
            $c->close($state);
            $f->add($c);
        }

        $same = Frontier::fromArray($f->toArray(), 's1');
        $this->assertSame($states, array_map(static fn(Cursor $c) => $c->state, $same->all()), 'the same search keeps every state');

        $next = Frontier::fromArray($f->toArray(), 's2')->all();
        $this->assertSame([Cursor::OPEN, Cursor::OPEN, Cursor::DEAD, Cursor::BLOCKED], array_map(static fn(Cursor $c) => $c->state, $next));
        $this->assertSame([4, 1], [$next[0]->page, $next[1]->page], 'an open cursor resumes; an exhausted one goes back to page 1');
        $this->assertTrue($next[1]->recheck);
        $this->assertSame('h', $next[1]->page1Hash, 'its page-1 hash is kept to compare');
    }

    public function test_find_more_reopens_cursors_blocked_by_failures_but_not_hosts_that_may_not_be_read(): void
    {
        $f = new Frontier('s1');
        $failing = self::listing('https://flaky.test/x');
        foreach (range(1, Cursor::MAX_FAILURES) as $_) { $failing->failed('timeout'); }
        $offLimits = self::listing('https://walled.test/x');
        $offLimits->close(Cursor::BLOCKED, 'blocked for scraping');
        $f->add($failing); $f->add($offLimits);
        $this->assertSame(Cursor::BLOCKED, $failing->state);

        $same = Frontier::fromArray($f->toArray(), 's1')->all();
        $this->assertSame([Cursor::BLOCKED, Cursor::BLOCKED], [$same[0]->state, $same[1]->state], 'not within the same search');

        $next = Frontier::fromArray($f->toArray(), 's2')->all();
        $this->assertSame([Cursor::OPEN, 0], [$next[0]->state, $next[0]->failures]);
        $this->assertSame(Cursor::BLOCKED, $next[1]->state);
    }

    public function test_breadth_is_done_once_every_open_cursor_was_read(): void
    {
        $f = new Frontier('s1');
        $a = self::listing('https://a.test/x');
        $b = self::listing('https://b.test/x');
        $f->add($a); $f->add($b);
        $a->pagesRead = 1;
        $this->assertFalse($f->breadthDone(static fn() => true));
        $this->assertTrue($f->breadthDone(static fn(Cursor $c) => $c !== $b), 'a cursor that may not be read this pass does not count');
        $b->close(Cursor::DEAD);
        $this->assertTrue($f->breadthDone(static fn() => true));
    }
}
