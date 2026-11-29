<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanStatus, PlanVersion, Run, SearchState, WorkspaceContext};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{EngineRunExecutor, FirstLook, RunDispatcher, RunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Understanding\Assignment;
use App\Test\Support\{CommittedSwitches, TestDir};
use PHPUnit\Framework\TestCase;

/**
 * A first look (spec 2026-11-29-plan-clarity-design.md, part 2; Service\FirstLook): when the request's reading is not sure, the
 * search's first pass is a small one taken before its plan card waits for Proceed; its rows are the search's, marked as the
 * look's; Proceed goes on from where it stopped, keeping its rows and reading nothing twice; Skip the look lets the run go on
 * without waiting; a cut look row steers the next pass as any cut does. Off by default. Fakes only: no engine, no AI, no network.
 */
final class FirstLookTest extends TestCase
{
    use CommittedSwitches;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_firstlook_');
        $this->clearSwitches();
        // The row-kind net asks the AI at each pass end: these fakes have none, and the look is no kind check.
        putenv(Parked::OFF_ENV . '=kind_net');
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        TestDir::remove($this->dir, 'sj_firstlook_');
    }

    // ── The rule ────────────────────────────────────────────────────────────

    public function test_the_rule_takes_a_look_only_when_the_reading_is_not_sure_and_the_account_covers_it(): void
    {
        $covered = static fn(): bool => true;
        $never = function (): bool { $this->fail('the balance is asked only when a look would be taken'); };
        $read = static fn(array $a): Assignment => Assignment::fromArray(['kind' => 'web data tool'] + $a);
        $high = ['about' => 'counts', 'label' => 'Scope', 'chose' => 'All web data tools', 'alternatives' => ['Only table builders'], 'impact' => 'high', 'question' => 'Which tools?'];

        $this->assertSame(FirstLook::OFF, FirstLook::decide(false, true, $read(['confidence' => 'low']), false, $never), 'the switch off: never');
        $this->assertSame(FirstLook::OFF, FirstLook::decide(true, false, $read(['confidence' => 'low']), false, $never), 'a search that ran before: never');
        $this->assertSame(FirstLook::OFF, FirstLook::decide(true, true, $read(['confidence' => 'low']), true, $never), 'its look skipped before: never');
        $this->assertSame(FirstLook::SURE, FirstLook::decide(true, true, null, false, $never), 'no reading: planned as always');
        $this->assertSame(FirstLook::SURE, FirstLook::decide(true, true, $read(['confidence' => 'high']), false, $never), 'a sure reading');
        $this->assertSame(FirstLook::SURE, FirstLook::decide(true, true, $read(['confidence' => 'high', 'assumptions' => [['impact' => 'low'] + $high]]), false, $never),
            'a sure reading whose guesses are of low impact');
        $this->assertSame(FirstLook::SURE, FirstLook::decide(true, true, $read(['confidence' => 'high', 'assumptions' => [['by' => 'person'] + $high]]), false, $never),
            'a high-impact choice the person made');
        $this->assertSame(FirstLook::LOOK, FirstLook::decide(true, true, $read(['confidence' => 'medium']), false, $covered), 'medium');
        $this->assertSame(FirstLook::LOOK, FirstLook::decide(true, true, $read(['confidence' => 'low']), false, $covered), 'low');
        $this->assertSame(FirstLook::LOOK, FirstLook::decide(true, true, $read(['confidence' => 'high', 'assumptions' => [$high]]), false, $covered),
            'a sure reading with a high-impact guess the person did not answer');
        $this->assertSame(FirstLook::FUNDS, FirstLook::decide(true, true, $read(['confidence' => 'medium']), false, static fn(): bool => false), 'the account cannot cover it');
    }

    public function test_the_look_is_at_most_ten_rows_a_hundred_credits_and_ninety_seconds(): void
    {
        $this->assertSame(['target_rows' => 10, 'max_credits' => 100, 'max_seconds' => 90], FirstLook::passBudget([]));
        $this->assertSame(['target_rows' => 10, 'max_credits' => 100, 'max_seconds' => 90, 'max_iterations' => 6],
            FirstLook::passBudget(['target_rows' => 200, 'max_credits' => 3000, 'max_seconds' => 1200, 'max_iterations' => 6]), 'capped; the rest as it was');
        $this->assertSame(['target_rows' => 4, 'max_credits' => 60, 'max_seconds' => 30], FirstLook::passBudget(['target_rows' => 4, 'max_credits' => 60, 'max_seconds' => 30]),
            'a budget already tighter keeps its own');

        [$svc, $id] = $this->search('medium');
        $looking = SearchState::fresh(['max_rows' => 200])->with(['status' => 'running', 'sample' => ['state' => FirstLook::RUNNING]]);
        $budget = static fn(SearchState $s, bool $fill = false): array => array_intersect_key(EngineRunExecutor::passBudget(
            $svc->getDataset($id)->with(['search' => $s->toArray()]), $fill), ['target_rows' => 0, 'max_credits' => 0, 'max_seconds' => 0]);
        $this->assertEquals(['max_credits' => 100, 'max_seconds' => 90, 'target_rows' => 10], $budget($looking), 'the look\'s pass');
        $skipped = $budget($looking->with(['sample' => ['state' => FirstLook::SKIPPED]]));
        $this->assertSame([1200, 200], [$skipped['max_seconds'], $skipped['target_rows']], 'skipped before it started: a pass of the run');
        $this->assertNotSame(100, $skipped['max_credits'] ?? null);
        $this->assertSame(1200, $budget($looking, true)['max_seconds'], 'a fill-only pass is never the look');
        $this->assertSame(200, $budget($looking->with(['passes' => 1]))['target_rows'], 'only the search\'s first pass');
    }

    // ── The look, Proceed, steering ─────────────────────────────────────────

    public function test_an_unsure_search_looks_first_then_its_card_waits_with_the_rows_and_proceed_goes_on_from_there(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        $dispatched = new \ArrayObject();
        [$svc, $id] = $this->search('medium', $this->executor(12, $passes), null, $this->queue($dispatched));
        $svc->searchLoop()->begin($id, [], false, true);
        $this->assertSame([], $passes);
        $this->assertCount(1, $dispatched, 'planning ended: the look starts, the card does not wait yet');
        $svc->executeRun($dispatched[0]);

        $this->assertCount(1, $passes, 'the look ran before the card waits');
        $this->assertEquals(['target_rows' => 10, 'max_credits' => 100, 'max_seconds' => 90], $passes[0]['budget'], 'with the look\'s limits');
        $s = $this->state($svc, $id);
        $this->assertSame('waiting', $s->status, 'the plan card waits for Proceed');
        $this->assertTrue((bool) ($s->pending['review'] ?? false));
        $this->assertSame('Pass 2', $s->pending['step'], 'its estimate is the run\'s from here');
        $run = $svc->runs($id)[0];
        $this->assertSame(['state' => FirstLook::SHOWN, 'run' => $run->id, 'looks' => [$run->id]], $s->sample);
        $this->assertTrue(FirstLook::isPass($run), 'its pass says it is the look');
        $rows = $svc->rows($id, ['includeCut' => true]);
        $this->assertCount(12, $rows, 'its rows are the search\'s rows');
        $this->assertSame([$run->id], array_values(array_unique(array_map([FirstLook::class, 'runOf'], $rows))), 'each marked as the look\'s in its notes');
        $this->assertSame($run->id, FirstLook::shownRun($s));

        $svc->searchLoop()->approve($id);
        $this->assertCount(2, $dispatched, 'Proceed starts the next pass');
        $svc->executeRun($dispatched[1]);
        $this->assertCount(2, $passes);
        $this->assertSame($passes[0]['search'], $passes[1]['search'], 'in the same search session');
        $this->assertSame($passes[0]['epoch'], $passes[1]['epoch'], 'its frontier carried over, not started again: nothing is read twice');
        $this->assertSame(200 - 12, $passes[1]['budget']['target_rows'], 'the look\'s rows are the run\'s first: the row target counts them');
        $this->assertSame(1200, $passes[1]['budget']['max_seconds'], 'with the run\'s own limits');
        $this->assertNotSame(100, $passes[1]['budget']['max_credits'] ?? null);
        $after = $svc->rows($id, ['includeCut' => true]);
        $this->assertCount(24, $after, 'the look\'s rows stay');
        $this->assertCount(12, array_filter($after, static fn(DatasetRow $r): bool => FirstLook::runOf($r) === $run->id), 'and only they are the look\'s');
        $this->assertFalse(FirstLook::isPass($svc->runs($id)[0]), 'the next pass is no look');
    }

    public function test_a_cut_look_row_steers_the_next_pass_as_a_cut_does(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        $llm = (new FakeLlm())->pushExtract(['guidance' => 'no scraping libraries', 'exclude_rules' => [['field' => 'name', 'contains' => 'Scrapy']],
            'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        [$svc, $id] = $this->search('low', $this->executor(3, $passes), $llm);
        $svc->searchLoop()->begin($id, [], false, true);
        $row = $svc->rows($id)[0];
        $svc->markRowsWithBefore($id, [$row->id], 'cut', [$row->id => 'A scraping library, not a table builder'], [$row->id => 'wrong_entity'], 'local');
        $this->assertSame([], $llm->calls, 'a cut is saved at once, read when the next pass starts');

        $svc->searchLoop()->approve($id);
        $this->assertCount(1, $llm->calls, 'Proceed\'s pass read the marks');
        $this->assertStringContainsString('A scraping library, not a table builder', json_encode($llm->calls[0]), 'with the reason given');
        $this->assertSame('no scraping libraries', $svc->steeringProfile($id)?->guidance, 'and the search is steered by it');
    }

    public function test_skip_the_look_lets_the_run_go_on_without_waiting(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        $dispatched = new \ArrayObject();
        [$svc, $id] = $this->search('medium', $this->executor(4, $passes), null, $this->queue($dispatched));
        $s = $svc->searchLoop()->begin($id, [], false, true);
        $this->assertTrue(FirstLook::running($s), 'the look waits for its worker');
        $this->assertCount(1, $dispatched);

        $s = $svc->searchLoop()->skipLook($id);
        $this->assertSame('running', $s->status);
        $this->assertSame(['state' => FirstLook::SKIPPED], $s->sample);
        $this->assertTrue((bool) ($svc->getDataset($id)->stats[FirstLook::SKIPPED_KEY] ?? false), 'the search takes no look again');

        $svc->executeRun($dispatched[0]);
        $this->assertSame(200, $passes[0]['budget']['target_rows'], 'skipped before it started: the run\'s own pass');
        $this->assertSame([null], array_values(array_unique(array_map([FirstLook::class, 'runOf'], $svc->rows($id)))), 'its rows are no look\'s');
        $this->assertSame('running', $this->state($svc, $id)->status, 'it went on: no card waits');
        $this->assertCount(2, $dispatched, 'the next pass was started');
    }

    public function test_skip_while_the_look_runs_goes_on_after_it_and_once_its_card_waits_skip_is_proceed(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        $dispatched = new \ArrayObject();
        $svcRef = null;
        $skip = static function () use (&$svcRef, &$id): void { $svcRef->searchLoop()->skipLook($id); };
        [$svc, $id] = $this->search('medium', $this->executor(4, $passes, $skip), null, $this->queue($dispatched));
        $svcRef = $svc;
        $svc->searchLoop()->begin($id, [], false, true);
        $svc->executeRun($dispatched[0]);   // the person skips while it runs
        $this->assertEquals(['target_rows' => 10, 'max_credits' => 100, 'max_seconds' => 90], $passes[0]['budget'], 'the pass had started as the look');
        $this->assertSame('running', $this->state($svc, $id)->status, 'it ends and the run goes on, no card waits');
        $this->assertCount(2, $dispatched);

        // Another search whose look ended: its card waits, and Skip is Proceed.
        $passes2 = [];
        [$svc2, $id2] = $this->search('medium', $this->executor(4, $passes2));
        $svc2->searchLoop()->begin($id2, [], false, true);
        $this->assertSame('waiting', $this->state($svc2, $id2)->status);
        $svc2->searchLoop()->skipLook($id2);
        $this->assertGreaterThan(1, count($passes2), 'the run went on (inline here: pass after pass)');
        $this->assertSame(200 - 4, $passes2[1]['budget']['target_rows'], 'as Proceed: the run\'s own pass, the look\'s rows its first');
    }

    public function test_pausing_during_the_look_ends_it_and_resume_goes_on_as_the_run(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        $dispatched = new \ArrayObject();
        [$svc, $id] = $this->search('medium', $this->executor(4, $passes), null, $this->queue($dispatched));
        $svc->searchLoop()->begin($id, [], false, true);
        $s = $svc->searchLoop()->pause($id);
        $this->assertSame('paused', $s->status);
        $this->assertSame(FirstLook::SKIPPED, $s->sample['state']);
        $svc->searchLoop()->resume($id);
        $this->assertFalse(FirstLook::running($this->state($svc, $id)), 'no look any more');
        $svc->executeRun($dispatched[count($dispatched) - 1]);
        $this->assertSame(200, end($passes)['budget']['target_rows'], 'the pass Resume started is one of the run, never a look');
    }

    public function test_a_look_its_search_left_before_its_pass_ran_is_over_and_the_next_pass_is_the_runs(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        $dispatched = new \ArrayObject();
        [$svc, $id] = $this->search('medium', $this->executor(4, $passes), null, $this->queue($dispatched));
        $svc->searchLoop()->begin($id, [], false, true);
        $svc->searchLoop()->stop($id);
        $s = $this->state($svc, $id);
        $this->assertSame(['done', ['state' => FirstLook::SKIPPED]], [$s->status, $s->sample]);
        $s = $svc->searchLoop()->findMore($id);
        $this->assertNull($s->sample, 'Find more is a new run: no look');
    }

    // ── No look ─────────────────────────────────────────────────────────────

    public function test_a_sure_reading_waits_on_its_card_at_once_with_no_look(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        [$svc, $id] = $this->search('high', $this->executor(5, $passes));
        $s = $svc->searchLoop()->begin($id, [], false, true);
        $this->assertSame([], $passes, 'nothing ran');
        $this->assertSame('waiting', $s->status);
        $this->assertSame('Pass 1', $s->pending['step']);
        $this->assertNull($s->sample);
    }

    public function test_an_account_that_cannot_cover_the_look_waits_on_its_card_saying_so(): void
    {
        putenv(Parked::ENV . '=' . FirstLook::SWITCH);
        $passes = [];
        [$svc, $id] = $this->search('low', $this->executor(5, $passes), null, null, static function (string $dir): void {
            // The provider's balance as the Credits page last read it: 40 credits left.
            (new \App\Lib\Settings\SettingsStore($dir))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
            mkdir($dir . '/cache');
            file_put_contents($dir . '/cache/credits-default.json', json_encode(['plan' => 'x', 'used' => 960, 'quota' => 1000, 'remaining' => 40]));
        });
        $s = $svc->searchLoop()->begin($id, [], false, true);
        $this->assertSame([], $passes, 'no look: 40 credits left, it takes up to 100');
        $this->assertSame('waiting', $s->status);
        $this->assertSame(['state' => FirstLook::NONE, 'why' => FirstLook::FUNDS], $s->sample);
        $this->assertSame('No first look: the credits left do not cover its 100 credits.', FirstLook::noneSaid(FirstLook::FUNDS));
    }

    public function test_off_by_default_an_unsure_search_plans_and_waits_as_before(): void
    {
        $this->assertFalse(Parked::switches()[FirstLook::SWITCH]['on'], 'parked: off as committed');
        $this->assertFalse(FirstLook::on());
        $passes = [];
        [$svc, $id] = $this->search('low', $this->executor(5, $passes));
        $s = $svc->searchLoop()->begin($id, [], false, true);
        $this->assertSame([], $passes, 'no look');
        $this->assertSame('waiting', $s->status);
        $this->assertSame(['step', 'review', 'crosses'], array_slice(array_keys($s->pending), 0, 3));
        $this->assertNull($s->sample);
        $this->assertArrayNotHasKey('sample', $s->toArray(), 'nothing of it is kept');
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * A search planned and approved, its reading of $confidence ("tools similar to ScourJet and Exa"), up to 200 rows, in a
     * storage of its own ($storage prepares it).
     * @return array{RunService, string}
     */
    private function search(string $confidence, ?RunExecutor $exec = null, ?FakeLlm $llm = null, ?RunDispatcher $dispatcher = null, ?\Closure $storage = null): array
    {
        $dir = $this->dir . '/' . bin2hex(random_bytes(4));
        mkdir($dir);
        if ($storage !== null) { $storage($dir); }
        $svc = RunServiceFactory::fileBacked($dir, $llm, $exec, $dispatcher ?? false, new FileCancellationStore($dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Tools similar to ScourJet and Exa', [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'website', 'type' => 'string']]);
        $svc->patchDataset($ds->id, static fn(Dataset $d): array => ['budget' => array_replace($d->budget, ['max_rows' => 200]),
            'sources' => $d->sources + ['understanding' => ['kind' => 'web data collection tool', 'criteria' => 'collects web data and returns structured rows',
                'relation' => 'similar to', 'subject' => 'ScourJet and Exa', 'confidence' => $confidence]]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['tools like Exa websets', 'web data to table tools']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    /**
     * Each pass writes $rows new rows and records its engine budget (EngineRunExecutor::passBudget), its search session and its
     * frontier's epoch in $passes; $during runs inside the pass (the person acting while it runs).
     */
    private function executor(int $rows, array &$passes, ?\Closure $during = null): RunExecutor
    {
        return new class($rows, $passes, $during, $this) implements RunExecutor {
            private array $passes;
            public function __construct(private int $rows, array &$passes, private ?\Closure $during, private FirstLookTest $t) { $this->passes = &$passes; }
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $n = count($this->passes) + 1;
                $this->passes[] = ['budget' => array_intersect_key(EngineRunExecutor::passBudget($d), ['target_rows' => 0, 'max_credits' => 0, 'max_seconds' => 0]),
                    'search' => (string) ($d->search['id'] ?? ''), 'epoch' => $this->t->epochOf($d)];
                if ($this->during !== null) { ($this->during)(); }
                $tools = ['Apify', 'Zyte', 'Firecrawl', 'Scrapy', 'Bright Data', 'Diffbot', 'Octoparse', 'ParseHub', 'Import.io', 'Browse AI', 'Exa', 'Kadoa'];
                for ($i = 0; $i < $this->rows; $i++) {
                    $name = ($tools[$i] ?? 'Tool ' . $i) . ' ' . $n;
                    $onRow(['name' => $name, 'website' => strtolower(str_replace([' ', '.'], '', $name)) . '.example'], ['url' => 'https://list' . $n . '.example/' . $i]);
                }
                return ['credits' => 0.0, 'stopReason' => 'complete'];
            }
        };
    }

    /** The frontier's epoch the pass reads (FrontierService: a new search starts it again, with a new epoch). */
    public function epochOf(Dataset $d): string
    {
        $files = glob($this->dir . '/*/frontier/' . $d->id . '.json') ?: [];
        return $files === [] ? '' : (string) (json_decode((string) file_get_contents($files[0]), true)['epoch'] ?? '');
    }

    /** A dispatcher that leaves each pass queued, its run id kept in $runs. */
    private function queue(\ArrayObject $runs): RunDispatcher
    {
        return new class($runs) implements RunDispatcher {
            public function __construct(private \ArrayObject $runs) {}
            public function dispatch(string $runId): void { $this->runs->append($runId); }
        };
    }

    private function state(RunService $svc, string $id): SearchState
    {
        return SearchState::fromArray($svc->getDataset($id)->search);
    }
}
