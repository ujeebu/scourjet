<?php
namespace App\Test\Support;

use App\Lib\Harvester\Domain\{CostEntry, Dataset, PlanStatus, PlanVersion, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Money\{CreditRate, CreditRates, SearchMoney};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FileCostRepository, FilePlanVersionRepository, FileRunRepository};
use App\Lib\Harvester\Service\{EngineRunExecutor, RunDispatcher, RunService, RunServiceFactory};

/**
 * A search whose credit limit decides on its AI (spec item 23), driven by the real search loop and pass coordinator, its passes
 * answered by hand (CreditLimitPasses), for the loop's tests and the browser's.
 *
 * Each pass reads 57 pages for 570 page credits (10 a page) and $0.02052 of AI ($0.00036 a page), and the person's note is
 * read as pass 1 starts, for $0.02268 of AI (an action of this search session, kept as AiActions keeps it: it never moves a
 * pass's estimate). Run 2 is estimated from run 1, as the engine measures it: 57 pages, 570 page credits and $0.0205 of AI.
 * After pass 1 the search has spent 570 page credits and $0.02052 + $0.02268 = $0.0432 of AI, and run 2 adds 570 page
 * credits and $0.0205 of AI. The scenario holds at the rate the test passes (the search's account rate, which makes those AI
 * dollars credits): its "ask me past" limit of 1,500 sits between the two counts, the page credits alone (570 + 570 = 1,140)
 * under it, and with their AI at that rate past it. A search may carry planning AI not charged yet ($planningUsd), as
 * PlanWorkflow keeps it: charged with pass 1, in its debit.
 *
 * Every pass is dispatched to a worker that has not taken it yet; run() runs the one waiting, as a worker would, and inline()
 * runs each one at once from then on.
 */
final class CreditLimitSearch
{
    /** The scenario's limits: a 1,500-credit "ask me past" limit, two runs. */
    public const LIMITS = ['ask_credits' => 1500, 'max_passes' => 2];

    private function __construct(
        public readonly RunService $svc,
        public readonly string $id,
        public readonly CreditLimitPasses $passes,
        private readonly CreditLimitDispatcher $dispatcher,
        private readonly string $storage,
    ) {}

    /**
     * The search in $storage of workspace $in, waiting before pass 1 (dispatched, not run yet): its loop's rate is $rate (null:
     * the account's balance cannot be read), its limits LIMITS with $limits over them. $review: the person started it, so it
     * waits on the plan-ready card unless the workspace starts right away and run 1 is expected under its limits. $planningUsd:
     * the AI that drafted it, not charged yet (an old record). $planningSteps: its planning charged step by step, as
     * PlanningCharge charges it (step id => its AI dollars): each a Planning line of no run and a step of stats.planning_ai,
     * open (counted by no session yet).
     *
     * @param array<string, mixed> $limits
     * @param array<string, float> $planningSteps
     */
    public static function begun(string $storage, WorkspaceContext $in, ?CreditRate $rate, array $limits = [], bool $review = false, float $planningUsd = 0.0, array $planningSteps = []): self
    {
        $rates = new class($rate) implements CreditRates {
            public function __construct(private readonly ?CreditRate $rate) {}
            public function forDataset(Dataset $ds): ?CreditRate { return $this->rate; }
        };
        $passes = new CreditLimitPasses();
        $dispatcher = new CreditLimitDispatcher();
        $svc = RunServiceFactory::fileBacked($storage, null, $passes, $dispatcher, new FileCancellationStore($storage . '/cancel'),
            null, null, new SearchMoney($storage, $rates));
        $dispatcher->svc = $svc;
        $ds = $svc->createCustomDataset($in, 'Bakeries in Porto', [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'website', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['bakeries porto'], 'entity_type' => 'place'],
            PlanStatus::Draft, [], ['verdict' => 'pass'], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($storage . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        if ($planningUsd > 0.0) {
            $svc->patchDataset($ds->id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats,
                ['planning' => ['usd' => $planningUsd, 'search' => '', 'at' => gmdate('c')]])]);
        }
        if ($planningSteps !== []) {
            $at = gmdate('Y-m-d\TH:i:s\Z');
            $cost = new FileCostRepository($storage . '/cost');
            foreach ($planningSteps as $step => $usd) {
                $cost->record(new CostEntry('ai_planning_' . $step, $ds->id, '', 'LLM', \App\Lib\Harvester\Service\BudgetLedger::PLANNING_OP, $usd * 1000.0, $at));
            }
            $svc->patchDataset($ds->id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['planning_ai' => [
                'usd' => round(array_sum($planningSteps), 8),
                'steps' => array_map(static fn(float $usd): array => ['usd' => $usd, 'at' => $at], $planningSteps)]])]);
        }
        $svc->searchLoop()->begin($ds->id, array_replace(self::LIMITS, $limits), false, $review);
        return new self($svc, $ds->id, $passes, $dispatcher, $storage);
    }

    /**
     * begun(), then the note read and pass 1 run: the search decides on run 2.
     *
     * @param array<string, mixed> $limits
     */
    public static function afterPassOne(string $storage, WorkspaceContext $in, ?CreditRate $rate, array $limits = [], float $planningUsd = 0.0): self
    {
        $s = self::begun($storage, $in, $rate, $limits, false, $planningUsd);
        $s->noteRead(0.02268);
        $s->run();
        return $s;
    }

    /** The person's note read for $usd of AI in this search session, as AiActions records it: its cost line and the session's total. */
    public function noteRead(float $usd): void
    {
        $sid = (string) ($this->svc->getDataset($this->id)->search['id'] ?? '');
        $this->svc->patchDataset($this->id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['action_ai' => ['search' => $sid, 'usd' => $usd]])]);
        (new FileCostRepository($this->storage . '/cost'))->record(new CostEntry('ai_note' . bin2hex(random_bytes(4)), $this->id, '', 'LLM', 'llm:assist:steer', $usd * 1000.0, gmdate('Y-m-d\TH:i:s\Z')));
    }

    /** The pass waiting for a worker, run as one would. */
    public function run(): void
    {
        $this->svc->executeRun(array_shift($this->dispatcher->waiting) ?? throw new \LogicException('no pass waits for a worker'));
    }

    /**
     * The pass waiting for a worker, its worker dead after reading 57 pages for 570 page credits and $0.02052 of AI, as a pass
     * writes them while it goes (its cost lines), its 3 rows stored, and no summary of its AI (summary.llmUsd): then folded as
     * a reaped pass is (afterPass). The search stops (worker_died).
     */
    public function runDied(): void
    {
        $runId = array_shift($this->dispatcher->waiting) ?? throw new \LogicException('no pass waits for a worker');
        $at = gmdate('Y-m-d\TH:i:s\Z');
        $cost = new FileCostRepository($this->storage . '/cost');
        $cost->record(new CostEntry(bin2hex(random_bytes(8)), $this->id, $runId, 'ujeebu', 'discover:page', 570.0, $at));
        $cost->record(new CostEntry(bin2hex(random_bytes(8)), $this->id, $runId, 'LLM', 'llm:tokens', 20.52, $at));
        $runs = new FileRunRepository($this->storage . '/runs');
        $run = $runs->find($runId) ?? throw new \LogicException('no such pass');
        $dead = $run->with(['status' => RunStatus::Failed, 'finishedAt' => $at, 'haltReason' => 'worker_died',
            'summary' => $run->summary + ['credits' => 570.0, 'newRows' => 3]]);
        $runs->save($dead);
        $this->svc->searchLoop()->afterPass($dead);
    }

    /** Each pass dispatched from now on runs at once. */
    public function inline(): void
    {
        $this->dispatcher->inline = true;
    }

    /** The passes waiting for a worker. */
    public function waiting(): int
    {
        return count($this->dispatcher->waiting);
    }

    public function state(): SearchState
    {
        return SearchState::fromArray($this->svc->getDataset($this->id)->search);
    }
}

/**
 * The passes of CreditLimitSearch, through the engine's own wiring up to its work (the pass coordinator hands it what a pass
 * may spend before the search asks, kept here): each reads 57 pages for 570 page credits and $0.02052 of AI (20.52 ledger
 * credits), and adds three rows.
 */
final class CreditLimitPasses extends EngineRunExecutor
{
    /** @var list<?float> what each pass was handed as the credits it may spend before the search asks */
    public array $allowances = [];
    public int $calls = 0;
    /** The pages each pass says it read (0: a pass that measured none, so no estimate reads its pages). */
    public int $pages = 57;
    private ?float $allowance = null;

    public function useApprovalAllowance(?float $credits): void
    {
        $this->allowance = $credits;
        parent::useApprovalAllowance($credits);
    }

    /** @var list<array{0: ?\App\Lib\Harvester\Money\CreditRate, 1: ?float}> what each pass was handed of its run's credit limit: the rate its AI is held at, what the limit leaves */
    public array $runLimits = [];
    /** @var array{0: ?\App\Lib\Harvester\Money\CreditRate, 1: ?float} */
    private array $runLimit = [null, null];

    public function useRunCreditLimit(?\App\Lib\Harvester\Money\CreditRate $rate, ?float $leftCredits): void
    {
        $this->runLimit = [$rate, $leftCredits];
        parent::useRunCreditLimit($rate, $leftCredits);
    }

    public function execute(Dataset $d, PlanVersion $plan, callable $onEvent, callable $onRow): array
    {
        $this->calls++;
        $this->allowances[] = $this->allowance;
        $this->runLimits[] = $this->runLimit;
        $usd = 0.02052;
        $onEvent(RunStage::Discover, 'progress', 'Reading bakery pages', 570.0, ['provider' => 'ujeebu']);
        for ($i = 0; $i < 3; $i++) {
            $onRow(['name' => "Bakery {$this->calls}-{$i}", 'website' => "https://b{$this->calls}-{$i}.example"], ['host' => 'list.example', 'url' => "https://list.example/{$this->calls}/{$i}"]);
        }
        return ['credits' => 0.0, 'stopReason' => 'complete', 'pages' => $this->pages, 'llmUsd' => $usd, 'llmCredits' => $usd * 1000.0];
    }
}

/** Keeps each pass dispatched for CreditLimitSearch::run(), or runs it at once (inline). */
final class CreditLimitDispatcher implements RunDispatcher
{
    /** @var list<string> */
    public array $waiting = [];
    public bool $inline = false;
    public ?RunService $svc = null;

    public function dispatch(string $runId): void
    {
        if ($this->inline) { $this->svc?->executeRun($runId); return; }
        $this->waiting[] = $runId;
    }
}
