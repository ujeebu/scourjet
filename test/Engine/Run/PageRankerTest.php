<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Run\{ActionModel, PageRanker, PlanPriors, StepOutcome};
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use App\Lib\LocalModels\LocalModels;
use App\Test\Support\FakeModels;
use PHPUnit\Framework\TestCase;

/** A search's result pages read in the local reranker's order (the parked model_rank), against the order they were found. */
final class PageRankerTest extends TestCase
{
    protected function tearDown(): void
    {
        LocalModels::use(null);
    }

    private static function found(string $url, string $title, Cursor $search): Cursor
    {
        return new Cursor(Cursor::LISTING, $url, Cursor::hostOf($url), ['query' => $search->value, PageRanker::PARAM => $title . "\nsnippet"], Cursor::FROM_PLAN, $search->id());
    }

    /** The search run, then its three result pages in the order the model reads them. @return list<string> */
    private static function order(?PageRanker $ranker): array
    {
        $f = new Frontier();
        $search = Cursor::forInput(new \App\Lib\Harvester\Discovery\DiscoveryInput('query', 'yoga studios barcelona'));
        $f->add($search);
        $m = new ActionModel(new PlanPriors());
        $m->useRanker($ranker);
        [$c] = $m->next($f, static fn(): bool => true);
        $c->pagesRead++;
        $c->close(Cursor::EXHAUSTED);
        foreach ([['https://pizza.test/best', 'The 20 best pizzas in Barcelona'], ['https://retreats.test/spain', 'Yoga retreats in Spain'],
            ['https://guide.test/yoga', 'The 15 best yoga studios in Barcelona']] as [$u, $t]) { $f->add(self::found($u, $t, $search)); }
        $m->observe($c, $f, new StepOutcome(5.0, 0, 1, 0, true, true));
        $out = [];
        while (($next = $m->next($f, static fn(): bool => true)) !== null) {
            [$p] = $next;
            $p->pagesRead++;
            $p->close(Cursor::EXHAUSTED);
            $m->observe($p, $f, new StepOutcome(5.0, 0, 1, 0, true, true));
            $out[] = $p->host;
        }
        return $out;
    }

    public function test_without_the_ranker_pages_go_in_the_order_found(): void
    {
        $this->assertSame(['pizza.test', 'retreats.test', 'guide.test'], self::order(null));
    }

    public function test_with_the_ranker_the_pages_likeliest_to_hold_rows_go_first(): void
    {
        $models = (new FakeModels())->rerankWith(static fn(string $q, string $d): float => str_contains($d, 'yoga studios') ? 0.95 : (str_contains($d, 'Yoga') ? 0.4 : 0.02));
        $this->assertSame(['guide.test', 'retreats.test', 'pizza.test'], self::order(new PageRanker($models, 'Yoga studios in Barcelona')));
        $this->assertCount(1, $models->callsOf('rerank'), 'the new results scored in one call');
        [$query, $docs] = $models->callsOf('rerank')[0];
        $this->assertSame('Yoga studios in Barcelona', $query);
        $this->assertSame("The 20 best pizzas in Barcelona\nsnippet\nhttps://pizza.test/best", $docs[0]);
    }

    public function test_the_sidecar_down_leaves_the_order_found_and_says_so_once(): void
    {
        $models = (new FakeModels())->down('connection refused');
        LocalModels::use($models);
        $ranker = new PageRanker($models, 'Yoga studios in Barcelona');
        $this->assertSame(['pizza.test', 'retreats.test', 'guide.test'], self::order($ranker));
        $this->assertSame(["The local models did not answer (connection refused): Pages were read in their search's order, as without them"], $ranker->drainNotices());
        $this->assertSame([], $ranker->drainNotices());
    }

    public function test_a_score_weighs_its_search_rate_from_half_to_one_and_a_half(): void
    {
        $models = (new FakeModels())->rerankWith(static fn(): float => 1.0);
        $r = new PageRanker($models, 'q');
        $search = Cursor::forInput(new \App\Lib\Harvester\Discovery\DiscoveryInput('query', 'q'));
        $p = self::found('https://a.test/', 'A', $search);
        $this->assertSame(1.0, $r->factor($p), 'no score yet: as without it');
        $r->scoreNew([$p]);
        $this->assertSame(1.5, $r->factor($p));
        $bare = new Cursor(Cursor::LISTING, 'https://b.test/', 'b.test', ['query' => 'q'], Cursor::FROM_PLAN, $search->id());
        $r->scoreNew([$bare]);
        $this->assertNull($r->score($bare), 'a page with no result text is not asked about');
    }

    public function test_the_query_says_the_request_its_kind_and_its_place(): void
    {
        $this->assertSame("Where to practise yoga, with address\nEach row is: yoga studio\nPlace: Barcelona, Spain",
            PageRanker::query('Where to practise yoga, with address', ['entity_type' => 'yoga studio', 'serp_location' => 'Barcelona, Spain']));
        $this->assertSame('Yoga studios in Barcelona', PageRanker::query('Yoga studios in Barcelona', ['serp_location' => 'Barcelona']));
    }
}
