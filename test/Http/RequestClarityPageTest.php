<?php
namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FilePlanVersionRepository;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunServiceProvider, SearchStarter};
use App\Lib\Harvester\Understanding\Assignment;
use App\Test\Support\ClarityFixture;

/**
 * What the person sees of the request's reading (understand_first), rendered from stored state (no AI call): its questions
 * together on the plan card, each an option or their own words, then one Continue, which plans the search; a search waiting
 * on one question of an older reading, answered as before; and the plan card's Assumed and You chose lines, each changed
 * in place before the first run, which plans again.
 */
final class RequestClarityPageTest extends ScourjetHttpTestCase
{
    private RunService $svc;
    /** @var SearchStarter&object{dispatched: list<string>} */
    private SearchStarter $starter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->starter = new class implements SearchStarter {
            public array $dispatched = [];
            public function dispatch(string $datasetId): void { $this->dispatched[] = $datasetId; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, null, null, false, null, null, $this->starter);
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        parent::tearDown();
    }

    private function htmx(string $method, string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try {
            return $method === 'GET' ? $this->get($path) : $this->post($path, $body);
        } finally {
            unset($_SERVER['HTTP_HX_REQUEST']);
        }
    }

    private function card(string $id): string
    {
        return $this->htmx('GET', '/datasets/' . $id . '/plan-card')->assertOk()->getBody();
    }

    /** The iPhone search waiting on its reading's three questions, as PlanWorkflow leaves it. */
    private function waiting(): string
    {
        $a = ClarityFixture::read();
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), ClarityFixture::REQUEST, [['name' => 'retailer', 'type' => 'string', 'required' => true]]);
        $this->svc->updateDataset($ds->id, [
            'sources' => ['mode' => 'search', 'understanding' => $a->toArray()],
            'search' => SearchState::fresh([])->with(['status' => 'waiting', 'pending' => ['step' => 'Understanding the request'] + Assignment::pendingOf($a->questions())
                + ['review_plan' => true]])->toArray(),
        ]);
        return $ds->id;
    }

    /** The iPhone search planned after its answers, waiting on its plan-ready card with its choices and guesses. */
    private function ready(int $passes = 0): string
    {
        $u = ClarityFixture::answered()->with(['settled' => null])->toArray();
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), ClarityFixture::REQUEST, [
            ['name' => 'retailer', 'type' => 'string', 'required' => true], ['name' => 'price', 'type' => 'price']]);
        $this->svc->patchDataset($ds->id, static fn(Dataset $d): array => ['sources' => $d->sources + ['entity_type' => 'price listing', 'understanding' => $u]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['iPhone 17 Pro 256GB price'], 'entity_type' => 'price listing', 'understanding' => $u],
            PlanStatus::Draft, [], ['verdict' => 'pass', 'supplyRange' => ['min' => 20, 'max' => 60]], ['perCycle' => 120, 'perRow' => 2.0], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->searchLoop()->begin($ds->id, [], false, true);
        if ($passes > 0) {
            $this->svc->updateDataset($ds->id, ['search' => SearchState::fromArray($this->svc->getDataset($ds->id)->search)->with(['passes' => $passes])->toArray()]);
        }
        return $ds->id;
    }

    // ── The questions, together ───────────────────────────────────────────

    public function test_three_questions_are_shown_together_with_one_continue(): void
    {
        $id = $this->waiting();
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        // The reading that asked them was charged when it asked (a planning step done): what is true is that nothing has run.
        $this->assertStringContainsString('<b dir="auto">Three questions before it plans.</b> <span class="ask-note">Nothing has run yet.</span>', $page);
        $this->assertStringContainsString('<a class="btn ghost" href="#details=plan" data-details="plan">Answer the questions</a>', $page);
        $this->assertStringContainsString('data-plan-waits="1"', $page);

        $card = $this->card($id);
        $this->assertStringContainsString('<p class="hint">Three questions first. Nothing has run yet.</p>', $card);
        $this->assertSame(1, substr_count($card, 'data-pc-questions'), 'one form for all three');
        $this->assertSame(3, substr_count($card, '<fieldset class="pc-qq" data-pc-q>'));
        foreach (['Which condition should count?', 'Unlocked phones only, or carrier deals too?', 'Which retailers count as major?'] as $i => $text) {
            $this->assertStringContainsString('<span class="pc-qmark" aria-hidden="true">' . ($i + 1) . '</span><b dir="auto">' . htmlspecialchars($text, ENT_QUOTES) . '</b>', $card);
        }
        foreach (['New', 'Refurbished', 'Used', 'Any condition'] as $opt) {
            $this->assertStringContainsString('<label class="pc-opt"><input type="radio" name="answers[counts-1]" value="' . $opt . '"><span dir="auto">' . $opt . '</span></label>', $card);
        }
        $this->assertStringNotContainsString('value="Open box"', $card, 'at most four options a question');
        foreach (['counts-1', 'counts-2', 'sources-1'] as $q) {
            $this->assertStringContainsString('name="other[' . $q . ']" maxlength="200" dir="auto" placeholder="Say what should count"', $card);
        }
        $this->assertSame(3, substr_count($card, '>Something else</label>'));
        $this->assertSame(1, substr_count($card, '<button class="btn primary" type="submit" data-busy="Planning…" data-pc-continue>Continue</button>'));
        $this->assertStringNotContainsString('name="answer"', $card, 'no one-click answer of a single question');
        $this->assertStringContainsString('<button class="btn primary" type="submit" form="pc-go" disabled aria-describedby="pc-why">Proceed</button>', $card);
        $this->assertStringContainsString('<p class="hint pc-why" id="pc-why">Answer the questions above first.</p>', $card);
        $this->assertStringContainsString('The plan is made once you answer.', $card);
    }

    public function test_the_answers_together_plan_the_search(): void
    {
        $id = $this->waiting();
        $this->htmx('POST', '/datasets/' . $id . '/search/answer', ['answers' => ['counts-1' => 'New', 'counts-2' => 'Unlocked', 'sources-1' => 'Any retailer']])->assertOk();
        $this->assertSame([$id], $this->starter->dispatched);
        $ds = $this->svc->getDataset($id);
        $this->assertSame('planning', $ds->search['status']);
        $u = Assignment::fromArray($ds->sources['understanding']);
        $this->assertTrue($u->settled, 'planned with as answered: no reading again');
        $this->assertSame(['Condition: New', 'Lock: Unlocked', 'Retailers: Any retailer'], array_map(static fn(array $x): string => $x['label'] . ': ' . $x['chose'], $u->chosen()));
        $this->assertStringEndsWith('; New, Unlocked, Outright price', $u->criteria);
    }

    public function test_something_else_in_the_persons_words_wins_over_an_option(): void
    {
        $id = $this->waiting();
        $this->post('/datasets/' . $id . '/search/answer', ['answers' => ['counts-1' => 'New', 'counts-2' => 'Unlocked'],
            'other' => ['counts-1' => 'New or like new with a warranty', 'counts-2' => '', 'sources-1' => 'Apple and the big chains']])->assertRedirect('/datasets/' . $id);
        $u = Assignment::fromArray($this->svc->getDataset($id)->sources['understanding']);
        $this->assertSame(['New or like new with a warranty', 'Unlocked', 'Apple and the big chains'], array_column($u->chosen(), 'chose'));
    }

    public function test_a_question_left_unanswered_changes_nothing(): void
    {
        $id = $this->waiting();
        $this->post('/datasets/' . $id . '/search/answer', ['answers' => ['counts-1' => 'New', 'counts-2' => 'Unlocked']])
            ->assertRedirect('/datasets/' . $id . '?err=answers_missing');
        $this->assertSame([], $this->starter->dispatched);
        $this->assertSame('waiting', $this->svc->getDataset($id)->search['status']);
        $r = $this->htmx('POST', '/datasets/' . $id . '/search/answer', ['answers' => ['counts-1' => 'New'], 'other' => ['sources-1' => 'Any']])->assertOk();
        $this->assertStringContainsString('Answer each question: pick an option, or write what should count.', (string) $r->getHeader('HX-Trigger'));
    }

    public function test_an_old_search_waiting_on_one_question_is_answered_as_before(): void
    {
        $q = ['text' => 'Price listings, or stores?', 'options' => ['Price listings', 'Stores']];
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), ClarityFixture::REQUEST, [['name' => 'retailer', 'type' => 'string', 'required' => true]]);
        $this->svc->updateDataset($ds->id, [
            'sources' => ['mode' => 'search', 'understanding' => ['kind' => 'price listing', 'confidence' => 'low', 'question' => $q]],
            'search' => SearchState::fresh([])->with(['status' => 'waiting', 'pending' => ['step' => 'Understanding the request', 'question' => $q]])->toArray(),
        ]);
        $card = $this->card($ds->id);
        $this->assertStringContainsString('<p class="hint">One question first. Nothing has run yet.</p>', $card);
        $this->assertStringContainsString('<input type="hidden" name="answer" value="Stores">', $card);
        $this->assertStringNotContainsString('data-pc-questions', $card);
        $this->assertStringContainsString('<p class="hint pc-why" id="pc-why">Answer the question above first.</p>', $card);
        $this->htmx('POST', '/datasets/' . $ds->id . '/search/answer', ['answer' => 'Stores'])->assertOk();
        $u = $this->svc->getDataset($ds->id)->sources['understanding'];
        $this->assertSame(['Stores', $q], [$u['answer'], $u['question']], 'kept as it always was');
        $this->assertArrayNotHasKey('settled', $u);
        $this->assertSame('planning', $this->svc->getDataset($ds->id)->search['status']);
    }

    // ── The plan card's Assumed lines ─────────────────────────────────────

    public function test_the_plan_card_says_what_it_assumed_and_what_the_person_chose(): void
    {
        $id = $this->ready();
        $card = $this->card($id);
        $assumed = self::lineText($card, 'assumed');
        $this->assertSame('Price: Outright price Prices as of: Today Languages: English', $assumed);
        $this->assertSame('Condition: New Lock: Unlocked Retailers: Apple, Best Buy, Amazon, Currys, Argos', self::lineText($card, 'chosen'));
        $this->assertStringContainsString('<dt>Assumed</dt>', $card);
        $this->assertStringContainsString('<dt>You chose</dt>', $card);
        // Each its own line, its pencil opening its options, the person's own words, and that a change uses AI.
        $this->assertStringContainsString('<li class="pc-as" data-pc-line id="pc-as-counts-3"><span class="pc-v" dir="auto"><span class="pc-as-k">Price:</span> Outright price</span>', $card);
        $this->assertStringContainsString('aria-label="Change price" title="Change"', $card);
        $this->assertStringContainsString('<input type="radio" name="choice" value="Outright price" checked>', $card);
        $this->assertStringContainsString('<input type="radio" name="choice" value="Monthly plan price">', $card);
        $this->assertStringContainsString('<button class="btn sm" type="submit" data-busy="Planning…">Plan again</button>', $card);
        $this->assertSame(6, substr_count($card, '<small class="hint">A change uses AI.</small>'));
        $this->assertStringContainsString('One row', $card);
        $this->assertStringContainsString('the iPhone 17 Pro 256 GB offered by a major US or UK retailer; New, Unlocked, Outright price', $card, 'what makes a row count holds them');
    }

    public function test_changing_an_assumed_line_plans_again_with_the_persons_choice(): void
    {
        $id = $this->ready();
        $body = $this->htmx('POST', '/datasets/' . $id . '/plan-card/assumed', ['id' => 'counts-3', 'choice' => 'Monthly plan price'])->assertOk()->getBody();
        $this->assertStringContainsString('Planning again with your choice. The card shows the new plan when it is ready.', $body);
        $this->assertSame([$id], $this->starter->dispatched);
        $ds = $this->svc->getDataset($id);
        $this->assertSame('planning', $ds->search['status']);
        $u = Assignment::fromArray($ds->sources['understanding']);
        $this->assertTrue($u->settled);
        $this->assertSame(['Condition', 'Lock', 'Price', 'Retailers'], array_column($u->chosen(), 'label'));
        $this->assertStringEndsWith('; New, Unlocked, Monthly plan price', $u->criteria);
        $this->assertSame([$this->svc->getPlan($id)->id], [(string) ($ds->stats['plan_card_before']['plan'] ?? '')], 'the card as it was, to mark what the new plan changes');
    }

    public function test_the_persons_own_words_change_a_choice_too(): void
    {
        $id = $this->ready();
        $this->htmx('POST', '/datasets/' . $id . '/plan-card/assumed', ['id' => 'time-1', 'choice' => 'Today', 'other' => 'Prices of the last 7 days'])->assertOk();
        $u = Assignment::fromArray($this->svc->getDataset($id)->sources['understanding']);
        $this->assertSame('Prices of the last 7 days', $u->chosen()[3]['chose']);
        $card = $this->htmx('POST', '/datasets/' . $this->ready() . '/plan-card/assumed', ['id' => 'time-1', 'choice' => '', 'other' => ''])->assertOk()->getBody();
        $this->assertStringContainsString('Pick one of the options, or write what should count.', $card);
    }

    public function test_once_the_search_has_run_its_choices_show_read_only(): void
    {
        $id = $this->ready(1);
        $card = $this->card($id);
        $this->assertStringContainsString('<li class="pc-as"><span class="pc-v" dir="auto"><span class="pc-as-k">Price:</span> Outright price</span></li>', $card);
        $this->assertStringNotContainsString('A change uses AI.', $card);
        $body = $this->htmx('POST', '/datasets/' . $id . '/plan-card/assumed', ['id' => 'counts-3', 'choice' => 'Monthly plan price'])->assertOk()->getBody();
        $this->assertStringContainsString('It changes here before the first run. Once it has run, write the change below.', $body);
        $this->assertSame([], $this->starter->dispatched);
    }

    /** The text of a plan card line, its editors left out. */
    private static function lineText(string $html, string $key): string
    {
        if (preg_match('#<div class="pc-line[^"]*" id="pc-' . $key . '"[^>]*>.*?<dd>(.*?)</dd></div>#s', $html, $m) !== 1) { return ''; }
        $m[1] = (string) preg_replace('#<div class="pc-ed".*?</form></div>#s', '', $m[1]);
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $m[1])), ENT_QUOTES)));
    }
}
