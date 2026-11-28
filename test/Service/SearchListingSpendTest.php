<?php
namespace App\Test\Service;

use App\Lib\Harvester\Domain\{Dataset, SearchState, WorkspaceContext};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, SearchListing};
use App\Lib\Harvester\Service\Spend\{SearchSpend, SpendPricing, SpendSummary};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * A list of searches reads what each spent only for the rows it keeps (Home's five of many), after sorting on the cheap
 * keys; the Searches page, which keeps every row, reads every one (Task 5b review 1).
 */
final class SearchListingSpendTest extends TestCase
{
    private string $dir;
    private RunService $svc;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_listing_spend_');
        $this->svc = RunServiceFactory::fileBacked($this->dir);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_listing_spend_');
    }

    /** A spend source that counts the searches it was asked about. */
    private function counting(): SearchSpend
    {
        return new class implements SearchSpend {
            /** @var list<string> */
            public array $asked = [];
            public function of(Dataset $ds, array $runs): SpendSummary
            {
                $this->asked[] = $ds->id;
                return SpendSummary::compute($ds, $runs, [], [], null, new SpendPricing(false, null));
            }
        };
    }

    public function test_only_the_rows_kept_have_their_spend_read(): void
    {
        $w = WorkspaceContext::default();
        $ids = [];
        for ($i = 0; $i < 8; $i++) {
            $ds = $this->svc->createCustomDataset($w, 'Search ' . $i, [['name' => 'name', 'type' => 'string', 'required' => true]]);
            // Each a day apart, the planning one (active) first whatever its age: the order is the cheap keys'.
            $s = SearchState::fresh([])->with(['status' => $i === 0 ? 'planning' : 'done']
                + ($i === 0 ? ['planner' => ['token' => 't', 'pid' => null, 'at' => \App\Lib\Clock::now(), 'stage' => 'choosing_sources', 'stage_at' => \App\Lib\Clock::now()]] : []));
            $this->svc->updateDataset($ds->id, ['search' => ['startedAt' => gmdate('c', 1_790_000_000 + $i * 86400)] + $s->toArray()]);
            $ids[$i] = $ds->id;
        }

        $spend = $this->counting();
        $kept = (new SearchListing($this->svc, $spend))->all($w, '', 5);
        $order = [$ids[0], $ids[7], $ids[6], $ids[5], $ids[4]];
        $this->assertSame($order, array_column($kept, 'id'), 'the active one, then the latest');
        $this->assertSame($order, $spend->asked, 'the spend of the five kept only, never of the other three');
        $this->assertSame(array_fill(0, 5, 'Nothing spent yet'), array_column($kept, 'spend'));

        $every = $this->counting();
        $all = (new SearchListing($this->svc, $every))->all($w);
        $this->assertCount(8, $all);
        $this->assertSame(array_column($all, 'id'), $every->asked, 'a list that keeps every row reads every spend');
        $this->assertSame($order, array_column(array_slice($all, 0, 5), 'id'), 'the same order, cut or not');

        $none = (new SearchListing($this->svc))->all($w, '', 5);
        $this->assertSame(array_fill(0, 5, ''), array_column($none, 'spend'), 'a list with no spend source says none');
    }
}
