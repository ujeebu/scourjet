<?php
namespace Test\Service\Engine;

use App\Lib\Harvester\Service\EngineRunExecutor;
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Domain\{Dataset, DatasetStatus, PlanVersion, PlanStatus};
use App\Lib\Harvester\{JobConfig, Plan, RunSummary, Row};
use App\Lib\Harvester\Store\RowSink;
use PHPUnit\Framework\TestCase;

final class EngineRunExecutorTest extends TestCase
{
    public function test_planBody_maps_drafter_keys_to_engine_plan(): void
    {
        // Drafter writes: queries, sources (=steps), field_rules (=escalation_ladder), stop_conditions.
        $drafterBody = [
            'queries'         => ['dentist casablanca', 'cabinet dentaire maroc'],
            'sources'         => [['tool' => 'serp.search', 'params' => [], 'purpose' => 'find listings']],
            'field_rules'     => [['when' => 'missing:phone', 'tool' => 'scrape.fetch']],
            'stop_conditions' => ['min_rows' => 50],
        ];

        $ds = new Dataset('d1', 'w', 'n', 't', 'find dentists', [['name' => 'name']], [], [], [], [], [], DatasetStatus::Draft, []);
        $pv = new PlanVersion('p1', 'd1', 1, 1, $drafterBody, PlanStatus::Approved, [], [], [], null, null);

        $capturedPlan = null;
        $exec = new class($capturedPlan) extends EngineRunExecutor {
            public function __construct(private mixed &$capture) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner {
                return new class($this->capture, $sink) implements OrchestratorRunner {
                    public function __construct(private mixed &$cap, private RowSink $s) {}
                    public function run(Plan $plan, string $job, ?int $deadline = null, ?callable $now = null): RunSummary {
                        $this->cap = $plan;
                        return new RunSummary(0, 0, 0, 'complete', [], [], []);
                    }
                    public function onActivity(callable $cb): void {}
                    public function onIteration(callable $cb): void {}
                };
            }
        };

        $exec->execute($ds, $pv, fn() => null, fn() => null);

        $this->assertInstanceOf(Plan::class, $capturedPlan);
        $this->assertSame(['dentist casablanca', 'cabinet dentaire maroc'], $capturedPlan->seedQueries);
        $this->assertSame([['tool' => 'serp.search', 'params' => [], 'purpose' => 'find listings']], $capturedPlan->steps);
        $this->assertSame([['when' => 'missing:phone', 'tool' => 'scrape.fetch']], $capturedPlan->escalationLadder);
        $this->assertSame(['min_rows' => 50], $capturedPlan->stopConditions);
    }

    public function test_the_searches_that_find_the_sellers_run_before_the_plans_other_searches(): void
    {
        // buyer_sources (parked): the plan keeps its structured inputs after its editable queries, but the sellers' searches
        // (vendors, and a named subject's own customer pages) are what the users' rows are read from: they run first.
        $body = ['queries' => ['companies using Gridscrape', 'Gridscrape case study'], 'inputs' => [
            ['query' => 'Gridscrape engineer', 'params' => ['search_type' => 'jobs']],
            ['query' => 'web data API providers', 'params' => ['vendors' => true, 'search_type' => 'search']],
            ['query' => 'site:gridscrape.test (customers OR "case studies")', 'params' => ['vendor' => 'gridscrape.test', 'search_type' => 'search']],
        ]];
        $ds = new Dataset('d1', 'w', 'n', 't', 'companies that use web data APIs', [['name' => 'name']], [], [], [], [], [], DatasetStatus::Draft, []);
        $pv = new PlanVersion('p1', 'd1', 1, 1, $body, PlanStatus::Approved, [], [], [], null, null);
        $captured = null;
        $exec = new class($captured) extends EngineRunExecutor {
            public function __construct(private mixed &$capture) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner {
                return new class($this->capture) implements OrchestratorRunner {
                    public function __construct(private mixed &$cap) {}
                    public function run(Plan $plan, string $job, ?int $deadline = null, ?callable $now = null): RunSummary { $this->cap = $plan; return new RunSummary(0, 0, 0, 'complete', [], [], []); }
                    public function onActivity(callable $cb): void {}
                    public function onIteration(callable $cb): void {}
                };
            }
        };
        $exec->execute($ds, $pv, fn() => null, fn() => null);
        $this->assertSame([
            ['query' => 'web data API providers', 'params' => ['vendors' => true, 'search_type' => 'search']],
            ['query' => 'site:gridscrape.test (customers OR "case studies")', 'params' => ['vendor' => 'gridscrape.test', 'search_type' => 'search']],
            'companies using Gridscrape', 'Gridscrape case study',
            ['query' => 'Gridscrape engineer', 'params' => ['search_type' => 'jobs']],
        ], $captured->seedQueries);
    }

    public function test_the_item_only_the_plan_names_is_reported_for_the_dataset_to_keep(): void
    {
        $runner = static fn(): EngineRunExecutor => new class extends EngineRunExecutor {
            public function __construct() {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner {
                return new class implements OrchestratorRunner {
                    public function run(Plan $plan, string $job, ?int $deadline = null, ?callable $now = null): RunSummary { return new RunSummary(0, 0, 0, 'complete', [], [], []); }
                    public function onActivity(callable $cb): void {}
                    public function onIteration(callable $cb): void {}
                };
            }
        };
        $body = ['queries' => ['nova 7 pro price'], 'item' => ['name' => 'Nova 7 Pro', 'qualifiers' => ['storage' => '256GB']]];
        $pv = new PlanVersion('p1', 'd1', 1, 1, $body, PlanStatus::Approved, [], [], [], null, null);
        $plain = new Dataset('d1', 'w', 'n', 't', 'Nova 7 Pro 256GB prices', [['name' => 'retailer']], [], [], [], [], [], DatasetStatus::Draft, []);
        $this->assertSame(['name' => 'Nova 7 Pro', 'qualifiers' => ['storage' => '256GB']], $runner()->execute($plain, $pv, fn() => null, fn() => null)['planItem']);
        $own = new Dataset('d1', 'w', 'n', 't', 'Nova 7 Pro 256GB prices', [['name' => 'retailer']], ['item' => ['name' => 'Nova 7 Pro', 'qualifiers' => []]], [], [], [], [], DatasetStatus::Draft, []);
        $this->assertNull($runner()->execute($own, $pv, fn() => null, fn() => null)['planItem'], 'the dataset names its own');
    }

    public function test_bridges_rows_and_activity_without_network(): void
    {
        $ds = new Dataset('d1', 'w', 'n', 't', 'find x', [['name' => 'name']], [], [], [], [], [], DatasetStatus::Draft, []);
        $pv = new PlanVersion('p1', 'd1', 1, 1, ['queries' => ['x']], PlanStatus::Approved, [], [], [], null, null);

        $exec = new class extends EngineRunExecutor {
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner {
                return new class($sink, $onEvent) implements OrchestratorRunner {
                    private $cb;
                    public function __construct(private RowSink $s, private $initialCb)
                    {
                        $this->cb = $initialCb;
                    }
                    public function run(Plan $plan, string $job, ?int $deadline = null, ?callable $now = null): RunSummary {
                        ($this->cb)(['activity' => 'search: x', 'iteration' => 1, 'rows' => 0, 'credits_total' => 3, 'credits_by_step' => [], 'coverage' => []]);
                        $r = new Row(); $r->data = ['name' => 'Dr A']; $r->dedupKey = 'a'; $this->s->upsert($r, 1);
                        return new RunSummary(1, 1, 7, 'complete', [], [], []);
                    }
                    public function onActivity(callable $cb): void { $this->cb = $cb; }
                    public function onIteration(callable $cb): void {}
                };
            }
        };

        $rows = []; $events = [];
        $res = $exec->execute(
            $ds,
            $pv,
            function ($stage, $type, $message, $credits, $meta) use (&$events) { $events[] = $stage->value; },
            function (array $f, array $p) use (&$rows) { $rows[] = $f['name']; }
        );
        $this->assertSame(['Dr A'], $rows);
        $this->assertSame(['search'], $events);
        $this->assertSame(7.0, $res['credits']);
    }

    public function test_zero_credit_and_time_caps_fall_back_to_engine_defaults(): void
    {
        // Legacy datasets were saved with max_credits 0; that must mean "engine default", not a
        // 0-credit cap that halts the pass before discovery.
        $ds = new Dataset('d1', 'w', 'n', 't', 'find x', [['name' => 'name']], [], [],
            ['max_credits' => 0, 'max_seconds' => 0, 'max_cycles' => 0], [], [], DatasetStatus::Draft, []);
        $pv = new PlanVersion('p1', 'd1', 1, 1, ['queries' => ['x']], PlanStatus::Approved, [], [], [], null, null);

        $captured = null;
        $exec = new class($captured) extends EngineRunExecutor {
            public function __construct(private mixed &$capture) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner {
                $this->capture = $config;
                return new class implements OrchestratorRunner {
                    public function run(Plan $plan, string $job, ?int $deadline = null, ?callable $now = null): RunSummary {
                        return new RunSummary(0, 0, 0, 'complete', [], [], []);
                    }
                    public function onActivity(callable $cb): void {}
                    public function onIteration(callable $cb): void {}
                };
            }
        };
        $exec->execute($ds, $pv, fn() => null, fn() => null);

        $this->assertInstanceOf(JobConfig::class, $captured);
        $this->assertGreaterThan(0, $captured->budget()['max_credits']);
        $this->assertGreaterThan(0, $captured->budget()['max_seconds']);
        $this->assertSame(['max_credits' => 3000], EngineRunExecutor::engineBudget(['max_credits' => 3000]));
    }

    public function test_row_allowance_left_in_the_search_becomes_the_pass_target(): void
    {
        $budgets = [];
        $exec = new class($budgets) extends EngineRunExecutor {
            public function __construct(private array &$seen) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner {
                $this->seen[] = $config->budget()['target_rows'];
                return new class implements OrchestratorRunner {
                    public function run(Plan $plan, string $job, ?int $deadline = null, ?callable $now = null): RunSummary {
                        return new RunSummary(0, 0, 0, 'complete', [], [], []);
                    }
                    public function onActivity(callable $cb): void {}
                    public function onIteration(callable $cb): void {}
                };
            }
        };
        $pv = new PlanVersion('p1', 'd1', 1, 1, ['queries' => ['x']], PlanStatus::Approved, [], [], [], null, null);
        $mk = fn(array $search, array $budget) => new Dataset('d1', 'w', 'n', 't', 'find x', [['name' => 'name']], [], [], $budget, [], [], DatasetStatus::Draft, [], search: $search);

        // 100 allowed, 60 already collected: this pass may add 40.
        $exec->execute($mk(['rows' => 60, 'limits' => ['max_rows' => 100]], []), $pv, fn() => null, fn() => null);
        // No search limit: the dataset budget's max_rows applies.
        $exec->execute($mk([], ['max_rows' => 80]), $pv, fn() => null, fn() => null);
        // A tighter explicit target wins.
        $exec->execute($mk(['rows' => 0, 'limits' => ['max_rows' => 100]], ['target_rows' => 25]), $pv, fn() => null, fn() => null);
        // Nothing set: unbounded (0).
        $exec->execute($mk([], []), $pv, fn() => null, fn() => null);

        $this->assertSame([40, 80, 25, 0], $budgets);
    }

    public function test_a_pass_may_spend_what_the_search_budget_leaves_never_the_saved_figure_as_its_own_cap(): void
    {
        // Seen live: the saved budget's 3,000 (the whole search's, before) capped each pass, ten passes at most.
        $mk = fn(array $search, array $budget) => new Dataset('d1', 'w', 'n', 't', 'find x', [['name' => 'name']], [], [], $budget, [], [], DatasetStatus::Draft, [], search: $search);
        $search = ['id' => 's1', 'status' => 'running', 'credits' => 5000.0, 'limits' => ['max_credits' => 3000, 'ask_credits' => 20000]];
        $this->assertSame(15000, EngineRunExecutor::passBudget($mk($search, ['max_credits' => 3000]))['max_credits'], '20,000 budget less 5,000 spent');
        // Spent: nothing to read with.
        $this->assertSame(0, EngineRunExecutor::passBudget($mk(['credits' => 20000.0] + $search, ['max_credits' => 3000]))['max_credits']);
        // No search (a run on its own): the saved budget, as before.
        $this->assertSame(3000, EngineRunExecutor::passBudget($mk([], ['max_credits' => 3000]))['max_credits']);
    }
}
