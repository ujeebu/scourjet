<?php
namespace App\Test\Service;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Llm\{Llm, ModelPrices, SpendProbe, Usage};
use App\Lib\Harvester\Money\{ActiveSpendGuard, CreditRate, SearchMoney, SpendGuard};
use App\Lib\Harvester\Policy\{ContentCheck, ContentChecks, ContentPolicy, PolicyCheck, Verdict};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository, FileRunRepository};
use App\Lib\Harvester\Service\{AppliedChange, NoChangeWords, PlanCard, PlanChange, PlanChangeRecords, RunDispatcher, RunExecutor, RunService, RunServiceFactory, SearchStarter, Workbook};
use App\Test\Production\TempDir;
use App\Test\Support\{FakePolicyLlm, SearchStates};
use PHPUnit\Framework\TestCase;

/**
 * PlanChange (spec item 3): a change in the person's words read against the plan (one scripted AI answer: the change's
 * schema has searches_drop), shown as the card's lines before and after, kept open until the person answers, and made only
 * on Apply: a new plan version, before or after a run, the search going on by its state. A reading is held to what the
 * plan has; a change that changes nothing says so and why; a new kind of row after a run needs a new search; the plan
 * read against must still be the plan. Offline: a scripted model, temp storage, no worker.
 */
final class PlanChangeTest extends TestCase
{
    private const PREFIX = 'sj_planchange_';
    private const AI_DOWN_SAID = 'I could not read your change: the AI did not answer. The plan is as you reviewed it. Try again.';

    private string $dir;
    private RunService $svc;
    private PlanChange $pc;
    /** The model's next answer to a change's reading (null: it does not answer), and what each reading was told. */
    private \ArrayObject $ai;
    private object $starter;

    protected function setUp(): void
    {
        $this->dir = TempDir::make(self::PREFIX);
        $this->ai = new \ArrayObject(['answer' => null, 'told' => [], 'calls' => 0, 'guard' => false, 'usage' => null, 'meanwhile' => null]);
        $this->build();
    }

    protected function tearDown(): void
    {
        ContentChecks::install(null);
        ActiveSpendGuard::set(null);
        TempDir::remove($this->dir, self::PREFIX);
    }

    /** The service on the test's storage, its model scripted (a change's reading, else the steering shape), with $money's guards. */
    private function build(?SearchMoney $money = null): void
    {
        $ai = $this->ai;
        $llm = new class($ai) implements Llm {
            public function __construct(private readonly \ArrayObject $ai) {}
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                if (!isset($schema['properties']['searches_drop'])) {
                    return ['guidance' => '', 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []];
                }
                $this->ai['calls']++;
                $this->ai['told'] = [...$this->ai['told'], (string) (end($messages)['content'] ?? '')];
                // Whether a spend guard was set for the call, and (with a usage) what the API reports it used, as the AI client counts it.
                $this->ai['guard'] = ActiveSpendGuard::get() !== null;
                if ($this->ai['usage'] instanceof Usage) { SpendProbe::add((string) ($opts['model'] ?? ''), $this->ai['usage']); }
                // What happens while the model reads (a second request from the page), once.
                if (($f = $this->ai['meanwhile']) instanceof \Closure) { $this->ai['meanwhile'] = null; $f(); }
                $answer = $this->ai['answer'];
                if ($answer === null) { throw new \RuntimeException('no answer'); }
                return $answer;
            }
        };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $this->starter = new class implements SearchStarter {
            public array $started = [];
            public function dispatch(string $datasetId): void { $this->started[] = $datasetId; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->dir, $llm, $exec, $dispatcher, new FileCancellationStore($this->dir . '/cancel'),
            searchStarter: $this->starter, money: $money);
        $this->pc = new PlanChange($this->svc);
    }

    /** The model's answer to a change, every part unchanged unless $over says. */
    private function answers(array $over): void
    {
        $part = ['changed' => false, 'after' => ''];
        $this->ai['answer'] = array_replace(['request' => $part, 'row_kind' => $part, 'row_criteria' => $part, 'where' => $part, 'conditions' => [],
            'columns_add' => [], 'columns_remove' => [], 'searches_drop' => [], 'searches_add' => [], 'site_searches_drop' => [], 'rows_only' => false,
            'unchanged_why' => ''], $over);
    }

    private static function changed(string $after): array { return ['changed' => true, 'after' => $after]; }

    /** The proposal's change lines named $what. @return list<array<string, mixed>> */
    private static function lines(array $r, string $what): array
    {
        return array_values(array_filter($r['changes'], static fn(array $c): bool => $c['what'] === $what));
    }

    private static function state(RunService $svc, string $id): array { return (array) $svc->getDataset($id)->search; }

    public function test_a_change_before_the_first_run_is_a_card_and_nothing_changes_until_apply(): void
    {
        $id = SearchStates::ready($this->svc, $this->dir);
        $planBefore = $this->svc->approvedPlan($id);
        $estBefore = (float) self::state($this->svc, $id)['pending']['est_credits'];
        $this->answers(['where' => self::changed('Maarif, Casablanca'), 'columns_add' => ['Opening hours'], 'searches_drop' => [3, 4],
            'searches_add' => ['dentists maarif casablanca']]);
        $where = fn(array $r) => array_values(array_filter($r['changes'], fn($c) => $c['what'] === 'Where'))[0];

        $r = $this->pc->propose($id, 'only Maarif, add opening hours');

        $this->assertSame(['proposal', 'How I read your change', ['apply', 'edit', 'skip']], [$r['kind'], $r['summary'], $r['actions']]);
        $this->assertMatchesRegularExpression('/^chg_[0-9a-f]{12}$/', $r['id']);
        $this->assertSame(['Columns', 'Where', 'Searches'], array_column($r['changes'], 'what'), 'the card\'s order; Keep\'s place rule only restates Where');
        $this->assertSame(['Casablanca', 'Maarif, Casablanca'], [$where($r)['from'], $where($r)['to']]);
        $this->assertSame(['', 'Opening hours added'], [self::lines($r, 'Columns')[0]['from'], self::lines($r, 'Columns')[0]['to']]);
        $this->assertSame('2 searches replaced by 1', self::lines($r, 'Searches')[0]['to']);
        $this->assertSame(['Removed: cabinet dentaire casablanca', 'Removed: orthodontiste casablanca', 'Added: dentists maarif casablanca'], self::lines($r, 'Searches')[0]['detail']);
        $this->assertSame(['', 'Apply', 'only Maarif, add opening hours'], [$r['note'], $r['apply_label'], $r['fill']]);
        $this->assertSame($planBefore->id, $this->svc->approvedPlan($id)->id, 'nothing changed yet');
        $this->assertSame('Casablanca', PlanCard::where($this->svc->getDataset($id)->sources));
        $this->assertSame(['open', 1], [$this->svc->getDataset($id)->stats['plan_change']['state'], $this->svc->getDataset($id)->stats['plan_change']['run']]);
        $this->assertStringContainsString("SEARCHES (6):\n[0] dentists casablanca", $this->ai['told'][0], 'the plan told, its searches numbered');

        $applied = $this->pc->apply($id, $r['id']);

        $this->assertSame(['command', 'Applied. The plan shows what changed.'], [$applied['kind'], $applied['result']]);
        $plan = $this->svc->approvedPlan($id);
        $this->assertSame([$planBefore->version + 1, 'change'], [$plan->version, $plan->provenance['source']]);
        $this->assertSame(PlanStatus::Superseded, $this->svc->planVersion($planBefore->id)->status);
        $this->assertSame(['dentists casablanca', 'dentiste casablanca', 'site:pagesjaunes.ma dentiste casablanca', 'dental clinic casablanca', 'dentists maarif casablanca'], $plan->body['queries']);
        $ds = $this->svc->getDataset($id);
        $this->assertSame('Maarif, Casablanca', PlanCard::where($ds->sources));
        $this->assertSame(['Maarif, Casablanca', 'caller'], [$ds->sources['serp_location'], $ds->sources['location_source']]);
        $this->assertContains('Opening hours', array_column($ds->schema, 'name'));
        $this->assertSame('waiting', $ds->search['status'], 'back on its plan card, repriced');
        // Repriced for the new plan: its estimate is the new version's (5 searches and a seed), the card's rows its supply.
        $this->assertSame((float) $this->svc->firstPassEstimate($id)['credits'], (float) $ds->search['pending']['est_credits']);
        $this->assertNotSame($estBefore, (float) $ds->search['pending']['est_credits']);
        $this->assertSame(['min' => 48, 'max' => 120], $plan->feasibility['supplyRange']);
        $ready = (new Workbook($this->svc))->snapshot($id)['state']['ready'];
        $this->assertStringStartsWith('48 to 120 rows expected', $ready['estimate']['rows'], 'the card says the new plan\'s rows (PlanEstimator)');
        $kept = $ds->stats[AppliedChange::KEY];
        $this->assertSame([$planBefore->id, $plan->id, 1, ['Columns', 'Where', 'Searches']], [$kept['from_plan'], $kept['to_plan'], $kept['run'], array_column($kept['changes'], 'what')]);
        $this->assertSame('applied', $ds->stats['plan_change']['state']);
    }

    public function test_after_a_run_apply_makes_the_plan_for_the_next_run_and_waits_for_proceed(): void
    {
        $id = SearchStates::done($this->svc, $this->dir, 12, 4, ['request' => 'Remote PHP jobs',
            'conditions' => ["require or prefer a master's degree", 'can accept a Canadian or Moroccan national'],
            'queries' => ['remote php jobs', 'remote php jobs canada', 'remote php jobs morocco', 'remote php developer canada or morocco', 'remote php master degree'],
            'extraColumns' => [['name' => 'accepted_nationalities', 'type' => 'string']]]);
        $this->answers(['request' => self::changed("Remote PHP jobs that require or prefer a master's degree"),
            'conditions' => [['what' => 'Nationality', 'before' => 'Canada or Morocco', 'after' => 'any country']],
            'columns_remove' => ['accepted_nationalities'], 'searches_drop' => [1, 2, 3]]);

        $r = $this->pc->propose($id, 'Now remove the Canadian or Moroccan national constraints and run again');

        $this->assertSame(['Nationality', 'Columns', 'Searches'], array_column($r['changes'], 'what'));
        $this->assertSame(['Canada or Morocco', 'any country'], [$r['changes'][0]['from'], $r['changes'][0]['to']]);
        $this->assertSame(['Accepted nationalities removed', '3 removed'], [self::lines($r, 'Columns')[0]['to'], self::lines($r, 'Searches')[0]['to']]);
        $this->assertSame(2, $this->svc->getDataset($id)->stats['plan_change']['run']);

        $applied = $this->pc->apply($id, $r['id']);

        $this->assertSame('Applied. The plan for run 2 is below. Nothing runs until you proceed.', $applied['result']);
        $st = self::state($this->svc, $id);
        $this->assertSame(['waiting', true, 2], [$st['status'], !empty($st['pending']['review']), $this->svc->getDataset($id)->stats['plan_change_applied']['run']]);
        $this->assertCount(1, $this->svc->runs($id), 'nothing ran');
        $ds = $this->svc->getDataset($id);
        $this->assertSame("Remote PHP jobs that require or prefer a master's degree", $ds->objective);
        $this->assertNotContains('accepted_nationalities', array_column($ds->schema, 'name'));
        $this->assertSame(['remote php jobs', 'remote php master degree'], $this->svc->approvedPlan($id)->body['queries']);
    }

    public function test_a_reading_is_held_to_what_the_plan_has(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Companies hiring PHP developers', [
            ['name' => 'company', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'website', 'type' => 'string']]);
        $id = $ds->id;
        $this->approve($id, ['queries' => ['q zero', 'q one', 'q two'], 'inputs' => [['site' => 'jobs.example', 'search' => ['q' => 'php']],
            ['query' => 'php jobs', 'params' => ['search_type' => 'jobs']]], 'entity_type' => 'company']);
        $this->svc->searchLoop()->begin($id, [], false, true);
        // A search not in the plan (7), the identity column and an unknown one, site search 9 of 2, and every search.
        $this->answers(['searches_drop' => [0, 1, 2, 7], 'columns_remove' => ['company', 'Unknown column'], 'site_searches_drop' => [9]]);

        $r = $this->pc->propose($id, 'drop everything');

        $this->assertStringContainsString("SITE SEARCHES (2):\n[0] jobs.example: q=php\n[1] php jobs (search_type=jobs)", $this->ai['told'][0]);
        $this->assertSame([], array_filter($r['changes'], fn($c) => $c['what'] === 'Columns'));
        $this->assertSame([], self::lines($r, 'Sites'), 'no site search is named by 9 of 2');
        $searches = self::lines($r, 'Searches');
        $this->assertCount(1, $searches);
        $this->assertSame('2 removed', $searches[0]['to']);
        foreach ($searches[0]['detail'] as $d) {
            $this->assertContains((string) preg_replace('/^(Removed|Added): /', '', $d), ['q zero', 'q one', 'q two'], 'only the plan\'s own searches are named');
        }
        $this->assertSame('Company stays: the search needs it to tell rows apart.', $r['note']);

        $this->pc->apply($id, $r['id']);

        $plan = $this->svc->approvedPlan($id);
        $this->assertSame(['q zero'], $plan->body['queries'], 'dropping every search leaves the plan\'s first');
        $this->assertCount(2, $plan->body['inputs'], 'no input is dropped by a number the plan has not');
        $this->assertSame(['company', 'website'], array_column($this->svc->getDataset($id)->schema, 'name'), 'the identity column is kept');
    }

    public function test_while_a_run_goes_on_a_change_is_not_applied_and_once_it_ends_it_is(): void
    {
        $id = SearchStates::running($this->svc, $this->dir);
        $state = SearchState::fromArray(self::state($this->svc, $id));   // its last run is run 2 (two at most): the search is done after it
        $this->svc->updateDataset($id, ['search' => $state->with(['limits' => array_replace($state->limits, ['max_passes' => 2])])->toArray()]);
        $live = array_values(array_filter($this->svc->runs($id), static fn($r): bool => $r->status === RunStatus::Running))[0];
        [$before, $plan] = [$this->svc->getDataset($id), $this->svc->approvedPlan($id)];
        $this->answers(['columns_add' => ['Opening hours'], 'where' => self::changed('Maarif')]);

        $r = $this->pc->propose($id, 'add opening hours, only Maarif');

        $this->assertSame(['How I read your change', ['Columns', 'Where'], ['edit', 'skip'], 'You can apply this when run 2 ends.'],
            [$r['summary'], array_column($r['changes'], 'what'), $r['actions'], $r['note']], 'the preview, Edit and Skip; Apply when the run ends');
        // An Apply sent all the same changes nothing, and says when it can be applied.
        $this->assertSame('You can apply this when run 2 ends.', $this->pc->apply($id, $r['id'])['result']);
        $during = $this->svc->getDataset($id);
        $this->assertSame([$before->objective, $before->schema, $before->sources], [$during->objective, $during->schema, $during->sources]);
        $this->assertSame([$plan->id, $live->planVersionId], [$this->svc->approvedPlan($id)->id, $this->svc->getRun($live->id)->planVersionId]);
        $this->assertSame('open', $during->stats['plan_change']['state']);
        $this->assertArrayNotHasKey('plan_change_applied', $during->stats);
        $this->assertSame($r, $this->pc->current($id, $r), 'still not offered while the run goes on');

        // Run 2 ends: Apply is offered again, and makes the plan of run 3.
        (new FileRunRepository($this->dir . '/runs'))->save($this->svc->getRun($live->id)->with(['status' => RunStatus::Complete, 'finishedAt' => gmdate('Y-m-d\TH:i:s\Z')]));
        $this->svc->searchLoop()->afterPass($this->svc->getRun($live->id));
        $now = $this->pc->current($id, $r);
        $this->assertSame([['apply', 'edit', 'skip'], ''], [$now['actions'], $now['note']]);

        $this->assertSame('Applied. The plan for run 3 is below. Nothing runs until you proceed.', $this->pc->apply($id, $r['id'])['result']);
        $v2 = $this->svc->approvedPlan($id);
        $ds = $this->svc->getDataset($id);
        $this->assertSame([2, 'change', 'Maarif'], [$v2->version, $v2->provenance['source'], PlanCard::where($ds->sources)]);
        $this->assertContains('Opening hours', array_column($ds->schema, 'name'));
        $this->assertSame([$plan->id, $v2->id, 3], [$ds->stats['plan_change_applied']['from_plan'], $ds->stats['plan_change_applied']['to_plan'], $ds->stats['plan_change_applied']['run']]);
        $this->assertSame($live->planVersionId, $this->svc->getRun($live->id)->planVersionId, 'run 2 kept the plan it ran');
    }

    public function test_after_a_pause_a_change_waits_for_the_runs_end_filters_too(): void
    {
        $id = SearchStates::running($this->svc, $this->dir);
        $live = array_values(array_filter($this->svc->runs($id), static fn($r): bool => $r->status === RunStatus::Running))[0];
        $plan = $this->svc->approvedPlan($id);
        // Paused: run 2 halted, its end filters handed to a process of their own and not run yet.
        $runs = new FileRunRepository($this->dir . '/runs');
        $runs->save($live->with(['status' => RunStatus::Halted, 'haltReason' => 'paused', 'finishedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'summary' => $live->summary + ['endFilters' => ['state' => 'pending', 'kind' => 'stop', 'attempts' => 0]]]));
        $this->svc->updateDataset($id, ['search' => SearchState::fromArray(self::state($this->svc, $id))->with(['status' => 'paused'])->toArray()]);
        $this->answers(['columns_add' => ['Email']]);

        $r = $this->pc->propose($id, 'add an email');

        $this->assertSame([['edit', 'skip'], 'You can apply this when run 2 ends.'], [$r['actions'], $r['note']]);
        $this->assertSame('You can apply this when run 2 ends.', $this->pc->apply($id, $r['id'])['result']);
        $this->assertSame($plan->id, $this->svc->approvedPlan($id)->id);
        $this->assertNotContains('Email', array_column($this->svc->getDataset($id)->schema, 'name'));
        $this->assertSame(['edit', 'skip'], $this->pc->current($id, $r)['actions']);

        // Its filters done, no run goes on: Apply is offered and makes it, for the next run.
        $runs->save($this->svc->getRun($live->id)->with(['summary' => array_replace($this->svc->getRun($live->id)->summary, ['endFilters' => ['state' => 'done', 'kind' => 'stop']])]));
        $this->assertSame(['apply', 'edit', 'skip'], $this->pc->current($id, $r)['actions']);
        $this->assertSame('Applied. Run 3 uses the new plan when it starts.', $this->pc->apply($id, $r['id'])['result']);
        $this->assertContains('Email', array_column($this->svc->getDataset($id)->schema, 'name'));
        $this->assertSame(2, $this->svc->approvedPlan($id)->version);
    }

    public function test_a_plan_changed_since_the_reading_is_never_applied_over_and_read_it_again_reads_it_afresh(): void
    {
        // A column changed in Setup after the reading.
        $id = SearchStates::done($this->svc, $this->dir);
        $plan = $this->svc->approvedPlan($id);
        $this->answers(['columns_add' => ['Opening hours']]);
        $r = $this->pc->propose($id, 'add opening hours');
        $this->svc->updateDataset($id, ['schema' => [...$this->svc->getDataset($id)->schema, ['name' => 'fax', 'type' => 'string']]]);

        $changed = $this->pc->apply($id, $r['id']);

        $this->assertSame(['proposal', $r['id'], 'The plan changed since I read your change.', ['again', 'edit', 'skip'], 'add opening hours'],
            [$changed['kind'], $changed['id'], $changed['summary'], $changed['actions'], $changed['fill']]);
        $this->assertSame($plan->id, $this->svc->approvedPlan($id)->id, 'nothing applied');
        $this->assertNotContains('Opening hours', array_column($this->svc->getDataset($id)->schema, 'name'));
        $this->assertSame(['replaced', $changed], [$this->svc->getDataset($id)->stats['plan_change']['state'], $this->pc->current($id, $r)]);

        $calls = $this->ai['calls'];
        $fresh = $this->pc->again($id, $r['id']);
        $this->assertSame([$calls + 1, 'proposal', ['apply', 'edit', 'skip']], [$this->ai['calls'], $fresh['kind'], $fresh['actions']], 'a reading of its own');
        $this->assertNotSame($r['id'], $fresh['id']);
        $this->assertStringContainsString('COLUMNS: name, phone, website, address, fax', end($this->ai['told']), 'read against the plan as it is');
        $this->assertStringStartsWith('Applied.', $this->pc->apply($id, $fresh['id'])['result']);
        $this->assertSame(['name', 'phone', 'website', 'address', 'fax', 'Opening hours'], array_column($this->svc->getDataset($id)->schema, 'name'));
        $this->assertSame('This change is not open any more.', $this->pc->again($id, $r['id'])['result']);

        // A search a proposal added after the reading.
        $other = SearchStates::done($this->svc, $this->dir);
        $this->answers(['columns_add' => ['Email']]);
        $r = $this->pc->propose($other, 'add an email');
        $this->svc->patchDataset($other, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['proposals' => [
            ['id' => 'cccccccccccc', 'kind' => 'add_query', 'query' => 'dentists anfa', 'label' => '', 'why' => '', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z']]])]);
        $this->svc->answerProposals($other, ['cccccccccccc']);
        $v2 = $this->svc->approvedPlan($other);

        $this->assertSame('The plan changed since I read your change.', $this->pc->apply($other, $r['id'])['summary']);
        $this->assertSame([$v2->id, ['dentists casablanca', 'dentists anfa']], [$this->svc->approvedPlan($other)->id, $v2->body['queries']]);
        $this->assertNotContains('Email', array_column($this->svc->getDataset($other)->schema, 'name'));
        $this->assertSame('Skipped. The plan is as it was.', $this->pc->skip($other, $r['id'])['result'], 'Skip stays offered');
        $this->assertSame($v2->id, $this->svc->approvedPlan($other)->id);
    }

    public function test_a_column_made_unique_or_given_the_rows_identity_since_the_reading_is_a_change_since(): void
    {
        // Setup ticks Website as Unique (the duplicate key) after a reading that removes it: the same columns, another plan.
        $id = SearchStates::done($this->svc, $this->dir);
        $plan = $this->svc->approvedPlan($id);
        $this->answers(['columns_remove' => ['website']]);
        $r = $this->pc->propose($id, 'drop the website column');
        $this->assertSame([['Columns', 'Website removed']], array_map(static fn(array $c): array => [$c['what'], $c['to']], $r['changes']));
        $this->svc->updateDataset($id, ['dedupKey' => ['website'], 'dedupKeyUserSet' => true]);

        $reply = $this->pc->apply($id, $r['id']);

        $this->assertSame(['The plan changed since I read your change.', ['again', 'edit', 'skip']], [$reply['summary'], $reply['actions']]);
        $ds = $this->svc->getDataset($id);
        $this->assertSame([['name', 'phone', 'website', 'address'], $plan->id], [array_column($ds->schema, 'name'), $this->svc->approvedPlan($id)->id]);
        $this->assertArrayNotHasKey('plan_change_applied', $ds->stats, 'no record says a column was removed');

        // Before run 1, the row's identity given to the phone number in Setup: the same.
        $ready = SearchStates::ready($this->svc, $this->dir);
        $this->answers(['columns_remove' => ['phone_number']]);
        $r = $this->pc->propose($ready, 'drop the phone number');
        $this->assertSame('Phone number removed', $r['changes'][0]['to']);
        $schema = array_map(static fn(array $f): array => $f['name'] === 'phone_number' ? $f + ['role' => 'identity'] : $f, array_values($this->svc->getDataset($ready)->schema));
        $this->svc->updateDataset($ready, ['schema' => $schema]);
        $this->assertSame('The plan changed since I read your change.', $this->pc->apply($ready, $r['id'])['summary']);
        $this->assertContains('phone_number', array_column($this->svc->getDataset($ready)->schema, 'name'));
    }

    public function test_read_it_again_twice_reads_once_and_a_reading_that_fails_leaves_the_card_as_it_was(): void
    {
        $id = SearchStates::done($this->svc, $this->dir);
        $this->answers(['columns_add' => ['Opening hours']]);
        $r = $this->pc->propose($id, 'add opening hours');
        $this->svc->updateDataset($id, ['schema' => [...$this->svc->getDataset($id)->schema, ['name' => 'fax', 'type' => 'string']]]);
        $this->assertSame('The plan changed since I read your change.', $this->pc->apply($id, $r['id'])['summary']);

        // The AI does not answer: the card is as it was, to read again.
        $this->ai['answer'] = null;
        $prev = ini_set('error_log', $this->dir . '/error.log');
        try { $failed = $this->pc->again($id, $r['id']); } finally { ini_set('error_log', (string) $prev); }
        $this->assertSame(self::AI_DOWN_SAID, $failed['result']);
        $this->assertSame(['replaced', $r['id']], [$this->svc->getDataset($id)->stats['plan_change']['state'], $this->svc->getDataset($id)->stats['plan_change']['id']]);

        // Pressed twice: the second, while the first is with the model, asks nothing.
        $this->answers(['columns_add' => ['Opening hours']]);
        $calls = $this->ai['calls'];
        $second = null;
        $pc = $this->pc;
        $this->ai['meanwhile'] = function () use ($pc, $id, $r, &$second): void { $second = $pc->again($id, $r['id']); };
        $first = $this->pc->again($id, $r['id']);
        $this->assertSame(1, $this->ai['calls'] - $calls, 'one reading for one card');
        $this->assertSame(['command', 'Your change is being read again.'], [$second['kind'], $second['result']]);
        $this->assertSame(['proposal', $first['id'], 'open'], [$first['kind'], $this->svc->getDataset($id)->stats['plan_change']['id'], $this->svc->getDataset($id)->stats['plan_change']['state']]);
        $this->assertSame('This change is not open any more.', $this->pc->again($id, $r['id'])['result']);
    }

    public function test_a_suggestion_the_self_check_leaves_at_a_runs_end_is_no_change_to_the_plan(): void
    {
        $id = SearchStates::running($this->svc, $this->dir);
        $state = SearchState::fromArray(self::state($this->svc, $id));
        $this->svc->updateDataset($id, ['search' => $state->with(['limits' => array_replace($state->limits, ['max_passes' => 2])])->toArray()]);
        $live = array_values(array_filter($this->svc->runs($id), static fn($r): bool => $r->status === RunStatus::Running))[0];
        $this->answers(['columns_add' => ['Email']]);
        $r = $this->pc->propose($id, 'add an email');
        $calls = $this->ai['calls'];
        // At its end the self-check proposes a search (change_cards: it waits for the person), then the run is folded.
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['proposals' => [
            ['id' => 'dddddddddddd', 'kind' => 'add_query', 'query' => 'dentists anfa', 'label' => '', 'why' => '', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z']]])]);
        (new FileRunRepository($this->dir . '/runs'))->save($this->svc->getRun($live->id)->with(['status' => RunStatus::Complete, 'finishedAt' => gmdate('Y-m-d\TH:i:s\Z')]));
        $this->svc->searchLoop()->afterPass($this->svc->getRun($live->id));

        $this->assertSame('Applied. The plan for run 3 is below. Nothing runs until you proceed.', $this->pc->apply($id, $r['id'])['result']);
        $this->assertContains('Email', array_column($this->svc->getDataset($id)->schema, 'name'));
        $this->assertSame([$calls, ['dddddddddddd']], [$this->ai['calls'], array_column($this->svc->openProposals($id), 'id')], 'no second reading; the suggestion still waits');
    }

    public function test_a_run_that_starts_while_apply_is_checked_leaves_the_change_open_and_unwritten(): void
    {
        $id = SearchStates::done($this->svc, $this->dir);
        $plan = $this->svc->approvedPlan($id);
        $this->answers(['columns_add' => ['Opening hours']]);
        $r = $this->pc->propose($id, 'add opening hours');
        // While Apply's content check is with the model, run 2 starts (the weekly repeat, Find more in another tab).
        $dir = $this->dir;
        $svc = $this->svc;
        ContentChecks::install(new class($svc, $id, $dir) implements ContentCheck {
            public function __construct(private RunService $svc, private string $id, private string $dir) {}
            public function check(string $surface, array $text, array $context = []): ?Verdict
            {
                $one = $this->svc->runs($this->id)[0];
                (new FileRunRepository($this->dir . '/runs'))->save(new \App\Lib\Harvester\Domain\Run(bin2hex(random_bytes(8)), $this->id, $one->planVersionId, 2,
                    RunStatus::Running, gmdate('Y-m-d\TH:i:s\Z'), null, ['search_id' => $one->summary['search_id'] ?? ''], null));
                return null;
            }
        });

        $reply = $this->pc->apply($id, $r['id']);

        $this->assertSame(['command', 'You can apply this when run 2 ends.'], [$reply['kind'], $reply['result']]);
        $ds = $this->svc->getDataset($id);
        $this->assertSame(['open', $plan->id], [$ds->stats['plan_change']['state'], $this->svc->approvedPlan($id)->id]);
        $this->assertNotContains('Opening hours', array_column($ds->schema, 'name'));
    }

    public function test_an_apply_during_a_run_says_when_even_after_a_suggestion_came_mid_run(): void
    {
        $id = SearchStates::running($this->svc, $this->dir);
        $this->answers(['columns_add' => ['Email']]);
        $r = $this->pc->propose($id, 'add an email');
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['proposals' => [
            ['id' => 'eeeeeeeeeeee', 'kind' => 'add_query', 'query' => 'dentists anfa', 'label' => '', 'why' => '', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z']]])]);

        $this->assertSame('You can apply this when run 2 ends.', $this->pc->apply($id, $r['id'])['result'], 'the run first, before what changed');
        $this->assertSame('open', $this->svc->getDataset($id)->stats['plan_change']['state']);
        // Even with the plan changed meanwhile (a column added in Setup): when it can be applied is said first.
        $this->svc->updateDataset($id, ['schema' => [...$this->svc->getDataset($id)->schema, ['name' => 'fax', 'type' => 'string']]]);
        $this->assertSame('You can apply this when run 2 ends.', $this->pc->apply($id, $r['id'])['result']);
        $this->assertSame('open', $this->svc->getDataset($id)->stats['plan_change']['state']);
    }

    public function test_apply_twice_or_after_the_plan_changed_makes_one_version(): void
    {
        $id = SearchStates::ready($this->svc, $this->dir);
        $this->answers(['columns_add' => ['Opening hours']]);
        $r = $this->pc->propose($id, 'add opening hours');
        $this->pc->apply($id, $r['id']);
        $version = $this->svc->approvedPlan($id)->version;

        $this->assertSame('This change is not open any more.', $this->pc->apply($id, $r['id'])['result']);
        $this->assertSame($version, $this->svc->approvedPlan($id)->version, 'one version');

        // A second proposal, then the plan edited in place meanwhile (the card's searches, before the first run).
        $this->answers(['columns_add' => ['Email']]);
        $r2 = $this->pc->propose($id, 'add an email');
        $plan = $this->svc->approvedPlan($id);
        $this->svc->editPlanTerms($plan->id, ['dentists casablanca'], (array) ($plan->body['seeds'] ?? []));

        $this->assertSame('The plan changed since I read your change.', $this->pc->apply($id, $r2['id'])['summary']);
        $this->assertSame($version, $this->svc->approvedPlan($id)->version);
        $this->assertNotContains('Email', array_column($this->svc->getDataset($id)->schema, 'name'));
        $this->assertSame('replaced', $this->svc->getDataset($id)->stats['plan_change']['state']);

        // A newer proposal replaces an open one: the older one is not open any more.
        $r3 = $this->pc->propose($id, 'add an email');
        $r4 = $this->pc->propose($id, 'add an email please');
        $this->assertSame('This change is not open any more.', $this->pc->apply($id, $r3['id'])['result']);
        $this->assertSame('Applied. The plan shows what changed.', $this->pc->apply($id, $r4['id'])['result']);
    }

    public function test_nothing_changed_says_so_and_why(): void
    {
        $id = SearchStates::done($this->svc, $this->dir);
        $plan = $this->svc->approvedPlan($id);
        $this->answers(['rows_only' => true, 'unchanged_why' => 'It is about which rows are kept.']);

        $r = $this->pc->propose($id, 'only rows with a phone number');

        $this->assertSame(['Your change does not change the plan', 'It is about which rows are kept.', ['apply', 'edit', 'skip'], 'Save as a note'],
            [$r['summary'], $r['note'], $r['actions'], $r['apply_label']]);
        $this->assertSame([], $r['changes']);
        $this->assertSame(['kind' => 'note_path', 'words' => 'only rows with a phone number'], $this->pc->apply($id, $r['id']));
        $this->assertSame($plan->id, $this->svc->approvedPlan($id)->id, 'the plan is as it was');
        $this->assertArrayNotHasKey('plan_change_applied', $this->svc->getDataset($id)->stats);
    }

    public function test_a_change_to_a_condition_is_never_a_note(): void
    {
        // The model says rows only, yet changes the request: the plan changes (ChangeReading: rows only only when nothing does).
        $id = SearchStates::done($this->svc, $this->dir, 12, 4, ['conditions' => ['are open on Saturdays']]);
        $this->answers(['rows_only' => true, 'unchanged_why' => 'It is about which rows are kept.', 'request' => self::changed('Dental clinics in Casablanca'),
            'conditions' => [['what' => 'Opening days', 'before' => 'open on Saturdays', 'after' => 'any day']]]);

        $r = $this->pc->propose($id, 'any day is fine');

        $this->assertSame(['How I read your change', 'Apply', ['Opening days']], [$r['summary'], $r['apply_label'], array_column($r['changes'], 'what')]);
        $this->assertSame('command', $this->pc->apply($id, $r['id'])['kind']);
        $this->assertSame('Dental clinics in Casablanca', $this->svc->getDataset($id)->objective);
        $this->assertSame(2, $this->svc->approvedPlan($id)->version);

        // Conditions with no new request are no change (ChangeReading keeps them only with one): said so, with why.
        $this->answers(['conditions' => [['what' => 'Opening days', 'before' => 'any day', 'after' => 'open on Sundays']]]);
        $r = $this->pc->propose($id, 'open on Sundays');
        $this->assertSame(['Your change does not change the plan', [], 'I found nothing in the plan that it changes.', 'Save as a note'],
            [$r['summary'], $r['changes'], $r['note'], $r['apply_label']]);
    }

    public function test_a_new_kind_of_row_after_a_run_needs_a_new_search(): void
    {
        $id = SearchStates::done($this->svc, $this->dir);
        $plan = $this->svc->approvedPlan($id);
        $this->answers(['row_kind' => self::changed('dental laboratory')]);

        $r = $this->pc->propose($id, 'dental labs instead');

        $this->assertSame(['edit', 'skip'], $r['actions']);
        $this->assertSame('This changes what one row is, so it needs a new search.', $r['note']);
        $this->assertSame(['One row', 'place', 'dental laboratory'], [$r['changes'][0]['what'], $r['changes'][0]['from'], $r['changes'][0]['to']]);
        $this->assertSame('This changes what one row is, so it needs a new search.', $this->pc->apply($id, $r['id'])['result']);
        $this->assertSame([$plan->id, 'open'], [$this->svc->approvedPlan($id)->id, $this->svc->getDataset($id)->stats['plan_change']['state']]);
    }

    public function test_a_new_kind_before_the_first_run_plans_again_with_the_new_request_or_the_words(): void
    {
        $id = SearchStates::ready($this->svc, $this->dir);
        $this->answers(['row_kind' => self::changed('dental laboratory'), 'request' => self::changed('Dental laboratories in Casablanca')]);
        $r = $this->pc->propose($id, 'dental labs instead');
        $this->assertSame([['apply', 'edit', 'skip'], 'Apply plans the search again with your change.'], [$r['actions'], $r['note']]);

        $reply = $this->pc->apply($id, $r['id']);

        $this->assertSame(['plan_changed', 'Planning again with your change. The plan shows what changed when it is ready.'], [$reply['kind'], $reply['text']]);
        $ds = $this->svc->getDataset($id);
        $this->assertSame(['Dental laboratories in Casablanca', 'planning', [$id]], [$ds->objective, $ds->search['status'], $this->starter->started]);
        $this->assertArrayHasKey('lines', $ds->stats['plan_card_before'], 'the card as it was, so the new plan says what changed');

        // Only the kind read: the person's words are added to the request, as the plan card's line does.
        $other = SearchStates::ready($this->svc, $this->dir);
        $this->answers(['row_kind' => self::changed('dental laboratory')]);
        $this->pc->apply($other, $this->pc->propose($other, 'dental labs instead')['id']);
        $this->assertSame('Dentists in Casablanca. Dental labs instead', $this->svc->getDataset($other)->objective);
    }

    public function test_what_makes_a_row_count_changes_where_the_card_reads_it_alone_or_with_other_changes(): void
    {
        // The search's own reading of the request (sources.understanding), none on the plan: the card shows it, a change makes it.
        $id = SearchStates::ready($this->svc, $this->dir);
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['sources' => $d->sources + ['understanding' => ['kind' => 'dentist', 'criteria' => 'Open on Saturdays']]]);
        $this->answers(['row_criteria' => self::changed('Open on Sundays')]);
        $r = $this->pc->propose($id, 'Sundays, not Saturdays');
        $this->assertSame([['One row', 'dentist: open on Saturdays', 'dentist: open on Sundays']], array_map(static fn(array $c): array => [$c['what'], $c['from'], $c['to']], $r['changes']));
        $this->assertSame('', $r['note']);
        $this->pc->apply($id, $r['id']);
        $ds = $this->svc->getDataset($id);
        $this->assertSame(['Open on Sundays', true], [$ds->sources['understanding']['criteria'], $ds->sources['understanding']['edited']]);
        $this->assertArrayNotHasKey('understanding', $this->svc->approvedPlan($id)->body, 'the plan holds no reading it did not have');
        $this->assertSame('Dentists in Casablanca', $ds->objective);

        // With another change: both made.
        $this->answers(['row_criteria' => self::changed('Open late'), 'columns_add' => ['Opening hours']]);
        $r = $this->pc->propose($id, 'open late, add opening hours');
        $this->assertSame(['One row', 'Columns'], array_column($r['changes'], 'what'));
        $this->pc->apply($id, $r['id']);
        $ds = $this->svc->getDataset($id);
        $this->assertSame('Open late', $ds->sources['understanding']['criteria']);
        $this->assertContains('Opening hours', array_column($ds->schema, 'name'));
    }

    public function test_with_no_reading_of_the_request_what_makes_a_row_count_is_added_to_the_request_and_said(): void
    {
        $id = SearchStates::ready($this->svc, $this->dir);   // no reading of the request, on the plan or the search
        $this->answers(['row_criteria' => self::changed('open on Saturdays')]);
        $r = $this->pc->propose($id, 'only those open on Saturdays');
        $this->assertSame([['Request', 'Dentists in Casablanca', 'Dentists in Casablanca. Open on Saturdays']], array_map(static fn(array $c): array => [$c['what'], $c['from'], $c['to']], $r['changes']));
        $this->assertSame(['How I read your change', 'There is no reading of the request to hold what makes a row count, so it is added to the request.'], [$r['summary'], $r['note']]);
        $this->pc->apply($id, $r['id']);
        $this->assertSame('Dentists in Casablanca. Open on Saturdays', $this->svc->getDataset($id)->objective);

        // With another change: the place changes too, and the request carries the condition.
        $other = SearchStates::ready($this->svc, $this->dir);
        $this->answers(['row_criteria' => self::changed('open on Saturdays'), 'where' => self::changed('Maarif, Casablanca')]);
        $r = $this->pc->propose($other, 'Saturdays, only Maarif');
        $this->assertSame(['Request', 'Where'], array_column($r['changes'], 'what'));
        $this->assertStringContainsString('so it is added to the request', $r['note']);
        $this->pc->apply($other, $r['id']);
        $ds = $this->svc->getDataset($other);
        $this->assertSame(['Dentists in Casablanca. Open on Saturdays', 'Maarif, Casablanca'], [$ds->objective, PlanCard::where($ds->sources)]);
    }

    public function test_skip_leaves_the_plan_as_it_was(): void
    {
        $id = SearchStates::ready($this->svc, $this->dir);
        $plan = $this->svc->approvedPlan($id);
        $this->answers(['columns_add' => ['Opening hours']]);
        $r = $this->pc->propose($id, 'add opening hours');

        $this->assertSame('Skipped. The plan is as it was.', $this->pc->skip($id, $r['id'])['result']);
        $this->assertSame($plan->id, $this->svc->approvedPlan($id)->id);
        $this->assertSame('skipped', $this->svc->getDataset($id)->stats['plan_change']['state']);
        $this->assertSame('This change is not open any more.', $this->pc->apply($id, $r['id'])['result']);
        $this->assertSame('This change is not open any more.', $this->pc->skip($id, $r['id'])['result']);
    }

    public function test_a_reading_that_fails_or_a_search_that_waits_changes_nothing(): void
    {
        $id = SearchStates::ready($this->svc, $this->dir);
        $this->ai['answer'] = null;   // the AI does not answer
        $log = $this->dir . '/error.log';
        $prev = ini_set('error_log', $log);
        try { $r = $this->pc->propose($id, 'only Maarif'); } finally { ini_set('error_log', (string) $prev); }
        $this->assertStringContainsString('not read: RuntimeException: no answer', (string) file_get_contents($log), 'why, for the operator');
        $this->assertSame(['command', 'I could not read your change: the AI did not answer. The plan is as you reviewed it. Try again.'], [$r['kind'], $r['result']]);
        $this->assertArrayNotHasKey('plan_change', $this->svc->getDataset($id)->stats);

        $q = SearchStates::question($this->svc, $this->dir);
        $calls = $this->ai['calls'];
        $this->assertSame('Answer the question above first.', $this->pc->propose($q, 'only Maarif')['result']);
        $p = SearchStates::planning($this->svc, $this->dir);
        $this->assertSame('Wait for the plan, then change it.', $this->pc->propose($p, 'only Maarif')['result']);
        $this->assertSame($calls, $this->ai['calls'], 'nothing read');
    }

    public function test_a_refused_apply_saves_nothing_and_stays_open(): void
    {
        $id = SearchStates::ready($this->svc, $this->dir);
        $plan = $this->svc->approvedPlan($id);
        $this->answers(['columns_add' => ['Home address']]);
        $r = $this->pc->propose($id, 'add where they live');
        ContentChecks::install(PolicyCheck::of(new ContentPolicy(new FakePolicyLlm(['private_people' => ['home address']]), $this->dir . '/policy'), false));

        $reply = $this->pc->apply($id, $r['id']);

        $this->assertSame(['refused', 'policy'], [$reply['kind'], $reply['reason']]);
        $this->assertSame($plan->id, $this->svc->approvedPlan($id)->id);
        $this->assertNotContains('Home address', array_column($this->svc->getDataset($id)->schema, 'name'));
        $this->assertSame('open', $this->svc->getDataset($id)->stats['plan_change']['state'], 'it can be tried again or edited');
    }

    public function test_the_self_checks_waiting_searches_are_read_and_a_change_can_leave_them_out(): void
    {
        $id = SearchStates::done($this->svc, $this->dir, 12, 4, ['conditions' => ['are open on Saturdays'], 'queries' => ['dentists casablanca', 'dentists casablanca saturday']]);
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['proposals' => [
            ['id' => 'aaaaaaaaaaaa', 'kind' => 'add_query', 'query' => 'dentists open saturday casablanca', 'label' => '', 'why' => '', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z'],
            ['id' => 'bbbbbbbbbbbb', 'kind' => 'add_query', 'query' => 'dental clinic maarif', 'label' => '', 'why' => '', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z'],
        ]])]);
        $this->answers(['request' => self::changed('Dental clinics in Casablanca'), 'searches_drop' => [1, 2]]);

        $v1 = $this->svc->approvedPlan($id);
        $r = $this->pc->propose($id, 'any day');

        $this->assertStringContainsString("SEARCHES (4):\n[0] dentists casablanca\n[1] dentists casablanca saturday\n[2] dentists open saturday casablanca\n[3] dental clinic maarif", $this->ai['told'][0]);
        $this->assertSame(['Request', 'Searches', 'Suggested searches'], array_column($r['changes'], 'what'));
        $this->assertSame(['1 skipped', ['Skipped: dentists open saturday casablanca']], [$r['changes'][2]['to'], $r['changes'][2]['detail']]);

        $this->pc->apply($id, $r['id']);

        $this->assertSame(['dentists casablanca'], $this->svc->approvedPlan($id)->body['queries']);
        $this->assertSame(['bbbbbbbbbbbb'], array_column($this->svc->openProposals($id), 'id'), 'the one left out is skipped, the other still waits');

        // Leaving out only a waiting search changes no plan: no version, the line kept for the next run all the same.
        $plan = $this->svc->approvedPlan($id);
        $this->answers(['searches_drop' => [1]]);
        $r = $this->pc->propose($id, 'not the Maarif one');
        $this->assertSame(['Suggested searches'], array_column($r['changes'], 'what'));
        $this->pc->apply($id, $r['id']);
        $this->assertSame([$plan->id, []], [$this->svc->approvedPlan($id)->id, $this->svc->openProposals($id)]);
        // Both for run 2, the second on the first's plan: one record from the plan run 1 ran, its lines in the order applied.
        $kept = $this->svc->getDataset($id)->stats['plan_change_applied'];
        $this->assertSame([$v1->id, $plan->id, 2, ['Request', 'Searches', 'Suggested searches', 'Suggested searches']],
            [$kept['from_plan'], $kept['to_plan'], $kept['run'], array_column($kept['changes'], 'what')]);
    }

    public function test_before_the_first_run_a_search_made_over_the_api_reads_its_change_as_planning_as_setups_draft_does(): void
    {
        $this->build(new SearchMoney($this->dir));
        $id = SearchStates::ready($this->svc, $this->dir);
        $state = SearchState::fromArray(self::state($this->svc, $id));
        $this->svc->updateDataset($id, ['search' => $state->with(['limits' => array_replace($state->limits,
            ['guard_id' => 'plan0001', 'planning_budget' => ['hard' => 500, 'soft' => null]])])->toArray()]);
        $guard = SpendGuard::forSearch($this->dir, $id, 'plan0001');
        $guard->grant(0, new CreditRate(0.001, 0.5));   // its planning's grant closed, as the account path leaves it once planned
        $this->ai['usage'] = new Usage(1800, 300);
        $this->answers(['columns_add' => ['Opening hours']]);

        $r = $this->pc->propose($id, 'add opening hours');

        $this->assertSame('proposal', $r['kind'], 'read: the planning guard is no gate for it, as at base for a plan drafted from Setup');
        $this->assertFalse($this->ai['guard'], 'asked with no spend guard set');
        $this->assertSame(0, $guard->spent());
        $usd = ModelPrices::usd(\App\Lib\Harvester\Llm\Models::fast(), new Usage(1800, 300));
        $this->assertGreaterThan(0.0, $usd);
        $this->assertEqualsWithDelta($usd, (float) $this->svc->getDataset($id)->stats['planning_ai']['usd'], 1e-10,
            'its dollars a planning step, charged when it answered (its limit decision counts them)');
    }

    public function test_a_reading_in_flight_says_so_on_its_card_and_to_apply_and_skip_and_one_gone_stale_is_answered_as_it_was(): void
    {
        $id = SearchStates::done($this->svc, $this->dir);
        $plan = $this->svc->approvedPlan($id);
        $this->answers(['columns_add' => ['Opening hours']]);
        $r = $this->pc->propose($id, 'add opening hours');
        $reading = function (int $ago) use ($id): void {
            $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['plan_change' => array_replace($d->stats['plan_change'],
                ['state' => 'reading', 'reading_at' => \App\Lib\Clock::now() - $ago, 'was' => 'open'])])]);
        };

        // Read again, its answer not in yet: the card says so and offers nothing; Apply and Skip say the same and change nothing.
        $reading(10);
        $card = $this->pc->current($id, $r);
        $this->assertSame(['proposal', $r['id'], 'Your change is being read again.', [], []], [$card['kind'], $card['id'], $card['summary'], $card['changes'], $card['actions']]);
        $this->assertSame('reading', $this->pc->state($id, $r['id']));
        $this->assertSame('Your change is being read again.', $this->pc->apply($id, $r['id'])['result'], 'not "not open any more": its new card is coming');
        $this->assertSame('Your change is being read again.', $this->pc->skip($id, $r['id'])['result']);
        $this->assertSame(['reading', $plan->id], [$this->svc->getDataset($id)->stats['plan_change']['state'], $this->svc->approvedPlan($id)->id]);

        // Gone stale (its process died): the change is what it was, open: its card offers Apply, and Skip skips it.
        $reading(PlanChangeRecords::READING_STALE_SEC + 60);
        $this->assertSame(['How I read your change', ['apply', 'edit', 'skip']], [$this->pc->current($id, $r)['summary'], $this->pc->current($id, $r)['actions']]);
        $this->assertSame('open', $this->pc->state($id, $r['id']));
        $this->assertSame('Skipped. The plan is as it was.', $this->pc->skip($id, $r['id'])['result']);
        $this->assertSame('skipped', $this->svc->getDataset($id)->stats['plan_change']['state']);
        $this->assertArrayNotHasKey('reading_at', $this->svc->getDataset($id)->stats['plan_change'], 'its reading\'s marks gone with it');

        // And Apply makes a stale reading of an open change.
        $r2 = $this->pc->propose($id, 'add opening hours');
        $reading(PlanChangeRecords::READING_STALE_SEC + 60);
        $this->assertStringStartsWith('Applied.', $this->pc->apply($id, $r2['id'])['result']);
        $this->assertContains('Opening hours', array_column($this->svc->getDataset($id)->schema, 'name'));
    }

    public function test_a_note_the_steering_path_did_not_save_is_open_again(): void
    {
        $id = SearchStates::done($this->svc, $this->dir);
        $this->answers(['rows_only' => true, 'unchanged_why' => 'It is about which rows are kept.']);
        $r = $this->pc->propose($id, 'only rows with a phone number');
        $this->assertSame('note_path', $this->pc->apply($id, $r['id'])['kind']);
        $this->assertSame('This change is not open any more.', $this->pc->apply($id, $r['id'])['result'], 'taken once');

        $this->pc->reopen($id, $r['id']);

        $this->assertSame('open', $this->pc->state($id, $r['id']));
        $this->assertSame(['kind' => 'note_path', 'words' => 'only rows with a phone number'], $this->pc->apply($id, $r['id']));
        $this->assertNull($this->pc->state($id, 'chg_000000000000'), 'another change: none');
    }

    public function test_a_reading_cut_to_its_bound_says_which_lists_were_cut(): void
    {
        $id = SearchStates::done($this->svc, $this->dir);
        $this->answers(['searches_add' => array_map(static fn(int $i): string => 'dentists district ' . $i, range(1, 20))]);

        $r = $this->pc->propose($id, 'search every district');

        $this->assertSame('20 added', self::lines($r, 'Searches')[0]['to']);
        $this->assertSame('Some of your change may be missing: I read at most 20 searches to add.', $r['note'], 'never shown as all of it');
        $this->assertSame(['searches_add'], $this->svc->getDataset($id)->stats['plan_change']['reading']['capped']);
        $this->assertSame('Some of your change may be missing: I read at most 20 columns to add, 60 searches to remove and 20 searches to add.',
            PlanChange::cutSaid(['searches_add', 'columns_add', 'searches_drop']));
        $this->assertSame('', PlanChange::cutSaid([]));
        // A card that changes nothing says it too, after its why.
        $this->answers(['rows_only' => true, 'unchanged_why' => 'It is about which rows are kept.', 'capped' => ['columns_remove']]);
        $this->assertSame('It is about which rows are kept. Some of your change may be missing: I read at most 20 columns to remove.', $this->pc->propose($id, 'many columns')['note']);
    }

    public function test_words_of_spaces_only_are_no_change_and_nothing_is_read(): void
    {
        $id = SearchStates::done($this->svc, $this->dir);
        $calls = $this->ai['calls'];
        try {
            $this->svc->readChange($id, PlanChange::context($this->svc->getDataset($id), $this->svc->approvedPlan($id), []), "\u{2003}\u{00A0} ");
            $this->fail('no change to read');
        } catch (NoChangeWords $e) {
            $this->assertInstanceOf(\RuntimeException::class, $e, 'as every other reason a change is not read');
        }
        $this->assertSame(['command', 'Write what to change, or ask about this search, first.'], array_values(array_intersect_key($this->pc->propose($id, "\u{2003}"), ['kind' => 1, 'result' => 1])));
        $this->assertSame($calls, $this->ai['calls'], 'nothing read');
        $this->assertArrayNotHasKey('plan_change', $this->svc->getDataset($id)->stats);
    }

    public function test_words_the_command_center_checked_already_are_not_checked_again(): void
    {
        $id = SearchStates::ready($this->svc, $this->dir);
        $policy = new FakePolicyLlm();
        ContentChecks::install(PolicyCheck::of(new ContentPolicy($policy, $this->dir . '/policy'), false));
        $this->answers(['columns_add' => ['Email']]);

        $this->pc->propose($id, 'add an email');
        $checked = count($policy->calls);
        $this->pc->propose($id, 'add a phone column', true);

        $this->assertSame(1, $checked, 'a reading checks its words');
        $this->assertSame(1, count($policy->calls), 'words checked on their way here are not checked twice');
        $this->assertSame(2, $this->ai['calls'], 'both read');
    }

    /** $id's plan, approved, with $body. */
    private function approve(string $id, array $body): void
    {
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $id, 1, 1, $body, PlanStatus::Draft, [], ['verdict' => 'pass'], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
    }
}
