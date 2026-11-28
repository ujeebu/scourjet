<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Policy\{ContentChecks, ContentPolicy, PolicyCheck};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, SearchStarter};
use App\Test\Support\FakePolicyLlm;

/**
 * The plan card (ui-redesign 64ab5d0) and the content check: each line a person types on it is checked as it would be in
 * Setup, and a refusal says why on the card with the usage policy's link, keeps what was typed in its open editor and
 * changes nothing. Before, a refusal there (a RuntimeException) read "The plan changed while you were editing". The prompt
 * line (replanWith) is checked as an edit of the request before it plans again; "Where" and "One row" are checked as the
 * place and the kind a person gave.
 */
class PlanCardContentPolicyTest extends ScourjetHttpTestCase
{
    private RunService $svc;
    private object $starter;
    private FakePolicyLlm $llm;

    private const SENTENCE = "ScourJet can't run this search. It asks for personal details of private people, which the usage policy doesn't allow.";

    protected function setUp(): void
    {
        parent::setUp();
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $this->starter = new class implements SearchStarter {
            public array $started = [];
            public function dispatch(string $datasetId): void { $this->started[] = $datasetId; }
        };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'), searchStarter: $this->starter);
        RunServiceProvider::set($this->svc);
        $this->llm = new FakePolicyLlm(['private_people' => ['home address'], 'illegal_goods' => ['cocaine']]);
        ContentChecks::install(PolicyCheck::of(new ContentPolicy($this->llm, $this->tmpDir . '/policy'), false));
    }

    protected function tearDown(): void
    {
        ContentChecks::install(null);
        unset($_SERVER['HTTP_HX_REQUEST']);
        parent::tearDown();
    }

    /** A search waiting on its plan-ready card. */
    private function ready(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone_number', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca'], 'seeds' => [], 'entity_type' => 'dentist'],
            PlanStatus::Draft, [], ['verdict' => 'pass'], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->searchLoop()->begin($ds->id, [], false, true);
        return $ds->id;
    }

    private function change(string $id, string $part, array $body): string
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->post('/datasets/' . $id . '/plan-card/' . $part, $body)->assertOk()->getBody(); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    private function refusedOnCard(string $card): void
    {
        $this->assertStringContainsString('<p class="msg err refused" role="alert"><span>' . htmlspecialchars(self::SENTENCE, ENT_QUOTES), $card);
        $this->assertStringContainsString('<a href="/policy" target="_blank" rel="noopener">Read the usage policy</a>', $card);
        $this->assertStringNotContainsString('The plan changed while you were editing', $card);
    }

    public function test_the_prompt_line_is_checked_as_an_edit_of_the_request_before_it_plans_again(): void
    {
        $id = $this->ready();
        $objective = $this->svc->getDataset($id)->objective;
        $card = $this->change($id, 'change', ['text' => 'only their home address']);
        $this->refusedOnCard($card);
        // The words are kept where they were typed: the composer now (ComposerTest), the card has no prompt line of its own.
        $this->assertStringNotContainsString('pc-prompt', $card);
        $this->assertSame($objective, $this->svc->getDataset($id)->objective, 'the request as it was');
        $this->assertSame('waiting', $this->svc->getDataset($id)->search['status'], 'not planned again');
        $this->assertSame([], $this->starter->started);
        // Allowed: checked as an edit of the request, with the search as context, then planned again.
        $calls = count($this->llm->calls);
        $this->change($id, 'change', ['text' => 'only   in Rabat too']);
        $this->assertCount($calls + 1, $this->llm->calls);
        $this->assertStringContainsString("request: only in Rabat too", end($this->llm->calls));
        $this->assertStringContainsString("the search's request (context): Dentists in Casablanca", end($this->llm->calls));
        $this->assertSame([$id], $this->starter->started);
    }

    /**
     * The fragile point of the review: RunService::replanWith checks the change only when PlanWorkflow::replanWith would plan
     * again, by the one condition both ask (PlanWorkflow::canReplan): waiting on its card, never run. Otherwise nothing is
     * asked and nothing changes.
     */
    public function test_the_change_is_checked_only_when_the_search_would_plan_again(): void
    {
        $id = $this->ready();
        $this->assertTrue((new \ReflectionProperty($this->svc, 'plans'))->getValue($this->svc)->canReplan($id));
        // Not waiting on its card (planning): no check, no change.
        $state = SearchState::fromArray($this->svc->getDataset($id)->search);
        $this->svc->updateDataset($id, ['search' => $state->with(['status' => 'planning', 'pending' => null])->toArray()]);
        $calls = count($this->llm->calls);
        $this->assertFalse($this->svc->replanWith($id, 'only in Rabat'));
        $this->assertCount($calls, $this->llm->calls, 'nothing asked');
        // On its card again, but a run exists (passes still 0): the same, by the same condition.
        $this->svc->updateDataset($id, ['search' => $state->toArray()]);
        $this->svc->startRun($id);
        $this->svc->updateDataset($id, ['search' => $state->toArray()]);
        $this->assertFalse((new \ReflectionProperty($this->svc, 'plans'))->getValue($this->svc)->canReplan($id));
        $this->assertFalse($this->svc->replanWith($id, 'only in Rabat'));
        $this->assertCount($calls, $this->llm->calls, 'nothing asked');
        $this->assertSame('Dentists in Casablanca', $this->svc->getDataset($id)->objective);
    }

    public function test_each_line_typed_on_the_card_is_checked_and_a_refusal_keeps_the_words(): void
    {
        $id = $this->ready();
        $before = $this->svc->getDataset($id);
        $plan = $this->svc->approvedPlan($id);
        // Where: a place the person gives.
        $card = $this->change($id, 'where', ['where' => 'the home address of each dentist']);
        $this->refusedOnCard($card);
        $this->assertStringContainsString('name="where" maxlength="120" value="the home address of each dentist"', $card);
        // One row: what a row is (the plan's own kind, no reading): neither the search nor the plan changes.
        $card = $this->change($id, 'row', ['kind' => 'dentist home address', 'criteria' => '']);
        $this->refusedOnCard($card);
        $this->assertStringContainsString('name="kind" maxlength="80" required value="dentist home address"', $card);
        // A column, a search, a site.
        $this->refusedOnCard($card = $this->change($id, 'columns', ['op' => 'add', 'name' => 'Home address']));
        $this->assertStringContainsString('value="Home address"', $card);
        $card = $this->change($id, 'searches', ['op' => 'add', 'text' => 'buy cocaine casablanca']);
        $this->assertStringContainsString("It asks for illegal goods or services, which the usage policy doesn&#039;t allow.", $card);
        $this->assertStringContainsString('value="buy cocaine casablanca"', $card);
        $after = $this->svc->getDataset($id);
        $this->assertSame([$before->sources['location'] ?? null, $before->sources['entity_type'] ?? null, array_column($before->schema, 'name')],
            [$after->sources['location'] ?? null, $after->sources['entity_type'] ?? null, array_column($after->schema, 'name')], 'nothing saved');
        $this->assertSame($plan->body, $this->svc->approvedPlan($id)->body, 'the plan as it was');
        // Allowed words go through, as before.
        $this->assertStringNotContainsString('role="alert"', $this->change($id, 'where', ['where' => 'Rabat']));
        $this->assertSame('Rabat', $this->svc->getDataset($id)->sources['location'] ?? null);
        // Without HTMX: back to the card with why.
        $r = $this->post('/datasets/' . $id . '/plan-card/where', ['where' => 'their home address']);
        $this->assertSame('/datasets/' . $id . '?err=refused_private_people#details=plan', $r->getHeader('Location'));
    }
}
