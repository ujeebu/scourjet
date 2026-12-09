<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{WorkspaceContext, Dataset, PlanVersion, PlanStatus, RunStatus, RunStage, SearchState};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunExecutor, RunDispatcher, SearchLoop, EngineRunExecutor};
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\{JobConfig, Plan, RunSummary, Row};
use App\Lib\Harvester\Store\RowSink;
use PHPUnit\Framework\TestCase;

final class SearchLoopTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_loop_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    /**
     * Fake executor: $fn($call, $onEvent, $onRow) runs per pass; $calls counts startRun → executeRun.
     */
    private function executor(callable $fn): RunExecutor
    {
        return new class($fn) implements RunExecutor {
            public int $calls = 0;
            /** @var callable */
            private $fn;
            public function __construct(callable $fn) { $this->fn = $fn; }
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $this->calls++;
                return ($this->fn)($this->calls, $onEvent, $onRow) ?? [];
            }
        };
    }

    /** A pass yielding $rows unique rows and $credits credits, optional stopReason. */
    private function passes(int $rows, float $credits, string $stop = 'complete'): callable
    {
        return function (int $call, callable $onEvent, callable $onRow) use ($rows, $credits, $stop): array {
            $onEvent(RunStage::Search, 'progress', 'searching', $credits, []);
            for ($i = 0; $i < $rows; $i++) {
                $onRow(['name' => "R{$call}-{$i}"], ['url' => "https://h{$call}.example/{$i}"]);
            }
            return ['credits' => 0.0, 'stopReason' => $stop];
        };
    }

    /** @return array{RunService, string} */
    private function ready(RunExecutor $exec, $dispatcher = false): array
    {
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, $dispatcher, new FileCancellationStore($this->dir . '/cancel'));
        $ds  = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $plans = new FilePlanVersionRepository($this->dir . '/plans');
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        $plans->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    private function loop(RunService $svc): SearchLoop
    {
        $loop = $svc->searchLoop();
        $this->assertInstanceOf(SearchLoop::class, $loop);
        return $loop;
    }

    private function state(RunService $svc, string $id): SearchState
    {
        return SearchState::fromArray($svc->getDataset($id)->search);
    }

    private function recordingDispatcher(): RunDispatcher
    {
        return new class implements RunDispatcher {
            public array $dispatched = [];
            public function dispatch(string $runId): void { $this->dispatched[] = $runId; }
        };
    }

    public function test_begin_starts_first_pass_tagged_with_search_id(): void
    {
        $dispatcher = $this->recordingDispatcher();
        [$svc, $id] = $this->ready($this->executor($this->passes(3, 10.0)), $dispatcher);

        $state = $this->loop($svc)->begin($id);

        $this->assertSame('running', $state->status);
        $runs = $svc->runs($id);
        $this->assertCount(1, $runs);
        $this->assertSame($state->id, $runs[0]->summary['search_id']);
        $this->assertSame(RunStatus::Queued, $runs[0]->status);
        $this->assertSame([$runs[0]->id], $dispatcher->dispatched);
        $this->assertSame($state->toArray(), $this->state($svc, $id)->toArray());
    }

    public function test_begin_requires_an_approved_plan(): void
    {
        $svc = RunServiceFactory::fileBacked($this->dir, null, $this->executor($this->passes(1, 1.0)), false);
        $ds  = $svc->createCustomDataset(WorkspaceContext::default(), 'x', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $this->expectException(\RuntimeException::class);
        $this->loop($svc)->begin($ds->id);
    }

    public function test_continues_to_next_pass_when_under_all_limits(): void
    {
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);

        $state = $this->loop($svc)->begin($id, ['max_passes' => 3]);

        $this->assertSame(3, $exec->calls);
        $this->assertSame('done', $state->status);
        $this->assertSame('max_passes', $state->stopReason);
        $this->assertSame(3, $state->passes);
        $this->assertSame(9, $state->rows);
        $this->assertEqualsWithDelta(30.0, $state->credits, 0.001);
        $this->assertSame($state->toArray(), $this->state($svc, $id)->toArray());
        foreach ($svc->runs($id) as $r) {
            $this->assertSame($state->id, $r->summary['search_id']);
        }
    }

    public function test_waits_before_crossing_credit_threshold(): void
    {
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);

        $state = $this->loop($svc)->begin($id, ['ask_credits' => 25]);

        $this->assertSame(2, $exec->calls);
        $this->assertSame('waiting', $state->status);
        $this->assertSame('credits', $state->pending['crosses']);
        $this->assertSame(10.0, $state->pending['est_credits']);
        $this->assertSame('Pass 3', $state->pending['step']);
        $this->assertSame('waiting', $this->state($svc, $id)->status);
    }

    public function test_it_never_asks_on_ai_dollars_or_time_of_its_own_only_at_its_credits(): void
    {
        // Seen live: a search asked past $3.50 of AI and past an hour, limits no one set. Its limits are rows, credits and time.
        $exec = $this->executor(function (int $call, callable $onEvent, callable $onRow): array {
            $onEvent(RunStage::Search, 'progress', 'searching', 1.0, []);
            $onRow(['name' => "R{$call}"], ['url' => "https://h{$call}.example/"]);
            return ['credits' => 0.0, 'stopReason' => 'complete', 'llmUsd' => 0.75];
        });
        [$svc, $id] = $this->ready($exec);

        $state = $this->loop($svc)->begin($id, ['ask_ai_usd' => 2.0, 'ask_seconds' => 1, 'max_passes' => 4]);

        $this->assertSame(4, $exec->calls, '$3.00 of AI, past the old $2.00 checkpoint: no question');
        $this->assertSame(['done', 'max_passes'], [$state->status, $state->stopReason]);
    }

    public function test_the_count_of_passes_is_a_guardrail_never_read_from_a_saved_budget(): void
    {
        // Every budget saved before kept max_cycles 10, which ended searches no one had limited.
        $this->assertArrayNotHasKey('max_passes', SearchLoop::limitsOfBudget(['max_cycles' => 10, 'max_rows' => 200]));
        $this->assertSame(SearchState::MAX_PASSES, SearchState::defaultLimits()['max_passes']);
        // A search kept before (its limits carry no limits_v, its count 10): read again, the guardrail's.
        $old = SearchState::fromArray(['id' => 's1', 'status' => 'running', 'limits' => ['max_passes' => 10, 'max_rows' => 200]]);
        $this->assertSame([SearchState::MAX_PASSES, 200], [$old->limits['max_passes'], $old->limits['max_rows']]);
        // One kept since keeps its own (a test's bound, or the default).
        $since = SearchState::fromArray($old->with(['limits' => ['max_passes' => 2] + $old->limits])->toArray());
        $this->assertSame(2, $since->limits['max_passes']);
    }

    public function test_time_asks_only_past_an_hour_by_default(): void
    {
        $this->assertSame(3600, SearchState::defaultLimits()['ask_seconds']);
        // $3.50 since AI costs are the API's own count: the $2.00 it was, raised by the under-count (x1.75), so a search asks as it did.
        $this->assertSame(3.5, SearchState::defaultLimits()['ask_ai_usd']);
    }

    public function test_approve_raises_threshold_and_continues(): void
    {
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);
        $loop = $this->loop($svc);
        $loop->begin($id, ['ask_credits' => 25]);

        $state = $loop->approve($id);

        $this->assertSame(3, $exec->calls);
        $this->assertSame(31, $state->limits['ask_credits']); // ceil(20 + 10) + 1
        $this->assertSame(3, $state->passes);
        // Pass 4 would cross the raised threshold (30 + 10 > 31): asks again.
        $this->assertSame('waiting', $state->status);
        $this->assertSame('Pass 4', $state->pending['step']);

        // A second click on a non-waiting search is harmless.
        $loop->finish($id);
        $again = $loop->approve($id);
        $this->assertSame('done', $again->status);
        $this->assertSame(3, $exec->calls);
    }

    public function test_finish_marks_done_finished_by_user(): void
    {
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);
        $loop = $this->loop($svc);
        $loop->begin($id, ['ask_credits' => 15]);

        $state = $loop->finish($id);

        $this->assertSame('done', $state->status);
        $this->assertSame('finished_by_user', $state->stopReason);
        $this->assertNull($state->pending);
        $this->assertSame('done', $this->state($svc, $id)->status);
    }

    public function test_plateau_stop_reason_maps_to_done_plateau(): void
    {
        $exec = $this->executor($this->passes(2, 5.0, 'unproductive_sources'));
        [$svc, $id] = $this->ready($exec);

        $state = $this->loop($svc)->begin($id);

        $this->assertSame(1, $exec->calls);
        $this->assertSame('done', $state->status);
        $this->assertSame('plateau', $state->stopReason);
    }

    public function test_two_empty_passes_mark_exhausted(): void
    {
        $exec = $this->executor($this->passes(0, 1.0));
        [$svc, $id] = $this->ready($exec);

        $state = $this->loop($svc)->begin($id);

        $this->assertSame(2, $exec->calls);
        $this->assertSame('done', $state->status);
        $this->assertSame('exhausted', $state->stopReason);
    }

    public function test_row_cap_stops_search(): void
    {
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);

        $state = $this->loop($svc)->begin($id, ['max_rows' => 5]);

        $this->assertSame(2, $exec->calls);
        $this->assertSame('done', $state->status);
        $this->assertSame('max_rows', $state->stopReason);
        $this->assertSame(6, $state->rows);
    }

    public function test_the_engine_pass_stops_at_the_search_row_cap_instead_of_overshooting(): void
    {
        // The engine has 50 rows to find each pass; it honours the pass's row target as the real one does.
        $exec = new class extends EngineRunExecutor {
            public int $passes = 0;
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $this->passes++;
                $pass = $this->passes;
                return new class($config, $sink, $pass) implements OrchestratorRunner {
                    public function __construct(private JobConfig $config, private RowSink $sink, private int $pass) {}
                    public function run(Plan $plan, string $job, ?int $deadline = null, ?callable $now = null): RunSummary
                    {
                        $target = (int) $this->config->budget()['target_rows'];
                        $n = 0;
                        for ($i = 0; $i < 50 && ($target === 0 || $n < $target); $i++) {
                            $r = new Row(); $r->data = ['name' => "P{$this->pass}-{$i}"]; $r->dedupKey = "p{$this->pass}-{$i}";
                            $r->provenance = ['url' => "https://h.example/{$this->pass}/{$i}"];
                            $this->sink->upsert($r, 1); $n++;
                        }
                        return new RunSummary(1, $n, 0, $n === $target ? 'target_rows' : 'complete', [], [], []);
                    }
                    public function onActivity(callable $cb): void {}
                    public function onIteration(callable $cb): void {}
                };
            }
        };
        [$svc, $id] = $this->ready($exec);

        $state = $this->loop($svc)->begin($id, ['max_rows' => 30]);

        $this->assertSame(1, $exec->passes);
        $this->assertSame('done', $state->status);
        $this->assertSame('max_rows', $state->stopReason);
        $this->assertSame(30, $state->rows);
    }

    public function test_at_its_credit_cap_the_search_asks_to_go_on_and_go_ahead_raises_it(): void
    {
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);
        $loop = $this->loop($svc);

        // Two passes of 10 credits spend the 20-credit budget: the search waits for an OK, it does not end.
        $state = $loop->begin($id, ['max_credits' => 20, 'ask_credits' => 20]);
        $this->assertSame(2, $exec->calls);
        $this->assertSame(['waiting', null, 'credits'], [$state->status, $state->stopReason, $state->pending['crosses'] ?? null]);

        // Go ahead: the limit rises past the next pass, the cap with it, and the search goes on.
        $state = $loop->approve($id);
        $this->assertGreaterThan(20, (int) $state->limits['ask_credits']);
        $this->assertSame((int) $state->limits['ask_credits'], (int) $state->limits['max_credits']);
        $this->assertSame(3, $exec->calls);
    }

    public function test_the_credit_cap_is_never_below_the_ask_me_past_limit(): void
    {
        // Seen live: 20,000 typed on the home form's "Ask me past", the hidden cap left at 3,000 ended the search with no question.
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);
        $state = $this->loop($svc)->begin($id, ['max_credits' => 20, 'ask_credits' => 45]);
        $this->assertSame(45, (int) $state->limits['max_credits']);
        $this->assertSame(['max_credits' => 3000, 'ask_credits' => 20000], array_intersect_key(SearchLoop::budgeted(['max_credits' => 3000, 'ask_credits' => 20000, 'allowance_credits' => 500]), ['max_credits' => 1, 'ask_credits' => 1]), 'a search made over the API keeps its own');
    }

    public function test_out_of_credits_stops_search_when_a_key_is_configured(): void
    {
        (new \App\Lib\Settings\SettingsStore($this->dir))->save('default', ['providers' => ['ujeebu' => 'k']]);
        @mkdir($this->dir . '/cache', 0777, true);
        file_put_contents($this->dir . '/cache/credits-default.json', json_encode(['plan' => 'x', 'used' => 100, 'quota' => 100, 'remaining' => 0]));
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);

        $state = $this->loop($svc)->begin($id);

        $this->assertSame(1, $exec->calls);
        $this->assertSame('stopped', $state->status);
        $this->assertSame('out_of_credits', $state->stopReason);
    }

    public function test_monthly_llm_budget_stops_the_search_before_the_next_pass(): void
    {
        (new \App\Lib\Settings\SettingsStore($this->dir))->save('default', ['llm' => ['budget_monthly_usd' => 1]]);
        $exec = $this->executor(function (int $call, callable $onEvent, callable $onRow) use (&$id): array {
            $onRow(['name' => "R{$call}"], ['url' => "https://h{$call}.example/"]);
            return ['credits' => 0.0, 'stopReason' => 'complete', 'llmCredits' => 1500.0];   // $1.50 of LLM
        });
        [$svc, $id] = $this->ready($exec);

        $state = $this->loop($svc)->begin($id);

        $this->assertSame(1, $exec->calls, 'no auto-continued pass once the budget is spent');
        $this->assertSame('stopped', $state->status);
        $this->assertSame('llm_budget', $state->stopReason);
        $this->assertSame('Reached the monthly LLM budget', \App\Lib\Harvester\Service\SearchCopy::stopReason('llm_budget'));
    }

    public function test_search_llm_limit_stops_the_search_before_the_next_pass(): void
    {
        $exec = $this->executor(function (int $call, callable $onEvent, callable $onRow): array {
            $onRow(['name' => "R{$call}"], ['url' => "https://h{$call}.example/"]);
            return ['credits' => 0.0, 'stopReason' => 'complete', 'llmCredits' => 1500.0];
        });
        [$svc, $id] = $this->ready($exec);
        $svc->updateDataset($id, ['budget' => ['llm_budget_monthly_usd' => 1]]);

        $state = $this->loop($svc)->begin($id);

        $this->assertSame(1, $exec->calls);
        $this->assertSame('stopped', $state->status);
        $this->assertSame('llm_budget_project', $state->stopReason);
        $this->assertNotSame('', \App\Lib\Harvester\Service\SearchCopy::stopReason('llm_budget_project'));
    }

    public function test_a_search_notifies_once_when_it_ends_not_per_pass(): void
    {
        $events = ['run_complete' => ['inapp'], 'cap_halt' => ['inapp'], 'plateau' => ['inapp'], 'run_failed' => ['inapp']];
        (new \App\Lib\Settings\SettingsStore($this->dir))->save('default', ['notifications' => ['events' => $events]]);
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);

        $this->loop($svc)->begin($id, ['max_passes' => 3]);

        $this->assertSame(3, $exec->calls);
        $notes = (new \App\Lib\Notify\NotificationStore($this->dir))->all('default');
        $this->assertCount(1, $notes, 'one notification for the whole search');
        $this->assertSame('run_complete', $notes[0]['event']);
        $this->assertStringContainsString('Found 9 rows, all confirmed.', $notes[0]['body']);

        // A run outside any search keeps the per-run notification.
        $svc->startRun($id);
        $this->assertCount(2, (new \App\Lib\Notify\NotificationStore($this->dir))->all('default'));
    }

    public function test_the_bell_counts_the_rows_the_table_has_never_the_leads_held_past_the_row_limit(): void
    {
        // Two passes of 3 rows against a row limit of 5: the pass end holds the sixth as a lead (cut, not exported).
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);

        $state = $this->loop($svc)->begin($id, ['max_rows' => 5]);

        $this->assertSame(6, $state->rows, 'the engine stored six');
        $this->assertCount(5, $svc->rows($id), 'the table has five');
        $notes = (new \App\Lib\Notify\NotificationStore($this->dir))->all('default');
        $this->assertCount(1, $notes);
        $this->assertSame('find things: Found 5 rows, all confirmed. Reached your row limit.', $notes[0]['body']);
    }

    public function test_the_finish_says_plainly_a_column_no_row_has_a_value_in(): void
    {
        // A self-hosted install's bike shops (QA A-4): the plan's criterion made an Independent column nothing could read; the
        // run finished Done with every Independent cell empty and nothing said.
        $exec = $this->executor(function (int $call, callable $onEvent, callable $onRow): array {
            for ($i = 0; $i < 3; $i++) { $onRow(['name' => "Shop $i", 'phone' => '+31 30 230 200' . $i], ['url' => "https://maps.example/$i"]); }
            return ['credits' => 0.0, 'stopReason' => 'complete'];
        });
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Independent bicycle repair shops in Utrecht', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'phone'], ['name' => 'independent', 'type' => 'boolean'],
        ]);
        $plans = new FilePlanVersionRepository($this->dir . '/plans');
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        $plans->save($pv);
        $svc->approvePlan($pv->id);

        $this->loop($svc)->begin($ds->id, ['max_rows' => 3]);

        $notes = (new \App\Lib\Notify\NotificationStore($this->dir))->all('default');
        $this->assertSame('Independent bicycle repair shops in Utrecht: Found 3 rows, all confirmed. Reached your row limit. No row has a value for Independent.', $notes[0]['body']);
    }

    public function test_the_bell_hears_every_search_end_and_decision_whatever_the_routing(): void
    {
        // The stored routing has no in-app channel (as on an install set up before it was always on).
        $email = ['run_complete' => ['email'], 'cap_halt' => ['email'], 'plateau' => ['email'], 'run_failed' => ['email']];
        (new \App\Lib\Settings\SettingsStore($this->dir))->save('default', ['notifications' => ['events' => $email]]);
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);
        $loop = $this->loop($svc);
        $store = new \App\Lib\Notify\NotificationStore($this->dir);

        $loop->begin($id, ['ask_credits' => 25]);   // two passes, then it asks before the third
        $this->assertSame('waiting', $this->state($svc, $id)->status);
        $notes = $store->all('default');
        $this->assertCount(1, $notes, 'asking for a decision is announced');
        $this->assertSame('needs_decision', $notes[0]['event']);
        $this->assertSame('decision', $notes[0]['kind']);
        $this->assertSame('Your search needs a decision', $notes[0]['title']);
        $this->assertSame('find things: Paused at 6 rows, all confirmed. Open it to keep going or stop.', $notes[0]['body']);
        $this->assertSame($id, $notes[0]['datasetId']);
        $this->assertSame(1, $store->unreadCount('default'));

        $loop->stop($id);   // the user's own Stop is not announced
        $this->assertCount(1, $store->all('default'));
    }

    public function test_pause_then_resume_continues_same_search_and_totals(): void
    {
        $loopRef = null; $idRef = null;
        $exec = $this->executor(function (int $call, callable $onEvent, callable $onRow) use (&$loopRef, &$idRef): array {
            $onEvent(RunStage::Search, 'progress', 'searching', 10.0, []);
            $onRow(['name' => "R{$call}-a"], ['url' => "https://h{$call}.example/a"]);
            if ($call === 2) {
                $loopRef->pause($idRef);   // user clicks Pause mid-pass
                $onEvent(RunStage::Search, 'progress', 'more', 10.0, []); // dropped: cancelled
                $onRow(['name' => "R{$call}-b"], ['url' => "https://h{$call}.example/b"]);
            }
            return ['credits' => 0.0, 'stopReason' => 'complete'];
        });
        [$svc, $id] = $this->ready($exec);
        $loopRef = $this->loop($svc); $idRef = $id;

        $begun  = $loopRef->begin($id, ['max_passes' => 4]);
        $paused = $this->state($svc, $id);

        $this->assertSame(2, $exec->calls);
        $this->assertSame('paused', $paused->status);
        $this->assertSame(2, $paused->passes);
        $this->assertSame(2, $paused->rows);
        $this->assertEqualsWithDelta(20.0, $paused->credits, 0.001);
        $runs = $svc->runs($id);
        usort($runs, fn($a, $b) => $a->cycle <=> $b->cycle);
        $this->assertSame(RunStatus::Halted, $runs[1]->status);

        $resumed = $loopRef->resume($id);

        $this->assertSame($begun->id, $resumed->id);
        $this->assertSame(4, $exec->calls);
        $this->assertSame('done', $resumed->status);
        $this->assertSame('max_passes', $resumed->stopReason);
        $this->assertSame(4, $resumed->passes);
        $this->assertSame(4, $resumed->rows);
        $this->assertEqualsWithDelta(40.0, $resumed->credits, 0.001);
    }

    public function test_stop_ends_as_done_stopped_by_user(): void
    {
        $loopRef = null; $idRef = null;
        $exec = $this->executor(function (int $call, callable $onEvent, callable $onRow) use (&$loopRef, &$idRef): array {
            $onEvent(RunStage::Search, 'progress', 'searching', 10.0, []);
            $onRow(['name' => "R{$call}-a"], ['url' => "https://h{$call}.example/a"]);
            if ($call === 2) { $loopRef->stop($idRef); }
            return ['credits' => 0.0, 'stopReason' => 'complete'];
        });
        [$svc, $id] = $this->ready($exec);
        $loopRef = $this->loop($svc); $idRef = $id;

        $loopRef->begin($id);
        $state = $this->state($svc, $id);

        $this->assertSame(2, $exec->calls);
        $this->assertSame('done', $state->status);
        $this->assertSame('stopped_by_user', $state->stopReason);
        $this->assertSame(2, $state->passes);

        // A stopped (done) search is not restarted by resume.
        $loopRef->resume($id);
        $this->assertSame(2, $exec->calls, 'resume does not restart a done search');
    }

    public function test_stop_cancels_an_active_async_pass(): void
    {
        [$svc, $id] = $this->ready($this->executor($this->passes(1, 1.0)), $this->recordingDispatcher());
        $loop = $this->loop($svc);
        $loop->begin($id);

        $state = $loop->stop($id);

        $this->assertSame('done', $state->status);
        $this->assertSame('stopped_by_user', $state->stopReason);
        $this->assertSame(RunStatus::Halted, $svc->runs($id)[0]->status);
        $this->assertSame(1, $state->passes);
    }

    public function test_a_stopped_pass_still_counts_credits_spent_after_its_last_event(): void
    {
        $loop = null;
        $id = null;
        $exec = $this->executor(function (int $call, callable $onEvent, callable $onRow) use (&$loop, &$id): array {
            $onEvent(RunStage::Search, 'progress', 'searching', 2.0, []);
            $loop->stop($id);   // the user stops the search while the worker runs: folded at once, from the events
            $onRow(['name' => 'Late'], ['url' => 'https://late.example/']);   // after the stop: the worker sees it at once, saves nothing more
            $onEvent(RunStage::Search, 'progress', 'reading', 3.0, []);   // seen after the cancel: not recorded
            return ['credits' => 9.0, 'stopReason' => 'complete'];   // what the meter really counted
        });
        [$svc, $id] = $this->ready($exec, $this->recordingDispatcher());
        $loop = $this->loop($svc);
        $loop->begin($id);

        $svc->executeRun($svc->runs($id)[0]->id);   // the worker

        $run = $svc->runs($id)[0];
        $state = $this->state($svc, $id);
        $this->assertSame(['done', 'stopped_by_user'], [$state->status, $state->stopReason]);
        $this->assertSame(9.0, (float) $run->summary['credits']);
        $this->assertSame(9.0, $state->credits, 'the search total has the shortfall');
        $this->assertSame(9.0, $state->passLog[$run->id]['credits']);
        $this->assertSame(9.0, (float) $svc->cost('dataset', $id)->used, 'cost lines: 2 from the event, 7 closing');
        $finals = array_filter($svc->cost('dataset', $id)->entries, static fn($e) => $e->op === 'discover:final');
        $this->assertCount(1, $finals, 'recorded once');
        $this->assertCount(0, $svc->rows($id), 'a row offered after the stop is not saved');
        $this->assertSame(0, $state->summary['entities'], 'the summary counts the rows on disk');
    }

    public function test_summary_of_a_stopped_search_counts_the_rows_saved_before_the_stop(): void
    {
        $loop = null;
        $id = null;
        $exec = $this->executor(function (int $call, callable $onEvent, callable $onRow) use (&$loop, &$id): array {
            $onRow(['name' => 'First'], ['url' => 'https://a.example/']);
            $loop->stop($id);   // summary taken now: 1 entity
            $onRow(['name' => 'Second'], ['url' => 'https://a.example/']);   // after the stop: the worker sees it at once, saves nothing more
            $onEvent(RunStage::Search, 'progress', 'reading', 0.0, []);
            return ['credits' => 0.0, 'stopReason' => 'complete'];   // nothing spent after the last event
        });
        [$svc, $id] = $this->ready($exec, $this->recordingDispatcher());
        $loop = $this->loop($svc);
        $loop->begin($id);

        $svc->executeRun($svc->runs($id)[0]->id);

        $this->assertCount(1, $svc->rows($id));
        $this->assertSame(1, $this->state($svc, $id)->summary['entities']);
    }

    public function test_resume_is_idempotent_when_a_pass_is_already_active(): void
    {
        $dispatcher = $this->recordingDispatcher();
        [$svc, $id] = $this->ready($this->executor($this->passes(1, 1.0)), $dispatcher);
        $loop = $this->loop($svc);
        $begun = $loop->begin($id);

        $a = $loop->resume($id);
        $b = $loop->resume($id);

        $this->assertCount(1, $svc->runs($id));
        $this->assertCount(1, $dispatcher->dispatched);
        $this->assertSame($begun->toArray(), $a->toArray());
        $this->assertSame($begun->toArray(), $b->toArray());

        // Pause (async: kills the queued pass), then two resumes start exactly one new pass.
        $loop->pause($id);
        $loop->resume($id);
        $loop->resume($id);
        $this->assertCount(2, $svc->runs($id));
        $this->assertCount(2, $dispatcher->dispatched);
        $this->assertSame('running', $this->state($svc, $id)->status);
    }

    public function test_late_after_pass_for_a_folded_pass_is_ignored_across_pause_resume(): void
    {
        $dispatcher = $this->recordingDispatcher();
        [$svc, $id] = $this->ready($this->executor($this->passes(1, 1.0)), $dispatcher);
        $loop = $this->loop($svc);
        $loop->begin($id);
        $first = $svc->runs($id)[0];

        $loop->pause($id);                 // folds pass 1 (its worker is killed)
        $resumed = $loop->resume($id);     // pass 2 queued
        // The surviving old worker reports in late, cancelled.
        $late = $svc->getRun($first->id)->with(['haltReason' => 'cancelled']);
        $loop->afterPass($late);
        $loop->afterPass($late);

        $state = $this->state($svc, $id);
        $this->assertSame('running', $state->status, 'a late pass must not flip the search to paused');
        $this->assertSame(1, $state->passes, 'folded once');
        $this->assertSame($resumed->toArray(), $state->toArray());
        $this->assertCount(2, $svc->runs($id));
        $this->assertCount(2, $dispatcher->dispatched);
    }

    public function test_after_pass_does_not_start_a_second_concurrent_pass_after_a_resume(): void
    {
        $dispatcher = $this->recordingDispatcher();
        [$svc, $id] = $this->ready($this->executor($this->passes(1, 1.0)), $dispatcher);
        $loop = $this->loop($svc);
        $loop->begin($id);
        // The worker saves pass 1 Complete, but its afterPass hasn't taken the lock yet ...
        $runsRepo = new \App\Lib\Harvester\Repository\File\FileRunRepository($this->dir . '/runs');
        $first = $svc->runs($id)[0]->with([
            'status' => RunStatus::Complete, 'finishedAt' => $svc->runs($id)[0]->startedAt,
            'summary' => $svc->runs($id)[0]->summary + ['newRows' => 3, 'credits' => 5.0, 'stopReason' => 'complete'],
        ]);
        $runsRepo->save($first);
        // ... a resume slips in (no active pass) and starts pass 2 ...
        $loop->resume($id);
        $this->assertCount(2, $dispatcher->dispatched);
        // ... then pass 1's afterPass runs: it folds, but must not launch pass 3.
        $state = $loop->afterPass($first);

        $this->assertSame('running', $state->status);
        $this->assertSame(1, $state->passes);
        $this->assertCount(2, $svc->runs($id));
        $this->assertCount(2, $dispatcher->dispatched);
    }

    public function test_after_pass_ignores_a_pass_of_an_earlier_search_after_find_more(): void
    {
        $dispatcher = $this->recordingDispatcher();
        [$svc, $id] = $this->ready($this->executor($this->passes(1, 1.0)), $dispatcher);
        $loop = $this->loop($svc);
        $old = $loop->begin($id);
        $oldPass = $svc->runs($id)[0];
        $loop->stop($id);
        $more = $loop->findMore($id);

        $returned = $loop->afterPass($svc->getRun($oldPass->id));

        $this->assertNotSame($old->id, $more->id);
        $this->assertSame($more->toArray(), $returned->toArray());
        $this->assertSame($more->toArray(), $this->state($svc, $id)->toArray());
        $this->assertSame(0, $more->passes);
        $this->assertCount(2, $dispatcher->dispatched);
    }

    public function test_start_failure_marks_search_stopped_start_failed(): void
    {
        $exec = $this->executor(function (): array { throw new \RuntimeException('engine exploded'); });
        [$svc, $id] = $this->ready($exec);

        try {
            $this->loop($svc)->begin($id);
            $this->fail('expected the start failure to propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('engine exploded', $e->getMessage());
        }

        $state = $this->state($svc, $id);
        $this->assertSame('stopped', $state->status);
        $this->assertSame('start_failed', $state->error);
    }

    public function test_reap_marks_search_stopped_when_pass_worker_died(): void
    {
        [$svc, $id] = $this->ready($this->executor($this->passes(1, 1.0)), $this->recordingDispatcher());
        $this->loop($svc)->begin($id);

        $reaped = $svc->reapStaleRuns($id, -1);

        $this->assertSame(1, $reaped);
        $state = $this->state($svc, $id);
        $this->assertSame('stopped', $state->status);
        $this->assertSame('worker_died', $state->error);
        $this->assertSame(1, $state->passes);
        $this->assertCount(1, $svc->runs($id), 'no new pass after a dead worker');
    }

    public function test_reap_folds_a_finished_pass_whose_worker_died_before_after_pass(): void
    {
        $dispatcher = $this->recordingDispatcher();
        [$svc, $id] = $this->ready($this->executor($this->passes(1, 1.0)), $dispatcher);
        $state = $this->loop($svc)->begin($id);
        // The worker saved the pass Complete, then died before afterPass ran.
        $run = $svc->runs($id)[0];
        (new \App\Lib\Harvester\Repository\File\FileRunRepository($this->dir . '/runs'))->save($run->with([
            'status' => RunStatus::Complete, 'finishedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'summary' => ['search_id' => $state->id, 'newRows' => 2, 'credits' => 5.0, 'stopReason' => 'complete'],
        ]));

        $svc->reapStaleRuns($id);
        $svc->reapStaleRuns($id);   // idempotent: the pass is folded once

        $after = $this->state($svc, $id);
        $this->assertSame(1, $after->passes);
        $this->assertSame(2, $after->rows);
        $this->assertArrayHasKey($run->id, $after->passLog);
        $this->assertSame('running', $after->status);
        $this->assertCount(2, $dispatcher->dispatched, 'the next pass was started');
    }

    public function test_run_worker_without_env_fails_the_run_and_stops_the_search(): void
    {
        [$svc, $id] = $this->ready($this->executor($this->passes(1, 1.0)), $this->recordingDispatcher());
        $this->loop($svc)->begin($id);
        $run = $svc->runs($id)[0];

        // The real worker script, with an empty environment (the network guard's alone): it must exit before any provider call.
        $p = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/scourjet-run.php', $run->id, $this->dir], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes,
            null, \App\Lib\Net\NoNetwork::childEnv([]));
        $out = explode("\n", rtrim((string) stream_get_contents($pipes[1])));
        $code = proc_close($p);

        $this->assertSame(1, $code, implode("\n", $out));
        $failed = $svc->getRun($run->id);
        $this->assertSame(RunStatus::Failed, $failed->status);
        $this->assertSame('missing_env', $failed->haltReason);
        $state = $this->state($svc, $id);
        $this->assertSame('stopped', $state->status);
        $this->assertSame('missing_env', $state->error, 'said as such (CS26), not as a worker that died unseen');
        $this->assertCount(1, $svc->runs($id), 'no further pass');
    }

    public function test_find_more_starts_fresh_search_with_saved_limits(): void
    {
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);
        $loop = $this->loop($svc);
        $first = $loop->begin($id, ['ask_credits' => 25, 'max_passes' => 4]);
        $first = $loop->approve($id);   // raises ask_credits to 31
        $this->assertSame(31, $first->limits['ask_credits']);
        $loop->finish($id);

        $calls = $exec->calls;
        $more = $loop->findMore($id);

        $this->assertNotSame($first->id, $more->id);
        $this->assertSame(4, $more->limits['max_passes'], 'other limits kept');
        $this->assertSame(SearchState::defaultLimits()['ask_credits'], $more->limits['ask_credits'], 'approval override reverts');
        $this->assertSame($calls + 4, $exec->calls);
        $this->assertSame('done', $more->status);
        $this->assertSame('max_passes', $more->stopReason);
        $this->assertSame(4, $more->passes, 'fresh totals');
        $runs = array_filter($svc->runs($id), fn($r) => ($r->summary['search_id'] ?? null) === $more->id);
        $this->assertCount(4, $runs);
    }

    public function test_find_more_reverts_approval_override_to_dataset_budget(): void
    {
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);
        $svc->updateDataset($id, ['budget' => ['ask_credits' => 45]]);
        $loop = $this->loop($svc);
        $loop->begin($id, ['ask_credits' => 25]);
        $loop->approve($id);
        $loop->finish($id);

        $more = $loop->findMore($id);

        $this->assertSame(45, $more->limits['ask_credits']);
    }

    public function test_find_more_asking_waits_on_the_plan_ready_card_even_where_it_would_start_right_away(): void
    {
        // A pass that read 2 pages, so the next one has an estimate (passEstimate).
        $pass = $this->passes(3, 10.0);
        $exec = $this->executor(static fn(int $call, callable $onEvent, callable $onRow): array => [...$pass($call, $onEvent, $onRow), 'pages' => 2]);
        [$svc, $id] = $this->ready($exec);
        // The workspace starts right away under its limit, and the next run is expected well under it: asksFirst is false.
        (new \App\Lib\Settings\SettingsStore($this->dir))->save('default', ['search' => ['start_right_away' => true]]);
        $loop = $this->loop($svc);
        $loop->begin($id, ['max_passes' => 1]);
        $calls = $exec->calls;

        $waiting = $loop->findMore($id, true, true);   // a change just applied: the person sees its plan first

        $this->assertSame(['waiting', true, 'Find more'], [$waiting->status, !empty($waiting->pending['review']), $waiting->pending['step'] ?? null]);
        $this->assertArrayHasKey('est_credits', $waiting->pending, 'priced as Find more is');
        $this->assertSame($calls, $exec->calls, 'nothing ran');

        $this->assertNotSame('waiting', $loop->findMore($id, true)->status, 'without asking it starts right away, as before');
        $this->assertGreaterThan($calls, $exec->calls);
    }

    public function test_run_without_search_id_is_ignored(): void
    {
        $exec = $this->executor($this->passes(3, 10.0));
        [$svc, $id] = $this->ready($exec);

        $run = $svc->startRun($id);

        $this->assertSame(1, $exec->calls);
        $this->assertArrayNotHasKey('search_id', $run->summary);
        $this->assertSame([], $svc->getDataset($id)->search);
        $this->assertNull($this->loop($svc)->afterPass($run));
    }

    /** A dataset with a name/phone/website/email schema, so a later pass can merge into a row and fill its fields. */
    private function readyWithContacts(RunExecutor $exec): array
    {
        [$svc, $id] = $this->ready($exec);
        $svc->updateDataset($id, ['schema' => [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
            ['name' => 'email', 'type' => 'email', 'role' => 'contact'],
        ]]);
        return [$svc, $id];
    }

    public function test_pass_that_only_fills_fields_counts_as_progress(): void
    {
        // Pass 1 finds two entities; passes 2 and 3 add no rows but fill their website, then
        // their email (the same entities merged); passes 4 and 5 add nothing at all.
        $extra = [2 => ['website' => 'https://%s.example'], 3 => ['email' => 'hello@%s.example']];
        $exec = $this->executor(function (int $call, callable $onEvent, callable $onRow) use ($extra): array {
            foreach (['anna-berg' => '+44 20 7946 0011', 'carl-dunn' => '+44 20 7946 0022'] as $slug => $phone) {
                $fields = ['name' => ucwords(str_replace('-', ' ', $slug)), 'phone' => $phone];
                foreach ($extra[$call] ?? [] as $f => $v) { $fields[$f] = sprintf($v, $slug); }
                if ($call === 1 || isset($extra[$call])) { $onRow($fields, ['url' => "https://list{$call}.example/"]); }
            }
            return ['credits' => 0.0, 'stopReason' => 'complete'];
        });
        [$svc, $id] = $this->readyWithContacts($exec);

        $state = $this->loop($svc)->begin($id, ['max_passes' => 10]);

        $this->assertSame(5, $exec->calls, 'two passes that only filled fields are progress; two empty ones end it');
        $this->assertSame('exhausted', $state->stopReason);
        $log = array_values($state->passLog);
        $this->assertSame([2, 0, 0, 0, 0], array_column($log, 'rows'));
        $this->assertSame([0, 2, 2, 0, 0], array_column($log, 'filled'));
        $this->assertSame([0, 2, 2, 0, 0], array_column($log, 'merged'));
        $this->assertSame($log, array_values($this->state($svc, $id)->passLog), 'merged and filled are kept');
        $this->assertCount(2, $svc->rows($id));
    }

    public function test_a_pass_stopped_at_the_monthly_cap_stops_the_search_and_keeps_its_progress(): void
    {
        $svc = null; $id = null;
        $exec = $this->executor(function (int $call, callable $onEvent, callable $onRow) use (&$svc, &$id): array {
            if ($call === 1) {
                $onRow(['name' => 'Anna Berg', 'phone' => '+44 20 7946 0011'], ['url' => 'https://list1.example/']);
                $onEvent(RunStage::Search, 'progress', 'read', 5.0, ['provider' => 'ujeebu']);
                // From the next pass on, the month leaves 1 credit.
                $svc->patchDataset($id, static fn($d): array => ['budget' => array_merge($d->budget, ['max_credits_monthly' => 6])]);
                return ['credits' => 5.0, 'stopReason' => 'complete'];
            }
            // The engine's meter stops at the 1 credit the month leaves.
            $onRow(['name' => 'Anna Berg', 'phone' => '+44 20 7946 0011', 'website' => 'https://anna-berg.example'], ['url' => 'https://list2.example/']);
            $onRow(['name' => 'Carl Dunn', 'phone' => '+44 20 7946 0022'], ['url' => 'https://list2.example/']);
            $onEvent(RunStage::Search, 'progress', 'read', 1.0, ['provider' => 'ujeebu']);
            return ['credits' => 1.0, 'stopReason' => 'max_credits'];
        });
        [$svc, $id] = $this->readyWithContacts($exec);

        $state = $this->loop($svc)->begin($id, ['max_passes' => 5]);

        $this->assertSame(['stopped', 'monthly_cap'], [$state->status, $state->stopReason]);
        $capped = $svc->runs($id)[0];
        $this->assertSame('credit_cap', $capped->haltReason);
        $this->assertCount(2, $svc->rows($id), 'the collected row is saved');
        $this->assertSame([1, 1, 1], [$state->passLog[$capped->id]['rows'], $state->passLog[$capped->id]['merged'], $state->passLog[$capped->id]['filled']]);
    }

    public function test_a_stopped_pass_keeps_what_it_merged_and_filled_once_its_worker_ends(): void
    {
        $svc = null; $id = null;
        $exec = $this->executor(function (int $call, callable $onEvent, callable $onRow) use (&$svc, &$id): array {
            if ($call === 1) {
                $onRow(['name' => 'Anna Berg', 'phone' => '+44 20 7946 0011'], ['url' => 'https://list1.example/']);
                return ['credits' => 0.0, 'stopReason' => 'complete'];
            }
            $onRow(['name' => 'Anna Berg', 'phone' => '+44 20 7946 0011', 'website' => 'https://anna-berg.example'], ['url' => 'https://list2.example/']);
            $this->loop($svc)->pause($id);   // folded at once, before this worker ends
            $onEvent(RunStage::Search, 'progress', 'next', 0.0, []);
            return ['credits' => 0.0, 'stopReason' => 'complete'];
        });
        [$svc, $id] = $this->readyWithContacts($exec);

        $this->loop($svc)->begin($id, ['max_passes' => 2]);

        $state = $this->state($svc, $id);
        $this->assertSame('paused', $state->status);
        $paused = $svc->runs($id)[0];
        $this->assertSame([1, 1], [$state->passLog[$paused->id]['merged'], $state->passLog[$paused->id]['filled']]);
    }

    public function test_summary_computed_on_done(): void
    {
        $exec = $this->executor(function (int $call, callable $onEvent, callable $onRow) use (&$svc, &$id): array {
            $d = $svc->getDataset($id);
            // The frontier as the engine leaves it: one directory still adding, one used up, one blocked.
            $store = $svc->frontierStore($d->id, (string) $d->search['id']);
            $f = $store->load();
            $open = new \App\Lib\Harvester\Frontier\Cursor(\App\Lib\Harvester\Frontier\Cursor::SEED_URL, 'https://dir-a.example/list', 'dir-a.example');
            $open->pagesRead = 6; $open->newEntities = 3; $open->merged = 1; $open->credits = 12.0; $open->lastYield = 0.5;
            $more = new \App\Lib\Harvester\Frontier\Cursor(\App\Lib\Harvester\Frontier\Cursor::LISTING, 'https://dir-a.example/list?b', 'dir-a.example');
            $more->pagesRead = 2; $more->newEntities = 1; $more->credits = 4.0; $more->close(\App\Lib\Harvester\Frontier\Cursor::EXHAUSTED);
            $done = new \App\Lib\Harvester\Frontier\Cursor(\App\Lib\Harvester\Frontier\Cursor::SEED_URL, 'https://dir-b.example/', 'dir-b.example');
            $done->pagesRead = 3; $done->newEntities = 1; $done->credits = 6.0; $done->close(\App\Lib\Harvester\Frontier\Cursor::EXHAUSTED);
            $bad = new \App\Lib\Harvester\Frontier\Cursor(\App\Lib\Harvester\Frontier\Cursor::SEED_URL, 'https://dir-c.example/', 'dir-c.example');
            $bad->failed('HTTP 403'); $bad->failed('HTTP 403'); $bad->failed('HTTP 403');
            // Web searches are no source host: one that ran (and found entities), one not yet run.
            $ran = new \App\Lib\Harvester\Frontier\Cursor(\App\Lib\Harvester\Frontier\Cursor::MAPS_QUERY, 'things nearby');
            $ran->pagesRead = 1; $ran->newEntities = 2; $ran->credits = 1.0; $ran->lastYield = 2.0;
            $unrun = new \App\Lib\Harvester\Frontier\Cursor(\App\Lib\Harvester\Frontier\Cursor::SERP_QUERY, 'more things');
            foreach ([$open, $more, $done, $bad, $ran, $unrun] as $c) { $f->add($c); }
            $store->save($f);
            foreach ([['Anna Berg', '+44 20 7946 0011', ''], ['Carl Dunn', '', ''], ['Eva Fox', '', ''], ['Gus Hale', '', 'https://hale.example'], ['Ida Jones', '+44 20 7946 0033', '']] as [$n, $p, $w]) {
                $onRow(['name' => $n, 'phone' => $p, 'website' => $w], ['url' => 'https://dir-a.example/list']);
            }
            return ['credits' => 0.0, 'stopReason' => 'complete'];
        });
        [$svc, $id] = $this->readyWithContacts($exec);

        $state = $this->loop($svc)->begin($id, ['max_passes' => 1]);

        $this->assertSame('done', $state->status);
        $this->assertSame('max_passes', $state->stopReason);
        $s = $state->summary;
        $this->assertSame(5, $s['entities']);
        $this->assertSame([
            'name' => ['filled' => 5, 'total' => 5], 'phone' => ['filled' => 2, 'total' => 5],
            'website' => ['filled' => 1, 'total' => 5], 'email' => ['filled' => 0, 'total' => 5],
        ], $s['fields']);
        $this->assertSame([
            ['host' => 'dir-a.example', 'state' => 'open', 'pages' => 8, 'new' => 4, 'merged' => 1, 'credits' => 16.0],
            ['host' => 'dir-b.example', 'state' => 'exhausted', 'pages' => 3, 'new' => 1, 'merged' => 0, 'credits' => 6.0],
            ['host' => 'dir-c.example', 'state' => 'blocked', 'pages' => 0, 'new' => 0, 'merged' => 0, 'credits' => 0.0],
        ], $s['sources']);
        $this->assertSame(1, $s['open_sources']);
        $this->assertSame([
            '1 source was still adding entities when the run limit hit',
            'No row has a value for Email',
            '80% of rows have no Website',
            "1 source couldn't be read. See Sources",
            'Find more continues from where this search stopped',
        ], $s['next']);
        $this->assertSame($s, $this->state($svc, $id)->summary, 'stored on the search');
        $tab = array_column($svc->sourcesFor($id), null, 'host');
        $this->assertEqualsCanonicalizing(array_keys($tab), array_column($s['sources'], 'host'), 'the same sources as the Sources tab');
        $this->assertSame($s['open_sources'], count(array_filter($tab, static fn($h) => $h['state'] === 'open')));
    }
}
