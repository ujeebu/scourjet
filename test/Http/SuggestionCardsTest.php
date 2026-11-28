<?php

namespace App\Test\Http;

use App\Lib\Engine\Run\Suggestion;
use App\Lib\Engine\Run\Suggestions;
use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, Run, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider};

/**
 * A v2 search's reconsideration suggestions in the command center (reconsider_cards): one card each, what it changes, why
 * and its expected effect, with Accept and Reject (a note: Edit and Reject); accepted, it says when it applies, with Undo
 * until a round takes it; rejected or applied, it leaves. Kept on the search, read and answered under its record lock.
 * With the switch off nothing shows and the route is not found.
 */
final class SuggestionCardsTest extends ScourjetHttpTestCase
{
    private RunService $svc;
    private string|false $parked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parked = getenv('SJ_PARKED_ON');
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        putenv($this->parked === false ? 'SJ_PARKED_ON' : 'SJ_PARKED_ON=' . $this->parked);
        parent::tearDown();
    }

    /** A v2 search done after run 1, with three suggestions its reconsideration made: searches, a source to stop, a note. */
    private function seeded(): array
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->updateDataset($ds->id, ['sources' => ['engine' => 'v2'] + $ds->sources, 'search' => SearchState::fresh([])->with(['status' => 'done', 'passes' => 1])->toArray()]);
        $s = SearchState::fromArray($this->svc->getDataset($ds->id)->search);
        (new FileRunRepository($this->tmpDir . '/runs'))->save(new Run('run1', $ds->id, $pv->id, 1, RunStatus::Complete, gmdate('Y-m-d\TH:i:s\Z', time() - 900),
            gmdate('Y-m-d\TH:i:s\Z', time() - 600), ['search_id' => $s->id, 'credits' => 120.0], 'complete'));
        $sg = [
            Suggestion::searches(['dentist maarif', 'dentist anfa'], 'Most rows came from searches naming a district', 'About 8 more rows for about 50 credits, at its searches\' rate so far.', null, 'maps'),
            Suggestion::leave('page:directory.example', "directory.example's pages", 'Its rows were other kinds of businesses', 'Saves the credits of its next steps. So far it kept 0 rows for 60 credits.'),
            Suggestion::note('Add an opening hours column', 'The practices\' pages show them'),
        ];
        $added = $this->svc->suggestions()->propose($ds->id, $sg, 'run1');
        return [$ds->id, array_column($added, 'id')];
    }

    private function htmx(string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->post($path, $body); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    /** @return list<array{title: string, hint: string, effect: string, buttons: list<string>, answered: string}> the cards on a page, in order */
    private static function cards(string $html): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $x = new \DOMXPath($doc);
        $out = [];
        foreach ($x->query('//*[@id="wb-suggest"]//*[@data-suggestion]') as $c) {
            $t = static fn(string $q): string => trim((string) preg_replace('/\s+/', ' ', (string) ($x->query($q, $c)->item(0)?->textContent ?? '')));
            $out[] = ['title' => $t('.//*[contains(@class,"cc-card-t")]'), 'hint' => $t('.//p[contains(@class,"hint")][not(contains(@class,"pr-effect"))]'),
                'effect' => $t('.//p[contains(@class,"pr-effect")]'), 'buttons' => array_map(static fn(\DOMNode $b): string => trim($b->textContent), iterator_to_array($x->query('.//button | .//a[@data-cc-fill]', $c))),
                'answered' => $t('.//*[contains(@class,"cc-answered")]')];
        }
        return $out;
    }

    public function test_each_suggestion_is_a_card_the_person_accepts_or_rejects_and_undo_holds_until_a_round_takes_it(): void
    {
        putenv('SJ_PARKED_ON=reconsider_cards');
        [$id, [$search, $stop, $note]] = $this->seeded();

        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertSame([
            ['title' => "Also search Maps: dentist maarif, dentist anfa", 'hint' => 'Most rows came from searches naming a district',
                'effect' => 'About 8 more rows for about 50 credits, at its searches\' rate so far.', 'buttons' => ['Accept', 'Reject'], 'answered' => ''],
            ['title' => "Stop reading directory.example's pages", 'hint' => 'Its rows were other kinds of businesses',
                'effect' => 'Saves the credits of its next steps. So far it kept 0 rows for 60 credits.', 'buttons' => ['Accept', 'Reject'], 'answered' => ''],
            ['title' => 'Add an opening hours column', 'hint' => 'The practices\' pages show them', 'effect' => '', 'buttons' => ['Edit', 'Reject'], 'answered' => ''],
        ], self::cards($page), 'one card each, in the order the reconsideration made them');
        $this->assertStringContainsString('id="wb-suggest" class="cc-suggest"', $page);
        $this->assertMatchesRegularExpression('#<button class="btn sm" type="submit" data-busy="Accepting…" aria-label="Accept: Also search#', $page, 'a spinner word while it is sent');

        // Accept: nothing changes now; the card says when it applies, with Undo.
        $r = $this->htmx('/datasets/' . $id . '/suggestions/' . $search . '/accept')->assertOk()->getBody();
        $this->assertStringContainsString('id="wb-state"', $r, 'the state regions come back');
        $card = array_values(array_filter(self::cards($r), static fn(array $c): bool => str_starts_with($c['title'], 'Also search')))[0];
        $this->assertSame(['Accepted. It applies to run 2.', ['Undo']], [$card['answered'], $card['buttons']]);
        $this->assertSame(Suggestions::ACCEPTED, $this->state($id, $search));
        $this->assertSame(['dentists casablanca'], $this->svc->approvedPlan($id)->body['queries'], 'the plan is not changed: the loop applies it');

        // While a run goes on, it applies from the next round.
        $view = \App\Lib\Harvester\Service\ProposalCard::forSuggestion($id, $this->svc->suggestions()->all($id)[0], true, 2);
        $this->assertSame('Accepted. It applies from the next round.', $view['answered']);

        // Undo: open again, with Accept and Reject.
        $this->htmx('/datasets/' . $id . '/suggestions/' . $search . '/undo')->assertOk();
        $this->assertSame(Suggestions::OPEN, $this->state($id, $search));
        // Accepted again, then a round takes it: applied, and Undo no longer changes it.
        $this->htmx('/datasets/' . $id . '/suggestions/' . $search . '/accept')->assertOk();
        $taken = $this->svc->suggestions()->takeAccepted($id, 'run2', 1);
        $this->assertSame([$search], array_column($taken, 'id'));
        $this->htmx('/datasets/' . $id . '/suggestions/' . $search . '/undo')->assertOk();
        $this->assertSame(Suggestions::APPLIED, $this->state($id, $search), 'too late: a round took it');
        $this->assertSame(1, $this->svc->suggestions()->all($id)[0]['applied_round']);

        // Reject: the card leaves; a note cannot be accepted (its words are the person's to send).
        $this->htmx('/datasets/' . $id . '/suggestions/' . $stop . '/reject')->assertOk();
        $this->htmx('/datasets/' . $id . '/suggestions/' . $note . '/accept')->assertOk();
        $this->assertSame([Suggestions::REJECTED, Suggestions::OPEN], [$this->state($id, $stop), $this->state($id, $note)]);
        $left = self::cards($this->get('/datasets/' . $id)->assertOk()->getBody());
        $this->assertSame(['Add an opening hours column'], array_column($left, 'title'), 'applied and rejected ones leave');
        $this->assertSame([], Suggestions::leftByPerson($this->svc->getDataset($id)), 'a rejected stop is no stop');

        // Proposed again later: never a second card.
        $this->assertSame([], $this->svc->suggestions()->propose($id, [Suggestion::note('Add an opening hours column', 'again')], 'run2'));
    }

    public function test_an_accepted_stop_is_kept_for_the_later_runs(): void
    {
        putenv('SJ_PARKED_ON=reconsider_cards');
        [$id, [, $stop]] = $this->seeded();
        $this->htmx('/datasets/' . $id . '/suggestions/' . $stop . '/accept')->assertOk();
        $this->svc->suggestions()->takeAccepted($id, 'run2', 1);
        $this->assertSame([['family' => 'page:directory.example', 'label' => "directory.example's pages"]], Suggestions::leftByPerson($this->svc->getDataset($id)));
    }

    public function test_more_than_three_cards_cap_and_expand(): void
    {
        putenv('SJ_PARKED_ON=reconsider_cards');
        [$id] = $this->seeded();
        $this->svc->suggestions()->propose($id, [Suggestion::note('Fourth', 'x'), Suggestion::note('Fifth', 'x')], 'run1');
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertCount(5, self::cards($page));
        $this->assertMatchesRegularExpression('#<details class="cc-suggest-more">\s*<summary>Show 2 more</summary>#', $page);
    }

    public function test_with_the_switch_off_no_card_shows_and_the_route_is_not_found(): void
    {
        putenv('SJ_PARKED_ON');
        [$id, [$search]] = $this->seeded();
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertSame([], self::cards($page));
        $this->assertMatchesRegularExpression('#<div id="wb-suggest" class="cc-suggest" hidden>\s*</div>#', $page);
        $this->assertSame(404, $this->htmx('/datasets/' . $id . '/suggestions/' . $search . '/accept')->getStatus());
        $this->assertSame(Suggestions::OPEN, $this->state($id, $search));
        putenv('SJ_PARKED_ON=reconsider_cards');
        $this->assertSame(404, $this->htmx('/datasets/' . $id . '/suggestions/' . $search . '/apply')->getStatus(), 'no other answer');
        $this->assertSame(404, $this->htmx('/datasets/' . $id . '/suggestions/not-an-id/accept')->getStatus());
    }

    private function state(string $id, string $sid): string
    {
        foreach ($this->svc->suggestions()->all($id) as $s) {
            if ($s['id'] === $sid) { return (string) $s['state']; }
        }
        return '';
    }
}
