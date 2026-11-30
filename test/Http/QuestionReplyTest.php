<?php

namespace App\Test\Http;

use App\Lib\Harvester\Assist\PlanDataAssistant;
use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Policy\{ContentChecks, ContentPolicy, PolicyCheck};
use App\Lib\Harvester\Repository\File\FileCancellationStore;
use App\Lib\Harvester\Service\{Assistant, AssistantProvider, AssistReply, PlanChangeRecords, RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, SearchCopy, SearchStarter};
use App\Test\Support\{FakePolicyLlm, SearchStates};

/**
 * A question typed into the prompt while no assistant answers (spec item 17, its first part): it is never saved as a note.
 * It gets a free reply that says so and points to the plan and to Runs, with "Send it as a change" for words that were a
 * change after all; nothing is saved, kept, counted or charged, before the first run (no planning again) and after it, with
 * the change cards on or off. A request phrased as a question is a change, and the words sent as a change go the change path.
 */
final class QuestionReplyTest extends ScourjetHttpTestCase
{
    use \App\Test\Support\CommittedSwitches;

    private const QUESTION = "Did run 1 use the plan's sites?";

    private RunService $svc;
    private FakeLlm $ai;
    private object $starter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSwitches();
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $this->starter = new class implements SearchStarter {
            public array $started = [];
            public function dispatch(string $datasetId): void { $this->started[] = $datasetId; }
        };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->ai = new FakeLlm();
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, $this->ai, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'), searchStarter: $this->starter);
        RunServiceProvider::set($this->svc);
        ContentChecks::install(PolicyCheck::of(new ContentPolicy(new FakePolicyLlm(), $this->tmpDir . '/policy'), false));
        AssistantProvider::set(null);
    }

    protected function tearDown(): void
    {
        ContentChecks::install(null);
        unset($_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_ACCEPT']);
        $this->restoreSwitches();
        parent::tearDown();
    }

    private function htmx(string $id, array $post): string
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->post('/datasets/' . $id . '/assist', $post)->assertOk()->getBody(); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    /** @return array{words: string, reply: array} */
    private function ask(string $id, string $text, array $more = []): array
    {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        try { return json_decode($this->post('/datasets/' . $id . '/assist', ['text' => $text] + $more)->assertOk()->getBody(), true); } finally { unset($_SERVER['HTTP_ACCEPT']); }
    }

    private function noteRead(string $note): void
    {
        $this->ai->pushExtract(['guidance' => $note, 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
    }

    public function test_a_question_gets_the_free_reply_and_nothing_is_saved_or_charged(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $linesBefore = count($this->svc->cost('dataset', $id)->entries);
        $html = $this->htmx($id, ['text' => self::QUESTION]);
        $this->assertStringContainsString(AssistReply::QUESTION_FREE, html_entity_decode($html, ENT_QUOTES));
        $this->assertSame([], $this->svc->steeringNotes($id), 'never a note');
        $this->assertSame($linesBefore, count($this->svc->cost('dataset', $id)->entries), 'nothing charged');
        $this->assertSame([], $this->svc->assistEvents($id), 'not kept: nothing was sent to the AI');
        $this->assertStringContainsString('<div class="cc-x" data-cc-kind="answer" data-cmp-ok>', $html, 'the words leave the prompt');
        $this->assertStringContainsString('<button class="textbtn" type="button" data-details="plan">See the plan</button>', $html);
        $this->assertStringContainsString('<button class="textbtn" type="button" data-details="runs">See runs</button>', $html);
        $this->assertStringContainsString('data-cc-resend="Did run 1 use the plan&#039;s sites?"', $html);
        $this->assertStringContainsString('>Send it as a change</button>', $html);
        $this->assertStringNotContainsString('cc-cost', $html, 'no cost line: it cost nothing');

        $this->assertSame(['words' => self::QUESTION, 'reply' => json_decode((string) json_encode(AssistReply::question()), true)], $this->ask($id, self::QUESTION), 'the same reply as JSON');
        $this->assertSame(AssistReply::question(), AssistReply::clean(AssistReply::question()), 'the contract keeps its views and its resend');
        $this->assertSame(['kind' => 'answer', 'text' => AssistReply::QUESTION_FREE, 'facts' => [], 'links' => [], 'sources' => [], 'credits' => 0.0,
            'views' => [['label' => 'See the plan', 'view' => 'plan'], ['label' => 'See runs', 'view' => 'runs']], 'resend' => true], AssistReply::question());
    }

    public function test_before_run_1_a_question_does_not_plan_again(): void
    {
        $id = SearchStates::ready($this->svc, $this->tmpDir);
        $plan = $this->svc->approvedPlan($id)?->id;
        $reply = $this->ask($id, 'Why only six searches?')['reply'];
        $this->assertSame(AssistReply::QUESTION_FREE, $reply['text']);
        $ds = $this->svc->getDataset($id);
        $this->assertSame([$plan, 'waiting', []], [$this->svc->approvedPlan($id)?->id, $ds->search['status'], $this->starter->started], 'not planned again');
        $this->assertArrayNotHasKey('plan_card_before', $ds->stats);
    }

    public function test_questions_are_free_and_not_counted(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        for ($i = 1; $i <= 11; $i++) {
            $this->assertSame(['answer', AssistReply::QUESTION_FREE], array_values(array_intersect_key($this->ask($id, 'How many rows have a phone ' . $i . '?')['reply'], ['kind' => 1, 'text' => 1])), "question $i");
        }
        // Ten messages a minute an account: none of the eleven took one, so a change now is the first.
        $this->noteRead('Only keep rows with a phone');
        $this->assertSame('note', $this->ask($id, 'Only keep rows with a phone')['reply']['kind']);
    }

    public function test_with_change_cards_on_a_question_gets_the_same_reply(): void
    {
        putenv(Parked::ENV . '=change_cards');
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $this->assertSame(json_decode((string) json_encode(AssistReply::question()), true), $this->ask($id, self::QUESTION)['reply']);
        $this->assertArrayNotHasKey(PlanChangeRecords::KEY, $this->svc->getDataset($id)->stats, 'no change card read');
        $this->assertSame([], $this->svc->steeringNotes($id));
    }

    public function test_sent_as_a_change_it_goes_to_the_change_path(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $this->noteRead(self::QUESTION);
        $out = $this->ask($id, self::QUESTION, ['as_change' => '1']);
        $this->assertSame(['note', SearchCopy::noteSaved()], [$out['reply']['kind'], $out['reply']['text']]);
        $this->assertSame([self::QUESTION], array_column($this->svc->steeringNotes($id), 'text'));
    }

    public function test_a_request_phrased_as_a_question_is_a_change(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $this->noteRead('Can you drop the rows without a phone?');
        $this->assertSame('note', $this->ask($id, 'Can you drop the rows without a phone?')['reply']['kind']);
        $this->assertCount(1, $this->svc->steeringNotes($id));
    }

    public function test_with_an_assistant_installed_a_question_is_its_own_and_words_sent_as_a_change_never_reach_it(): void
    {
        $assistant = new class implements Assistant {
            public array $seen = [];
            public function reply(Dataset $ds, string $text, array $state): ?array
            {
                $this->seen[] = $text;
                return ['kind' => 'answer', 'text' => 'Yes, both of its sites.'];
            }
            public function answer(Dataset $ds, string $proposalId, string $action): ?array { return null; }
        };
        AssistantProvider::set($assistant);
        try {
            $id = SearchStates::done($this->svc, $this->tmpDir);
            $this->assertSame('Yes, both of its sites.', $this->ask($id, self::QUESTION)['reply']['text'], 'the assistant answers it: no free reply');
            $this->noteRead(self::QUESTION);
            $this->assertSame('note', $this->ask($id, self::QUESTION, ['as_change' => '1'])['reply']['kind'], 'the change path, its words checked there');
            $this->assertSame([self::QUESTION], $assistant->seen, 'sent as a change, the assistant never saw it');
        } finally {
            AssistantProvider::set(null);
        }
    }

    public function test_the_prompt_carries_the_field_that_sends_words_as_a_change_and_its_module(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('<input type="hidden" name="as_change" id="cmp-as-change" value="">', $page);
        $this->assertStringContainsString('<input type="hidden" name="as_question" id="cmp-as-question" value="">', $page);
        $this->assertMatchesRegularExpression('#<script type="module" src="/js/cc-resend\.js\?v=\d+"></script>#', $page);
    }

    /** The plan-and-data assistant over this service's AI: each question's answer pushed first. */
    private function withAssistant(): void
    {
        AssistantProvider::set(PlanDataAssistant::of($this->svc));
    }

    private function answerRead(string $text, string $kind = 'answer'): void
    {
        $this->ai->pushExtract(['answer_kind' => $kind, 'text' => $text, 'facts' => [], 'filters' => []]);
    }

    /** Spec item 17: answers use AI, so they count against the message limits (ten a minute an account). */
    public function test_answers_count_against_the_message_limits(): void
    {
        $this->withAssistant();
        try {
            $id = SearchStates::done($this->svc, $this->tmpDir);
            for ($i = 1; $i <= 10; $i++) {
                $this->answerRead('Answer ' . $i . '.');
                $this->assertSame(['answer', 'Answer ' . $i . '.'], array_values(array_intersect_key($this->ask($id, 'How many rows have a phone ' . $i . '?')['reply'], ['kind' => 1, 'text' => 1])), "question $i");
            }
            $this->answerRead('Never asked.');
            $eleventh = $this->ask($id, 'How many rows have a phone 11?')['reply'];
            $this->assertSame(['refused', 'limit'], [$eleventh['kind'], $eleventh['reason']]);
            $this->assertStringStartsWith('You have sent 10 messages in the last minute. Try again in ', $eleventh['message']);
            $this->assertCount(10, array_filter($this->ai->calls, static fn(array $c): bool => isset($c['schema']['properties']['answer_kind'])), 'the eleventh was never asked');
            $this->assertCount(10, $this->svc->assistEvents($id), 'each answer kept on the search\'s log');
            $this->assertSame([], $this->svc->steeringNotes($id), 'never a note');
        } finally {
            AssistantProvider::set(null);
        }
    }

    /**
     * One message, one handling: with the assistant installed, words that do not ask are read first (SteerAsk); read as a note they
     * are saved as one, the assistant never asked, and the note's reply offers no second path ("Ask it as a question" is gone). Read
     * as a question, the assistant answers them and nothing is saved.
     */
    public function test_a_message_gets_one_handling_and_one_reply(): void
    {
        $this->withAssistant();
        try {
            $id = SearchStates::done($this->svc, $this->tmpDir);
            $this->noteRead('Skip chains');
            $html = $this->htmx($id, ['text' => 'Skip chains']);
            $this->assertStringContainsString('data-cc-kind="note"', $html);
            $this->assertStringNotContainsString('data-cc-ask', $html, 'no second path offered');
            $this->assertSame(1, substr_count($html, 'class="cc-x"'), 'one reply');
            $this->assertSame([], array_filter($this->ai->calls, static fn(array $c): bool => isset($c['schema']['properties']['answer_kind'])), 'a note: no answer asked');
            $this->assertSame(['Skip chains'], array_column($this->svc->steeringNotes($id), 'text'));

            // Read as a question, though its grammar does not ask: the assistant answers it, and no note is saved.
            $this->ai->pushExtract(['handling' => 'question', 'touches' => [], 'questions' => [], 'language' => 'en']);
            $this->answerRead('Run 1 spent 300 credits.');
            $out = $this->ask($id, 'Show the cost');
            $this->assertSame(['answer', 'Run 1 spent 300 credits.'], [$out['reply']['kind'], $out['reply']['text']]);
            $this->assertSame(['Skip chains'], array_column($this->svc->steeringNotes($id), 'text'), 'no note for a question');
        } finally {
            AssistantProvider::set(null);
        }
    }

    /** No assistant installed: no offer under a note, and words sent as a question get the free reply. */
    public function test_without_an_assistant_a_note_offers_no_question(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $this->noteRead('Show the cost');
        $this->assertStringNotContainsString('data-cc-ask', $this->htmx($id, ['text' => 'Show the cost']));
        $this->assertSame(AssistReply::QUESTION_FREE, $this->ask($id, 'Show the cost', ['as_question' => '1'])['reply']['text']);
        $this->assertSame(['Show the cost'], array_column($this->svc->steeringNotes($id), 'text'));
    }

    /**
     * A question the assistant's model reads as a change, after a run: no "not a question" line and no "Send it as a change", the
     * change path takes it in the same message (read first, then, read as a note, saved as one): one reply.
     */
    public function test_a_question_the_model_reads_as_a_change_goes_the_change_path_in_the_same_message(): void
    {
        $this->withAssistant();
        try {
            $id = SearchStates::done($this->svc, $this->tmpDir);
            $words = 'Enlève les lignes sans téléphone ?';
            $this->answerRead('', 'change');
            $this->noteRead($words);
            $html = $this->htmx($id, ['text' => $words]);
            $this->assertStringNotContainsString(PlanDataAssistant::CHANGE, html_entity_decode($html, ENT_QUOTES));
            $this->assertStringNotContainsString('data-cc-resend', $html);
            $this->assertStringContainsString('data-cc-kind="note"', $html);
            $this->assertSame(1, substr_count($html, 'class="cc-x"'), 'one reply');
            $this->assertSame([$words], array_column($this->svc->steeringNotes($id), 'text'));
        } finally {
            AssistantProvider::set(null);
        }
    }
}
