<?php
namespace App\Test\Service\Usage;

use App\Lib\Account\{AiCredits, Balance};
use App\Lib\Harvester\Domain\{CostEntry, Dataset, Run, RunEvent, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCostRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory};
use App\Lib\Harvester\Service\Spend\{DatasetSpend, HeldDebits, ServiceCostLines, SpendCopy, SpendLedger, SpendPricing};
use App\Lib\Harvester\Service\Usage\SearchUsage;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * One search on the Usage page (SearchUsage): its row of "Where your credits went" and its share of the page's totals,
 * from its cost lines and the one spend truth, in both editions. Hosted is a Trial account at $0.001 a credit with a
 * 50% AI margin, so one AI credit is $0.0005. Every figure is worked out by hand.
 *
 * The search: run 1 older than the cost ledger (no line: its summary's 570 page credits and $0.42 of AI); run 2 with its
 * lines (300 + 20 page credits, $0.12035 of AI, the planning's $0.0503 charged with it), stopped at its credit limit; a
 * steering note outside runs ($0.00425); run 3 going on.
 */
final class SearchUsageTest extends TestCase
{
    private string $dir;
    private RunService $svc;
    private Dataset $ds;
    /** @var list<Run> */
    private array $runs;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_search_usage_');
        $this->svc = RunServiceFactory::fileBacked($this->dir);
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Bakeries in Porto', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $s = SearchState::fresh([])->with(['status' => 'running', 'passes' => 2]);
        $this->svc->updateDataset($ds->id, ['search' => $s->toArray(), 'stats' => ['rows' => 7, 'avgQuality' => 0, 'credits' => 0]]);
        $runs = new FileRunRepository($this->dir . '/runs');
        $run = function (string $id, int $cycle, RunStatus $status, array $summary, ?string $halt) use ($ds, $s, $runs): Run {
            $r = new Run($id, $ds->id, 'plan', $cycle, $status, '2026-11-0' . $cycle . 'T10:00:00Z', $status === RunStatus::Running ? null : '2026-11-0' . $cycle . 'T10:05:00Z',
                ['search_id' => $s->id] + $summary, $halt);
            $runs->save($r);
            return $r;
        };
        $run('older', 1, RunStatus::Complete, ['credits' => 570.0, 'llmUsd' => 0.42], 'complete');
        $run('lined', 2, RunStatus::Halted, ['credits' => 320.0, 'llmUsd' => 0.17065], 'max_credits');
        $run('live', 3, RunStatus::Running, [], null);
        $costs = new FileCostRepository($this->dir . '/cost');
        $at = gmdate('Y-m') . '-02T10:01:00Z';   // this UTC month
        foreach ([['lined', 'ujeebu', 'discover:progress', 300.0], ['lined', 'ujeebu', 'search:progress', 20.0], ['lined', 'LLM', 'llm:tokens', 120.35],
            ['lined', 'LLM', 'llm:planning', 50.3], ['', 'LLM', 'llm:assist:steer', 4.25]] as $k => [$runId, $provider, $op, $credits]) {
            $costs->record(new CostEntry(($runId === '' ? 'ai_s' : 'l') . $k, $ds->id, $runId, $provider, $op, $credits, $at));
        }
        $this->ds = $this->svc->getDataset($ds->id);
        $this->runs = $this->svc->runs($ds->id);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_search_usage_');
    }

    private function pricing(bool $hosted): SpendPricing
    {
        return new SpendPricing($hosted, $hosted ? new Balance(100000, 'Trial', pricePerCreditUsd: 0.001, aiMargin: 0.5) : null);
    }

    /** The search on Usage, its spend the command center's (SpendRoot's DatasetSpend: the live run followed from its events). */
    private function usage(bool $hosted): SearchUsage
    {
        $held = new class implements HeldDebits { public function held(): array { return []; } };
        $ledger = new SpendLedger(new ServiceCostLines($this->svc), $held);
        $ds = $this->svc->getDataset($this->ds->id);
        $runs = $this->svc->runs($ds->id);
        $summary = (new DatasetSpend($this->svc, $ledger, $this->pricing($hosted)))->of($ds, $runs);
        return SearchUsage::of($ds, $this->svc->cost('dataset', $ds->id), $runs, 4, $summary, $ledger, $this->pricing($hosted),
            static fn(float $usd): ?int => AiCredits::credits($usd, 0.001, 0.5), strtotime(gmdate('Y-m') . '-15T00:00:00Z'));
    }

    /** The command center's header of the search, as its page says it. */
    private function header(bool $hosted): string
    {
        $ds = $this->svc->getDataset($this->ds->id);
        $held = new class implements HeldDebits { public function held(): array { return []; } };
        return SpendCopy::header((new DatasetSpend($this->svc, new SpendLedger(new ServiceCostLines($this->svc), $held), $this->pricing($hosted)))->of($ds, $this->svc->runs($ds->id)));
    }

    /** Run 3 going on has read 5 page credits and $0.03 of AI so far (its events; no line yet), and a new plan's $0.02 of AI waits. */
    private function liveAndPlanning(): void
    {
        $events = new FileRunEventRepository($this->dir . '/events');
        $events->append(new RunEvent('e1', 'live', $events->nextSeq('live'), gmdate('Y-m-d\TH:i:s\Z'), RunStage::Discover, 'progress', 'Reading a page', 5.0,
            ['credits_total' => 5.0, 'llm_usd' => 0.03]));
        $sid = (string) $this->svc->getDataset($this->ds->id)->search['id'];
        $this->svc->patchDataset($this->ds->id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['planning' => ['usd' => 0.02, 'search' => $sid]])]);
    }

    public function test_hosted_its_row_and_its_share_of_the_totals(): void
    {
        $u = $this->usage(true);
        // Its lines: 320 page credits; the AI priced line by line as each is debited: the planning $0.0503 is 101 (100.6), the
        // passes' $0.12035 is 241 (240.7), the note $0.00425 is 9 (8.5). Run 1, from its summary as its block says it:
        // 570 + ceil(0.42 / 0.0005) = 570 + 840 = 1,410. In all 320 + 101 + 241 + 9 + 1,410 = 2,081 (the AI as one sum would be 350, not 351).
        $this->assertSame([['label' => 'Earlier runs, no breakdown', 'credits' => 1410.0], ['label' => 'Reading pages', 'credits' => 300.0], ['label' => 'AI', 'credits' => 241.0],
            ['label' => 'Planning', 'credits' => 101.0], ['label' => 'Web searches', 'credits' => 20.0], ['label' => 'Assistant: steering note, 2 ' . gmdate('M Y'), 'credits' => 9.0]],
            $u->entry['lines'], 'largest first');
        $this->assertSame(2081, $u->entry['shown']);
        $this->assertSame(2081, $u->hostedCredits);
        $this->assertSame(array_sum(array_column($u->entry['lines'], 'credits')), (float) $u->entry['shown'], 'the steps add up');
        $this->assertEqualsWithDelta(890.0, $u->dataCredits, 1e-9, 'its data credits: 320 of its lines and 570 of run 1');
        $this->assertEqualsWithDelta(0.5949, $u->aiUsd, 1e-9, '$0.1749 of its lines and $0.42 of run 1');
        $this->assertSame(['ujeebu' => 320.0], $u->providers, 'hosted: no LLM, no earlier runs (the page says "By kind" from the totals)');
        $this->assertSame(['id' => $this->ds->id, 'name' => 'Bakeries in Porto', 'used' => 890.0, 'llm' => 0.5949],
            ['id' => $u->entry['id'], 'name' => $u->entry['name'], 'used' => $u->entry['used'], 'llm' => round($u->entry['llm'], 6)]);
        // This month: its lines, the AI as credits at the account's rate (the stand-in balance of no account: credits only).
        $this->assertSame(320, (int) $u->entry['monthly']);
        // Its cost a row over the 4 kept, as its Done strip says it: the command center's 2,081 / 4 = 520.25.
        $this->assertSame('520 credits a row, about $0.52', $u->entry['perRow']);
        $this->assertSame(['run' => 3, 'complete' => 1, 'live' => 1, 'limit' => 1], $u->runCounts);
        $this->assertSame(7, $u->rows);
        $this->assertCount(5, $u->lines, 'its lines for the page\'s lists');
        $this->assertSame(['Bakeries in Porto'], array_values(array_unique(array_column($u->lines, 'datasetName'))));
    }

    public function test_self_hosted_its_row_and_its_share_of_the_totals(): void
    {
        $u = $this->usage(false);
        // Credits: the data providers' (320 of its lines and 570 of run 1); the AI in dollars ($0.1749 of its lines and $0.42
        // of run 1), the steering note on a line of its own in dollars.
        $this->assertSame([['label' => 'Earlier runs, no breakdown', 'credits' => 570.0], ['label' => 'Reading pages', 'credits' => 300.0],
            ['label' => 'Web searches', 'credits' => 20.0], ['label' => 'Assistant: steering note, 2 ' . gmdate('M Y'), 'credits' => 0.0, 'usd' => 0.00425]],
            $u->entry['lines']);
        $this->assertSame(890, $u->entry['shown']);
        $this->assertSame(0, $u->hostedCredits);
        $this->assertEqualsWithDelta(890.0, $u->dataCredits, 1e-9);
        $this->assertEqualsWithDelta(0.5949, $u->aiUsd, 1e-9);
        $this->assertEqualsWithDelta(0.5949, $u->entry['llm'], 1e-9);
        $this->assertSame(['ujeebu' => 320.0], $u->providers, 'a provider is a provider: the earlier runs are no breakdown, said apart');
        $this->assertEqualsWithDelta(570.0, $u->unattributed, 1e-9, 'run 1\'s credits, no provider named');
        $this->assertSame(320, (int) $u->entry['monthly'], 'self-hosted: the data providers\' credits of this UTC month');
        $this->assertSame('223 credits a row', $u->entry['perRow'], '890 / 4 = 222.5');
    }

    /**
     * Usage's search total is the command center's (Task 5c item 7): a run going on counts what it spent so far (its
     * events), and the planning not charged yet as the header counts it; Usage keeps its own lines, and they add up to it.
     */
    public function test_hosted_a_live_run_and_the_planning_not_charged_yet_as_the_header_says(): void
    {
        $this->liveAndPlanning();
        $u = $this->usage(true);
        // Run 3 so far: 5 + ceil(0.03 / 0.0005) = 5 + 60 = 65; the search 2,081 + 65 = 2,146, $2.146. The planning's
        // $0.02 (40 credits) is charged with run 3: kept apart, as the header keeps it.
        $this->assertSame('Spent 2,146 credits so far, about $2.15. Planning AI: about 40 credits, charged with run 3', $this->header(true));
        $this->assertSame(2146, $u->entry['shown']);
        $this->assertSame(2146, $u->hostedCredits);
        $this->assertSame(['label' => 'Run 3 so far, no breakdown yet', 'credits' => 65.0], $u->entry['lines'][4]);
        $this->assertSame(['label' => 'Planning for run 3', 'credits' => 0.0, 'note' => 'not charged yet'], array_slice($u->entry['lines'], -1)[0]);
        $this->assertSame((float) $u->entry['shown'], array_sum(array_column($u->entry['lines'], 'credits')), 'its lines add up to it');
    }

    public function test_self_hosted_a_live_run_and_the_planning_not_charged_yet_as_the_header_says(): void
    {
        $this->liveAndPlanning();
        $u = $this->usage(false);
        // 890 + 5 page credits; $0.5949 + $0.03 + the planning's $0.02 = $0.6449 of AI (the person's key paid the planning).
        $this->assertSame('Spent 895 credits and $0.64 of AI so far', $this->header(false));
        $this->assertSame(895, $u->entry['shown']);
        $this->assertEqualsWithDelta(0.6449, $u->entry['llm'], 1e-9);
        $this->assertEqualsWithDelta(0.6449, $u->aiUsd, 1e-9);
        $this->assertEqualsWithDelta(895.0, $u->dataCredits, 1e-9);
        $this->assertSame([['label' => 'Earlier runs, no breakdown', 'credits' => 570.0], ['label' => 'Reading pages', 'credits' => 300.0],
            ['label' => 'Web searches', 'credits' => 20.0], ['label' => 'Run 3 so far, no breakdown yet', 'credits' => 5.0, 'usd' => 0.03],
            ['label' => 'Assistant: steering note, 2 ' . gmdate('M Y'), 'credits' => 0.0, 'usd' => 0.00425], ['label' => 'Planning for run 3', 'credits' => 0.0, 'usd' => 0.02]],
            array_map(static fn(array $l): array => isset($l['usd']) ? array_replace($l, ['usd' => round($l['usd'], 6)]) : $l, $u->entry['lines']));
        $this->assertSame(['ujeebu' => 320.0], $u->providers);
        $this->assertEqualsWithDelta(575.0, $u->unattributed, 1e-9, 'run 1 and run 3 so far: no provider named');
    }
}
