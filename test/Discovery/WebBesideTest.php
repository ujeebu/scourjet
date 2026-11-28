<?php
namespace App\Test\Discovery;

use App\Lib\Harvester\Discovery\{DiscoveryInput, SerpQueriesStrategy, WebBeside};
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Knowledge\ToolCatalog;
use App\Lib\Harvester\Plan;
use PHPUnit\Framework\TestCase;

/**
 * Plain web search beside a search's own type (parked web_beside_own_type): phase 6's reference
 * set drafted three job postings requests and a news one with jobs or news as the search's own
 * type, and none of them ran a web search (only a maps search ran its queries on the web too).
 * One rule for every own type, sized by what both gave this kind of row before; never crowded out.
 */
final class WebBesideTest extends TestCase
{
    /** Learned outcomes of one tool for one kind, as RulesStore::toolOutcomes keeps them. */
    private static function learned(array $byTool, string $kind = 'head:job'): array
    {
        $out = [];
        foreach ($byTool as $tool => [$calls, $credits, $rows, $kept, $wrong]) {
            $out[$tool][$kind] = ['calls' => $calls, 'credits' => $credits, 'rows' => $rows, 'kept' => $kept, 'wrong' => $wrong, 'cut' => $rows - $kept, 'seconds' => $calls * 9.0];
        }
        return $out;
    }

    public function test_with_nothing_learned_the_plan_s_queries_take_turns_on_any_own_type_but_web_search(): void
    {
        foreach (['jobs', 'news', 'videos', 'maps'] as $own) {
            $b = WebBeside::size($own, [], 'head:job', 4);
            $this->assertTrue($b->active(), $own);
            $this->assertSame(2, $b->perRound(), "$own: half of a round's four searches");
            $this->assertSame([true, true, true, true], array_map($b->twin(...), [0, 1, 2, 3]), "$own: every query and its web search");
            $this->assertSame('turns', $b->trace()['why']);
        }
        $this->assertFalse(WebBeside::size('search', [], 'head:job', 4)->active(), 'web search is the own type: nothing to add');
        $this->assertFalse(WebBeside::size('shopping', [], null, 4, [], 'search')->active(), 'a type the API is sent as a web search (a shopping search) is web search');
        $this->assertSame('search', \App\Lib\Harvester\Provider\UjeebuProvider::sentType('shopping'));
        $this->assertSame('jobs', \App\Lib\Harvester\Provider\UjeebuProvider::sentType('jobs'));
    }

    public function test_learned_yield_sizes_it_and_it_is_never_crowded_out_nor_more_than_half(): void
    {
        // Web search worse for the kind: 5 right rows per 100 credits against the jobs searches' 40: its share of 4 rounds to 0, held at one.
        $worse = WebBeside::size('jobs', self::learned(['serp:search' => [20, 400, 40, 22, 2], 'serp:jobs' => [40, 200, 100, 85, 5]]), 'head:job', 4);
        $this->assertSame(1, $worse->perRound(), 'never crowded out: one web search a round');
        $this->assertSame('worse', $worse->trace()['why']);
        $this->assertSame([true, false, false, true, false, false, true], array_map($worse->twin(...), range(0, 6)),
            'the first query and every third: one web search in each round of four (web, own, own, own)');
        // Close: 30 against 40 per 100 credits: 0.43 of the round, two of four.
        $close = WebBeside::size('jobs', self::learned(['serp:search' => [20, 200, 70, 62, 2], 'serp:jobs' => [40, 200, 100, 85, 5]]), 'head:job', 4);
        $this->assertSame(2, $close->perRound());
        // Better: half, never more (the own type keeps its place too).
        $better = WebBeside::size('news', self::learned(['serp:search' => [20, 200, 100, 90, 0], 'serp:news' => [20, 200, 40, 30, 0]], 'head:article'), 'head:article', 4);
        $this->assertSame([2, 'better'], [$better->perRound(), $better->trace()['why']]);
        // Quality first: web search's learned precision under min_precision gives it the least share.
        $poor = WebBeside::size('jobs', self::learned(['serp:search' => [20, 200, 40, 12, 0], 'serp:jobs' => [4, 40, 20, 18, 0]]), 'head:job', 4);
        $this->assertSame([1, 'poor'], [$poor->perRound(), $poor->trace()['why']]);
    }

    public function test_too_little_learned_on_either_side_is_nothing_learned_and_another_kind_s_yield_is_not_this_one_s(): void
    {
        // The jobs searches spent 40 credits on the kind: under min_credits (100), so no comparison: they take turns.
        $few = WebBeside::size('jobs', self::learned(['serp:search' => [20, 400, 40, 22, 2], 'serp:jobs' => [8, 40, 30, 28, 0]]), 'head:job', 4);
        $this->assertSame([2, 'turns'], [$few->perRound(), $few->trace()['why']]);
        $other = WebBeside::size('jobs', self::learned(['serp:search' => [20, 400, 40, 22, 2], 'serp:jobs' => [40, 200, 100, 85, 5]], 'head:place'), 'head:job', 4);
        $this->assertSame([2, 'turns'], [$other->perRound(), $other->trace()['why']], 'learned for places, not jobs');
    }

    public function test_the_catalog_gives_its_knobs_and_the_install_s_search_types(): void
    {
        $catalog = ToolCatalog::installed();
        $this->assertSame(1, (int) $catalog->webBesideSettings()['min_per_round']);
        $this->assertSame(2, WebBeside::forPass($catalog, [], ['serp_search_type' => 'jobs'], 'head:job', 4)->perRound());
        $this->assertFalse(WebBeside::forPass($catalog, [], ['serp_search_type' => 'shopping'], 'head:product', 4)->active(), 'a shopping search is sent as a web search');
        $this->assertFalse(WebBeside::forPass($catalog, [], [], 'head:job', 4)->active(), 'no own type: web search');
        $this->assertStringContainsString('2 of every 4', WebBeside::forPass($catalog, [], ['serp_search_type' => 'jobs'], 'head:job', 4)->notice());
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    private static function inputs(array $sources, array $seeds, ?WebBeside $beside): array
    {
        $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string']], 'sources' => $sources]);
        $in = iterator_to_array((new SerpQueriesStrategy($beside))->inputs($config, Plan::fromArray(['seed_queries' => $seeds]), null), false);
        return array_map(static fn(DiscoveryInput $i): array => [$i->value, $i->params], $in);
    }

    public function test_a_jobs_search_s_plain_queries_get_their_web_searches_first_and_its_typed_inputs_keep_their_own(): void
    {
        $seeds = ['nurse jobs Leeds', 'RN vacancies Leeds', ['query' => 'registered nurse', 'params' => ['search_type' => 'jobs', 'date_posted' => 'week']], 'https://board.test/jobs'];
        $sources = ['serp_search_type' => 'jobs'];
        $this->assertSame([['nurse jobs Leeds', []], ['RN vacancies Leeds', []], ['registered nurse', ['search_type' => 'jobs', 'date_posted' => 'week']], ['https://board.test/jobs', []]],
            self::inputs($sources, $seeds, null), 'off: as before, no web search on a jobs search');
        $this->assertSame([
            ['nurse jobs Leeds', ['search_type' => 'search']], ['nurse jobs Leeds', []],
            ['RN vacancies Leeds', ['search_type' => 'search']], ['RN vacancies Leeds', []],
            ['registered nurse', ['search_type' => 'jobs', 'date_posted' => 'week']], ['https://board.test/jobs', []],
        ], self::inputs($sources, $seeds, WebBeside::size('jobs', [], 'head:job', 4)), 'on: each plain query\'s web search just before it; the plan\'s own jobs search as it was (its id kept); a typed input and a page as they are');
        $worse = WebBeside::size('jobs', self::learned(['serp:search' => [20, 400, 40, 22, 2], 'serp:jobs' => [40, 200, 100, 85, 5]]), 'head:job', 4);
        $this->assertSame([['a', ['search_type' => 'search']], ['a', []], ['b', []], ['c', []], ['d', ['search_type' => 'search']], ['d', []]],
            self::inputs($sources, ['a', 'b', 'c', 'd'], $worse), 'one web search in each round of four');
    }

    public function test_a_maps_search_with_nothing_learned_runs_as_the_maps_rule_ran_it_and_learned_yield_sizes_it_too(): void
    {
        $sources = ['serp_lang' => 'fr', 'languages' => ['fr', 'ar'], 'serp_search_type' => 'maps'];
        $seeds = ['dentiste Casablanca', 'طبيب أسنان الدار البيضاء', 'dentiste Rabat', 'dentiste Fès'];
        $before = self::inputs($sources, $seeds, null);
        $this->assertSame($before, self::inputs($sources, $seeds, WebBeside::size('maps', [], 'head:dentist', 4)), 'the very inputs of the maps rule, in its order and shape');
        $worse = WebBeside::size('maps', self::learned(['serp:search' => [20, 400, 40, 22, 2], 'serp:maps' => [40, 200, 400, 380, 5]], 'head:dentist'), 'head:dentist', 4);
        $this->assertSame([
            ['dentiste Casablanca', ['search_type' => 'search']], ['dentiste Casablanca', ['search_type' => 'maps']],
            ['طبيب أسنان الدار البيضاء', ['lang' => 'ar', 'search_type' => 'maps']], ['dentiste Rabat', ['search_type' => 'maps']],
            ['dentiste Fès', ['search_type' => 'search']], ['dentiste Fès', ['search_type' => 'maps']],
        ], self::inputs($sources, $seeds, $worse), 'its maps searches keep the maps rule\'s shape (their ids), each web search beside one as sized, in the query\'s language');
    }

    /**
     * The share is sized again each pass from what was learned since, and a plan root missing from a pass's inputs is
     * pruned with the listings it found (Frontier::syncRoots): a web search an earlier pass ran keeps its place (its
     * listings stay the search's); one it only queued follows the share as sized now (nothing was paid for it).
     */
    public function test_a_web_search_an_earlier_pass_ran_keeps_its_place_when_the_share_is_sized_again(): void
    {
        $sources = ['serp_search_type' => 'maps'];
        $seeds = ['dentist Rabat', 'dentist Fes', 'dentist Tangier', 'dentist Agadir'];
        $f = new \App\Lib\Harvester\Frontier\Frontier('s');
        foreach (self::inputs($sources, $seeds, WebBeside::size('maps', [], 'head:dentist', 4)) as [$v, $p]) {
            $f->add(\App\Lib\Harvester\Frontier\Cursor::forInput(new DiscoveryInput('query', $v, $p)));
        }
        // Pass 1 ran the first two queries' web searches and found a listing under the first.
        $ran = [];
        foreach ($f->all() as $c) {
            if (($c->params['search_type'] ?? '') === 'search' && in_array($c->value, ['dentist Rabat', 'dentist Fes'], true)) { $c->pagesRead = 1; $ran[] = $c; }
        }
        $f->add(new \App\Lib\Harvester\Frontier\Cursor(\App\Lib\Harvester\Frontier\Cursor::LISTING, 'https://dir.test/rabat', 'dir.test', [], \App\Lib\Harvester\Frontier\Cursor::FROM_PLAN, $ran[0]->id()));
        // Pass 2 learned that web search gives far fewer right rows per credit: one web search a round.
        $worse = WebBeside::size('maps', self::learned(['serp:search' => [20, 400, 40, 22, 2], 'serp:maps' => [40, 200, 400, 380, 5]], 'head:dentist'), 'head:dentist', 4);
        $config = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'name', 'type' => 'string']], 'sources' => $sources]);
        $inputs = iterator_to_array((new SerpQueriesStrategy($worse))->inputs($config, Plan::fromArray(['seed_queries' => $seeds]), null), false);
        $kept = $worse->keepRan($inputs, $f);
        $web = static fn(array $ins): array => array_values(array_map(static fn(DiscoveryInput $i): string => $i->value,
            array_filter($ins, static fn(DiscoveryInput $i): bool => ($i->params['search_type'] ?? '') === 'search')));
        $this->assertSame(['dentist Rabat', 'dentist Agadir'], $web($inputs), 'sized again: one web search in each round of four');
        $this->assertSame(['dentist Rabat', 'dentist Agadir', 'dentist Fes'], $web($kept), 'plus the one pass 1 ran; not Tangier\'s, which it only queued');
        $f->syncRoots(array_map(static fn(DiscoveryInput $i) => \App\Lib\Harvester\Frontier\Cursor::forInput($i), $kept));
        $this->assertNotNull($f->get(\App\Lib\Harvester\Frontier\Cursor::idFor(\App\Lib\Harvester\Frontier\Cursor::LISTING, 'https://dir.test/rabat')), 'its listing stays the search\'s');
        $this->assertSame($inputs, WebBeside::size('search', [], null, 4)->keepRan($inputs, $f), 'inactive: as given');
    }

    public function test_a_type_whose_results_were_the_entities_own_pages_still_runs_beside_every_query(): void
    {
        // keep_search_types (EngineRunExecutor::passSources): web search gave this dataset's own pages before, so every query runs on the web, as sized or not.
        $sources = ['serp_search_type' => 'jobs', 'keep_search_types' => ['search']];
        $worse = WebBeside::size('jobs', self::learned(['serp:search' => [20, 400, 40, 22, 2], 'serp:jobs' => [40, 200, 100, 85, 5]]), 'head:job', 4);
        $this->assertSame([['a', ['search_type' => 'search']], ['a', []], ['b', []], ['b', ['search_type' => 'search']]], self::inputs($sources, ['a', 'b'], $worse));
        $this->assertSame([['a', []], ['a', ['search_type' => 'search']], ['b', []], ['b', ['search_type' => 'search']]], self::inputs($sources, ['a', 'b'], null), 'off: as before');
    }
}
