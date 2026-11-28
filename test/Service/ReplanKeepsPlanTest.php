<?php
namespace App\Test\Service;

use App\Controllers\PlanCardController;
use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, SearchState, Template};
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Repository\File\{FileCostRepository, FileDatasetRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository, FileSteeringProfileRepository};
use App\Lib\Harvester\Repository\PlanVersionRepository;
use App\Lib\Harvester\Service\{AssistLog, CommandFeed, ConfigTemplateStore, DatasetSynthesizer, InlineSearchStarter, PlanChange, PlanDrafter, PlanWorkflow, RunExecutor, RunService, RunServiceFactory, SearchStarter, Workbook};
use App\Lib\Harvester\Steering\{ChangeInterpreter, SteeringProfile};
use App\Test\Support\{CommittedSwitches, SearchStates, TestDir};
use PHPUnit\Framework\TestCase;

/**
 * A failed re-plan keeps the plan the person reviewed (spec item 4). Before the first run a change plans the search again
 * (PlanWorkflow::replanWith); with change_cards on, a planning that fails gives the search back as it was (its request,
 * columns, sources and the rest of what planning writes, its search waiting on its card, its plan the reviewed one) and says
 * what failed, while the card still shows that plan; one that works leaves nothing of it behind. A change card whose re-plan
 * failed is closed with why, never left saying it plans. With the switch off the search stops as before, and the stopped
 * strip says the change could not be planned instead of "Nothing was lost". Offline: planned in this process (its synthesizer,
 * drafter and plan store scripted; or by a later worker, the test's own call), temp storage, no worker.
 */
final class ReplanKeepsPlanTest extends TestCase
{
    use CommittedSwitches;

    private const PREFIX = 'sj_replan_keeps_';

    private string $dir;
    /**
     * What planning does: synth and draft 'ok' or 'fail'; approveFails: saving a new Approved plan fails (mid-approve); inline:
     * planned in the request's own process (false: as a worker does later, the test's own planAndBegin); reading: a change's reading.
     */
    private \ArrayObject $how;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->dir = TestDir::make(self::PREFIX);
        $this->how = new \ArrayObject(['synth' => 'fail', 'draft' => 'ok', 'approveFails' => false, 'reading' => null, 'inline' => true]);
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        TestDir::remove($this->dir, self::PREFIX);
    }

    public function test_with_the_switch_on_a_failed_replan_restores_the_reviewed_search(): void
    {
        putenv(Parked::ENV . '=change_cards');
        $svc = $this->service();
        $id = SearchStates::ready($svc, $this->dir);
        $before = $svc->getDataset($id);
        [$objective, $schema, $sources] = [$before->objective, $before->schema, $before->sources];
        $planId = $svc->approvedPlan($id)->id;

        $this->assertTrue($svc->replanWith($id, 'only Maarif'), 'planned again, in this process');

        $ds = $svc->getDataset($id);
        $st = $ds->search;
        $this->assertSame([$objective, $schema, $sources, 'waiting', true, $planId, $planId],
            [$ds->objective, $ds->schema, $ds->sources, $st['status'], !empty($st['pending']['review']), $svc->approvedPlan($id)->id, $svc->getPlan($id)->id]);
        $this->assertSame('only Maarif', $ds->stats['replan_failed']['change']);
        $this->assertSame($before->search, $ds->search, 'the search as it was: the same one, waiting on its card');
        $this->assertArrayNotHasKey('replan_from', $ds->stats, 'nothing left to give back');
        $this->assertTrue($svc->canReplan($id), 'a change can be planned again');

        $wb = (new Workbook($svc))->snapshot($id)['state'];
        $this->assertSame(['reason' => "Couldn't work out how to search for this", 'change' => 'only Maarif'], $wb['replanFailed']);
        $card = PlanCardController::inline($svc, $id);
        $this->assertStringContainsString("<p class=\"msg err act\" role=\"alert\"><span>Your change could not be planned: couldn't work out how to search for this. The plan you reviewed is unchanged.</span>", html_entity_decode($card, ENT_QUOTES));
        $this->assertStringContainsString('<a class="btn ghost sm" href="#cmp-text" data-cc-fill="only Maarif" aria-label="Edit your change">Edit</a>', $card);
        $this->assertStringContainsString('<span class="pc-v" dir="auto">Casablanca</span>', $card, 'the reviewed lines');
        $this->assertStringNotContainsString('Planned again', $card);
        // Even beside a card kept from another plan (a draft made meanwhile): it never says it planned again.
        $svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['plan_card_before' => ['lines' => [], 'plan' => 'an-older-plan']])]);
        $this->assertStringNotContainsString('Planned again', PlanCardController::inline($svc, $id));

        // Proceed: the card is done with, and so is what failed.
        $svc->searchLoop()->approve($id);
        $this->assertNull((new Workbook($svc))->snapshot($id)['state']['replanFailed']);
    }

    public function test_with_the_switch_on_a_failure_after_the_new_plan_was_drafted_gives_back_the_reviewed_plan_and_columns(): void
    {
        putenv(Parked::ENV . '=change_cards');
        $svc = $this->service();
        $id = SearchStates::ready($svc, $this->dir);
        $svc->patchDataset($id, static fn(Dataset $d): array => ['budget' => array_replace($d->budget, ['plateau_patience' => 2])]);
        $before = $svc->getDataset($id);
        $planId = $svc->approvedPlan($id)->id;
        // The synthesis writes its columns and sources and a plan is drafted; approving it fails after the reviewed one was superseded.
        $this->how['synth'] = 'ok';
        $this->how['approveFails'] = true;

        $svc->replanWith($id, 'dental labs instead');

        $ds = $svc->getDataset($id);
        $this->assertSame([$before->name, $before->objective, $before->schema, $before->sources, $before->dedupKey, $before->dedupKeyUserSet, $before->search],
            [$ds->name, $ds->objective, $ds->schema, $ds->sources, $ds->dedupKey, $ds->dedupKeyUserSet, $ds->search]);
        $this->assertSame(2, $ds->budget['plateau_patience'], 'the tuning planning made is given back');
        $this->assertSame(200, $ds->budget['max_rows'], 'the person\'s own limits are as they are');
        $this->assertSame([$planId, $planId], [$svc->approvedPlan($id)->id, $svc->getPlan($id)->id]);
        $statuses = array_map(static fn(PlanVersion $p): string => $p->version . ':' . $p->status->value, (new FilePlanVersionRepository($this->dir . '/plans'))->forDataset($id));
        sort($statuses);
        $this->assertSame(['1:approved', '2:superseded'], $statuses, 'the draft made since is superseded, the reviewed plan approved again');
        $this->assertSame('dental labs instead', $ds->stats['replan_failed']['change']);
    }

    public function test_with_the_switch_on_a_replan_that_works_clears_the_snapshot(): void
    {
        putenv(Parked::ENV . '=change_cards');
        $svc = $this->service();
        $id = SearchStates::ready($svc, $this->dir);
        $svc->replanWith($id, 'only Maarif');
        $this->assertArrayHasKey('replan_failed', $svc->getDataset($id)->stats);

        $this->how['synth'] = 'ok';
        $this->assertTrue($svc->replanWith($id, 'only Maarif, add opening hours'));

        $ds = $svc->getDataset($id);
        $this->assertSame(['waiting', true, 2, 'Dental laboratories in Casablanca'], [$ds->search['status'], !empty($ds->search['pending']['review']), $svc->getPlan($id)->version, $ds->name]);
        $this->assertArrayNotHasKey('replan_from', $ds->stats);
        $this->assertArrayNotHasKey('replan_failed', $ds->stats);
        $this->assertNull((new Workbook($svc))->snapshot($id)['state']['replanFailed']);
        $this->assertStringNotContainsString('could not be planned', PlanCardController::inline($svc, $id));
    }

    public function test_with_the_switch_on_a_replan_whose_worker_died_gives_back_the_reviewed_search(): void
    {
        putenv(Parked::ENV . '=change_cards');
        $svc = $this->service();
        $id = SearchStates::ready($svc, $this->dir);
        $before = $svc->getDataset($id);
        // Planned again with a change by a worker that never came back: its planning gone stale, it is reaped.
        $svc->patchDataset($id, static fn(Dataset $d): array => ['objective' => $before->objective . '. Only Maarif',
            'search' => SearchState::fromArray($before->search)->with(['status' => 'planning', 'pending' => null,
                'planner' => ['token' => 'gone', 'pid' => 1, 'at' => \App\Lib\Clock::now() - PlanWorkflow::PLANNING_STALE_SEC - 5, 'review' => true]])->toArray(),
            'stats' => $d->stats + ['replan_from' => self::snapshotOf($before, 'only Maarif', $svc->approvedPlan($id)->id)]]);

        $this->assertTrue($svc->reapStalePlanning($id));

        $ds = $svc->getDataset($id);
        $this->assertSame([$before->objective, $before->search], [$ds->objective, $ds->search]);
        $this->assertSame(['planning_failed', 'worker_died', 'only Maarif'], [$ds->stats['replan_failed']['reason'], $ds->stats['replan_failed']['error'], $ds->stats['replan_failed']['change']]);
    }

    public function test_with_the_switch_on_a_change_cards_replan_that_fails_closes_the_card_with_why_and_edit_has_the_persons_words(): void
    {
        putenv(Parked::ENV . '=change_cards');
        $svc = $this->service();
        $said = "Your change could not be planned: couldn't work out how to search for this. The plan you reviewed is unchanged.";
        $id = SearchStates::ready($svc, $this->dir);
        $this->how['reading'] = ['request' => ['changed' => true, 'after' => 'Dental laboratories in Casablanca'], 'row_kind' => ['changed' => true, 'after' => 'dental laboratory']];
        $pc = new PlanChange($svc);
        $card = $pc->propose($id, 'dental labs instead');

        // Planned in this process: it failed before Apply answers, so Apply says why, never that it plans.
        $reply = $pc->apply($id, $card['id']);

        $ds = $svc->getDataset($id);
        $this->assertSame(['command', $said], [$reply['kind'], $reply['result']]);
        $this->assertSame(['waiting', 'Dentists in Casablanca'], [$ds->search['status'], $ds->objective], 'the request as reviewed, not the rewritten one');
        $this->assertSame('dental labs instead', $ds->stats['replan_failed']['change'], 'Edit puts back the person\'s words, never the rewritten request');
        $this->assertSame(['failed', $said], [$ds->stats['plan_change']['state'], AssistLog::answerTo($svc->assistEvents($id), $card['id'])], 'nothing of it was made');
        $this->assertSame(['command', 'This change is not open any more.'], array_values(array_intersect_key($pc->apply($id, $card['id']), ['kind' => 1, 'result' => 1])), 'not applied again');

        // Planned by a worker after Apply answered "Planning again": once it fails, the card's newest answer says why (the feed's).
        $this->how['inline'] = false;
        $other = SearchStates::ready($svc, $this->dir);
        $words = 'dental labs instead';
        $card = $pc->propose($other, $words);
        $svc->noteAssist($other, $words, $card, 0.0, 0);
        $planning = $pc->apply($other, $card['id']);
        $svc->noteAssist($other, '', $planning, 0.0, 0, $card['id']);   // as ChangeCardController keeps it
        $this->assertSame(['plan_changed', 'applied', 'planning'], [$planning['kind'], $svc->getDataset($other)->stats['plan_change']['state'], $svc->getDataset($other)->search['status']]);

        try { $svc->planAndBegin($other); } catch (\RuntimeException) {}   // the worker: recorded on the search, thrown for its caller to log

        $ds = $svc->getDataset($other);
        $this->assertSame(['waiting', 'failed'], [$ds->search['status'], $ds->stats['plan_change']['state']]);
        $wb = (new Workbook($svc))->snapshot($other)['state'];
        $answered = array_values(array_filter(CommandFeed::items($svc, $ds, $wb), static fn(array $it): bool => ($it['reply']['id'] ?? null) === $card['id']));
        $this->assertSame($said, $answered[0]['reply']['answered'] ?? null, 'the card closed with why, after a reload too');
        $this->assertSame([$said], [AssistLog::answerTo($svc->assistEvents($other), $card['id'])]);
    }

    public function test_with_the_switch_on_the_failure_is_said_only_while_the_card_shows_the_plan_given_back(): void
    {
        putenv(Parked::ENV . '=change_cards');
        $svc = $this->service();
        $failed = fn(string $id): ?array => (new Workbook($svc))->snapshot($id)['state']['replanFailed'];
        $failedAgain = function () use ($svc): string {
            $id = SearchStates::ready($svc, $this->dir);
            $svc->saveSteering($id, new SteeringProfile('', [['field' => 'name', 'contains' => 'closed']], [], [], []));
            $svc->replanWith($id, 'only Maarif');
            return $id;
        };

        // A new estimate is no edit: still said.
        $priced = $failedAgain();
        $svc->repriceReview($priced);
        $this->assertNotNull($failed($priced));

        // A change applied from its card (a column): the plan is not the one given back any more.
        $applied = $failedAgain();
        $this->assertNotNull($failed($applied));
        $this->how['reading'] = ['columns_add' => ['Email']];
        $pc = new PlanChange($svc);
        $this->assertSame('Applied. The plan shows what changed.', $pc->apply($applied, $pc->propose($applied, 'add an email')['id'])['result']);
        $this->assertNull($failed($applied), 'after a change applied');

        // A pencil edit of the plan in place (its searches), and one of the search (the place).
        $edited = $failedAgain();
        $plan = $svc->approvedPlan($edited);
        $svc->editPlanTerms($plan->id, ['dentists maarif'], (array) ($plan->body['seeds'] ?? []));
        $this->assertNull($failed($edited), 'after the searches were edited');
        $placed = $failedAgain();
        $svc->patchDataset($placed, static fn(Dataset $d): array => ['sources' => \App\Lib\Harvester\Service\PlanEdits::where($d->sources, 'Anfa, Casablanca')]);
        $this->assertNull($failed($placed), 'after the place was edited');

        // A Keep rule removed (the search's steering).
        $kept = $failedAgain();
        $svc->saveSteering($kept, new SteeringProfile('', [], [], [], []));
        $this->assertNull($failed($kept), 'after a Keep rule was removed');
    }

    public function test_with_the_switch_off_the_failure_is_said_truthfully(): void
    {
        $svc = $this->service();
        $id = SearchStates::ready($svc, $this->dir);
        $before = $svc->getDataset($id)->objective;

        $this->assertTrue($svc->replanWith($id, 'only Maarif'));

        // As release 63: stopped, its planning failed, the request with the change (Retry plans it again).
        $ds = $svc->getDataset($id);
        $this->assertSame(['stopped', 'planning_failed', 'planning_failed', $before . '. Only Maarif'], [$ds->search['status'], $ds->search['error'], $ds->search['stopReason'], $ds->objective]);
        $this->assertArrayNotHasKey('replan_from', $ds->stats);
        $this->assertArrayNotHasKey('replan_failed', $ds->stats);
        $wb = (new Workbook($svc))->snapshot($id)['state'];
        $this->assertSame(['reason' => "Couldn't work out how to search for this", 'change' => 'only Maarif'], $wb['replanFailed']);
        $strip = self::strip($wb);
        $this->assertStringContainsString("Couldn't work out how to search for this.</span> Your change could not be planned. Retry plans again with it.</p>", html_entity_decode($strip, ENT_QUOTES));
        $this->assertStringNotContainsString('Nothing was lost', $strip);

        // A planning failure that is no re-plan's says what it always said, even with an older card kept from a re-plan.
        $other = SearchStates::ready($svc, $this->dir);
        $svc->patchDataset($other, static fn(Dataset $d): array => ['stats' => $d->stats + ['plan_card_before' => ['lines' => [], 'plan' => 'an-older-plan']],
            'search' => SearchState::fromArray($d->search)->with(['status' => 'planning', 'pending' => null, 'planner' => ['token' => null, 'pid' => null, 'at' => \App\Lib\Clock::now(), 'review' => true]])->toArray()]);
        try { $svc->planAndBegin($other); } catch (\RuntimeException) {}   // recorded on the search, and thrown for its caller to log
        $wb = (new Workbook($svc))->snapshot($other)['state'];
        $this->assertSame(['stopped', null], [$wb['status'], $wb['replanFailed']]);
        $this->assertStringContainsString('Nothing was lost. Retry tries again.', self::strip($wb));

        // Retry plans again with the change: once it is planned, nothing of the failure is left.
        $this->how['synth'] = 'ok';
        $svc->retryPlanning($id);
        $ds = $svc->getDataset($id);
        $this->assertSame('waiting', $ds->search['status']);
        $this->assertArrayNotHasKey('replanning', $ds->stats);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** The service on the test's storage, planned in this process with the scripted synthesizer, drafter and plan store. */
    private function service(): RunService
    {
        $how = $this->how;
        $synth = new class($how) implements DatasetSynthesizer {
            public function __construct(private readonly \ArrayObject $how) {}
            public function synthesize(string $prompt, ?Template $hint, array $requiredColumns = [], ?string $location = null): array
            {
                if ($this->how['synth'] !== 'ok') { throw new \RuntimeException('the synthesis could not be made'); }
                return ['name' => 'Dental laboratories in Casablanca', 'objective' => $prompt,
                    'schema' => [['name' => 'lab', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'string']],
                    'sources' => ['mode' => 'search', 'location' => 'Maarif, Casablanca'], 'providers' => [], 'dedupKey' => ['lab'], 'budget' => ['plateau_patience' => 5]];
            }
        };
        $drafter = new class($how) implements PlanDrafter {
            public function __construct(private readonly \ArrayObject $how) {}
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array
            {
                if ($this->how['draft'] !== 'ok') { throw new \RuntimeException('the plan could not be drafted'); }
                return ['queries' => ['dental laboratory casablanca'], 'seeds' => [], 'entity_type' => 'dental laboratory'];
            }
        };
        $plans = new class(new FilePlanVersionRepository($this->dir . '/plans'), $how) implements PlanVersionRepository {
            public function __construct(private readonly FilePlanVersionRepository $inner, private readonly \ArrayObject $how) {}
            public function save(PlanVersion $p): void
            {
                if ($this->how['approveFails'] && $p->status === PlanStatus::Approved && $p->version > 1) { throw new \RuntimeException('the plan could not be saved'); }
                $this->inner->save($p);
            }
            public function find(string $id): ?PlanVersion { return $this->inner->find($id); }
            public function forDataset(string $datasetId): array { return $this->inner->forDataset($datasetId); }
        };
        $reader = new class($how) implements Llm {
            public function __construct(private readonly \ArrayObject $how) {}
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                $part = ['changed' => false, 'after' => ''];
                return array_replace(['request' => $part, 'row_kind' => $part, 'row_criteria' => $part, 'where' => $part, 'conditions' => [], 'columns_add' => [],
                    'columns_remove' => [], 'searches_drop' => [], 'searches_add' => [], 'site_searches_drop' => [], 'rows_only' => false, 'unchanged_why' => ''],
                    (array) ($this->how['reading'] ?? throw new \RuntimeException('no answer')));
            }
        };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = null;
        $planner = new class($how, static function () use (&$svc): RunService { return $svc; }) implements SearchStarter {
            public function __construct(private readonly \ArrayObject $how, private readonly \Closure $svc) {}
            public function dispatch(string $datasetId): void { if ($this->how['inline']) { (new InlineSearchStarter($this->svc))->dispatch($datasetId); } }
        };
        $svc = RunServiceFactory::compose(
            templates: new ConfigTemplateStore(),
            datasets: new FileDatasetRepository($this->dir . '/datasets'),
            plans: $plans,
            runs: new FileRunRepository($this->dir . '/runs'),
            runEvents: new FileRunEventRepository($this->dir . '/events'),
            rows: new FileRowRepository($this->dir . '/rows'),
            drafter: $drafter,
            executor: $exec,
            costRepo: new FileCostRepository($this->dir . '/cost'),
            synthesizer: $synth,
            lockDir: $this->dir . '/locks',
            steering: new FileSteeringProfileRepository($this->dir . '/steering'),
            searchStarter: $planner,
            changeInterpreter: new ChangeInterpreter($reader, 'test-model'),
        );
        return $svc;
    }

    /** The stopped strip of the search's state (_state, region strip). @param array<string, mixed> $wb */
    private static function strip(array $wb): string
    {
        return (static function (array $wb): string { $region = 'strip'; ob_start(); include dirname(__DIR__, 2) . '/app/Views/dataset/_state.tpl.php'; return (string) ob_get_clean(); })($wb);
    }

    /** What replanWith keeps of $ds before it plans again with $change (with the switch on). @return array<string, mixed> */
    private static function snapshotOf(Dataset $ds, string $change, string $plan): array
    {
        return ['objective' => $ds->objective, 'name' => $ds->name, 'schema' => $ds->schema, 'sources' => $ds->sources, 'providers' => $ds->providers,
            'dedupKey' => $ds->dedupKey, 'dedupKeyUserSet' => $ds->dedupKeyUserSet, 'budget' => $ds->budget, 'search' => $ds->search, 'plan' => $plan,
            'plans' => [$plan => 'approved'], 'change' => $change, 'at' => gmdate('c')];
    }
}
