<?php
namespace App\Test\Http;

use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FilePlanVersionRepository;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunServiceProvider, SearchStarter};

/**
 * What the user sees of understand_first, rendered from stored state (no AI call): the one
 * question a search waits with, in the decision strip, answered by an option or in their own
 * words; and the "Looking for" line in Setup, with each fact and its page, corrected there.
 */
final class UnderstandFirstPageTest extends ScourjetHttpTestCase
{
    private RunService $svc;
    /** @var SearchStarter&object{dispatched: list<string>} */
    private SearchStarter $starter;

    private const QUESTION = ['text' => 'Competitors of Ujeebu (a web scraping API): which should count?',
        'options' => ['Web scraping APIs only', 'Also proxy providers', 'Also no-code scraping tools']];

    private const UNDERSTANDING = [
        'kind' => 'web scraping API', 'kind_plural' => 'web scraping APIs',
        'criteria' => 'offers an API to fetch or extract web data, like Ujeebu', 'relation' => 'competitors', 'subject' => 'Ujeebu',
        'facts' => [['name' => 'Ujeebu', 'fact' => 'a web scraping and data extraction API', 'url' => 'https://ujeebu.com/', 'own_site' => true]],
        'confidence' => 'high', 'reason' => 'Its own site says so.',
    ];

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

    private function waiting(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Ujeebu competitors', [['name' => 'company', 'type' => 'string', 'required' => true]]);
        $this->svc->updateDataset($ds->id, [
            'sources' => ['mode' => 'search', 'understanding' => self::UNDERSTANDING + ['confidence' => 'low', 'question' => self::QUESTION]],
            'search' => SearchState::fresh([])->with(['status' => 'waiting', 'pending' => ['step' => 'Understanding the request', 'question' => self::QUESTION]])->toArray(),
        ]);
        return $ds->id;
    }

    private function planned(): array
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Ujeebu competitors', [['name' => 'company', 'type' => 'string', 'required' => true]]);
        $this->svc->updateDataset($ds->id, ['sources' => ['mode' => 'search', 'entity_type' => 'web scraping API', 'understanding' => self::UNDERSTANDING]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['web scraping API', 'Ujeebu alternatives'], 'entity_type' => 'web scraping API',
            'understanding' => self::UNDERSTANDING], PlanStatus::Draft, [], [], ['perCycle' => 120], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        return [$ds->id, $pv->id];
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

    public function test_the_search_waits_with_its_question_and_options_where_go_ahead_would_be(): void
    {
        $id = $this->waiting();
        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();
        // The strip says the question and points to the plan card, where it is answered (spec 6.1, the plan card).
        $this->assertStringContainsString('aria-label="Needs your answer"', $body);
        $this->assertStringContainsString('Competitors of Ujeebu (a web scraping API): which should count?', $body);
        $this->assertStringContainsString('<a class="btn ghost" href="#details=plan" data-details="plan">Answer the question</a>', $body);
        // Its reading was charged when the question was asked (a planning step done): what is true is that nothing has run.
        $this->assertStringContainsString('<span class="ask-note">Nothing has run yet.</span>', $body);
        $this->assertStringNotContainsString('Nothing is spent until you answer', $body);
        // No Go ahead: the answer is the go-ahead. The plan card in the feed has Proceed, off until the question is answered.
        $this->assertSame(1, substr_count($body, ' action="/datasets/' . $id . '/search/approve"'), 'the card\'s form only');
        $this->assertStringContainsString('<button class="btn primary" type="submit" form="pc-go" disabled aria-describedby="pc-why">Proceed</button>', $body);
        $this->assertStringContainsString('/datasets/' . $id . '/search/stop', $body);
        // The card: the question first, its options and the person's own words; Proceed off until it is answered.
        $card = $this->htmx('GET', '/datasets/' . $id . '/plan-card')->assertOk()->getBody();
        $this->assertStringContainsString('Competitors of Ujeebu (a web scraping API): which should count?', $card);
        foreach (self::QUESTION['options'] as $o) {
            $this->assertStringContainsString('<input type="hidden" name="answer" value="' . $o . '">', $card);
        }
        $this->assertStringContainsString('name="other"', $card);
        $this->assertStringContainsString('Something else', $card);
        $this->assertStringContainsString('Answer the question above first.', $card);
    }

    public function test_an_option_answers_and_the_search_plans_again(): void
    {
        $id = $this->waiting();
        $this->htmx('POST', '/datasets/' . $id . '/search/answer', ['answer' => 'Also proxy providers'])->assertOk();
        $this->assertSame([$id], $this->starter->dispatched);
        $ds = $this->svc->getDataset($id);
        $this->assertSame('planning', $ds->search['status']);
        $this->assertSame('Also proxy providers', $ds->sources['understanding']['answer']);
    }

    public function test_the_users_own_words_answer_too_and_an_empty_answer_is_refused(): void
    {
        $id = $this->waiting();
        $this->post('/datasets/' . $id . '/search/answer', ['answer' => '', 'other' => ''])->assertRedirect('/datasets/' . $id . '?err=answer_empty');
        $this->assertSame([], $this->starter->dispatched);
        $this->post('/datasets/' . $id . '/search/answer', ['other' => 'Only APIs with a free tier'])->assertRedirect('/datasets/' . $id);
        $this->assertSame('Only APIs with a free tier', $this->svc->getDataset($id)->sources['understanding']['answer']);
    }

    public function test_setup_shows_what_the_search_looks_for_with_the_fact_and_its_page(): void
    {
        [$id] = $this->planned();
        $body = $this->htmx('GET', '/datasets/' . $id . '/details/setup')->assertOk()->getBody();
        $this->assertStringContainsString('<b>Looking for: web scraping API, offers an API to fetch or extract web data, like Ujeebu.</b>', $body);
        $this->assertStringContainsString('Ujeebu: a web scraping and data extraction API (<a href="https://ujeebu.com/"', $body);
        $this->assertStringContainsString('You asked for competitors of Ujeebu.', $body);
        $this->assertStringContainsString('name="kind" value="web scraping API"', $body);
    }

    public function test_correcting_what_to_look_for_goes_through_the_plan_edit(): void
    {
        [$id, $planId] = $this->planned();
        $this->htmx('POST', '/plans/' . $planId . '/edit', ['understanding' => '1', 'kind' => 'data extraction API', 'criteria' => 'returns structured data from web pages'])->assertOk();
        $this->assertSame('data extraction API', $this->svc->getDataset($id)->sources['entity_type']);
        $this->assertSame('data extraction API', $this->svc->getPlan($id)->body['understanding']['kind']);
        $this->assertSame(['web scraping API', 'Ujeebu alternatives'], $this->svc->getPlan($id)->body['queries'], 'the keywords stay');

        $body = $this->htmx('POST', '/plans/' . $planId . '/edit', ['understanding' => '1', 'kind' => 'competitors', 'criteria' => ''])->assertOk()->getBody();
        $this->assertStringContainsString('Say what one row is as a kind of thing', $body);
        $this->assertSame('data extraction API', $this->svc->getDataset($id)->sources['entity_type']);
    }

    public function test_a_plan_without_a_reading_shows_no_looking_for_line(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $body = $this->htmx('GET', '/datasets/' . $ds->id . '/details/setup')->assertOk()->getBody();
        $this->assertStringNotContainsString('Looking for: ', $body);
        $this->assertStringNotContainsString('name="understanding"', $body);
    }
}
