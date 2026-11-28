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
     * With the assistant installed, words that do not ask go the change path as before, the assistant never asked; the note's reply
     * offers "Ask it as a question" (routed to E7), which sends the same words to the assistant, answered whatever their grammar.
     */
    public function test_a_note_offers_to_ask_it_as_a_question_and_the_assistant_answers_it(): void
    {
        $this->withAssistant();
        try {
            $id = SearchStates::done($this->svc, $this->tmpDir);
            $this->noteRead('Show the cost');
            $html = $this->htmx($id, ['text' => 'Show the cost']);
            $this->assertStringContainsString('data-cc-kind="note"', $html);
            $this->assertStringContainsString('<button class="textbtn" type="button" data-cc-ask="Show the cost">Ask it as a question</button>', $html);
            $this->assertSame([], array_filter($this->ai->calls, static fn(array $c): bool => isset($c['schema']['properties']['answer_kind'])), 'a change: no answer asked');
            $this->assertSame(['Show the cost'], array_column($this->svc->steeringNotes($id), 'text'));
            $kept = $this->svc->assistEvents($id);
            $this->assertTrue(end($kept)['metrics']['reply']['ask'] ?? false, 'kept with the offer, so the feed shows it again');

            // Answered, and the answer says the note is still saved (it steers the next run), on a line of its own.
            $this->answerRead('Run 1 spent 300 credits.');
            $out = $this->ask($id, 'Show the cost', ['as_question' => '1']);
            $this->assertSame(['answer', "Run 1 spent 300 credits.\nYour note is still saved. Delete it if you only wanted the answer."], [$out['reply']['kind'], $out['reply']['text']]);
            $this->assertSame(['Show the cost'], array_column($this->svc->steeringNotes($id), 'text'), 'no second note');
            $this->answerRead('Run 1 spent 300 credits.');
            $this->assertStringContainsString('Run 1 spent 300 credits.<br />' . "\n" . 'Your note is still saved. Delete it if you only wanted the answer.',
                $this->htmx($id, ['text' => 'Show the cost', 'as_question' => '1']), 'its own line on the page');

            // The model reads it as a change after all: one line, and no offer to send it again (it is a note already).
            $this->answerRead('', 'change');
            $again = $this->ask($id, 'Show the cost', ['as_question' => '1'])['reply'];
            $this->assertSame([PlanDataAssistant::CHANGE, false], [$again['text'], isset($again['resend'])]);
            $this->assertSame(['Show the cost'], array_column($this->svc->steeringNotes($id), 'text'));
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

    /** A message the model reads as a change, in any language: one line and "Send it as a change", nothing saved. */
    public function test_a_question_the_model_reads_as_a_change_offers_to_send_it_as_one(): void
    {
        $this->withAssistant();
        try {
            $id = SearchStates::done($this->svc, $this->tmpDir);
            $words = 'Enlève les lignes sans téléphone ?';
            $this->answerRead('', 'change');
            $html = $this->htmx($id, ['text' => $words]);
            $this->assertStringContainsString(PlanDataAssistant::CHANGE . ' ' . PlanDataAssistant::NOTHING_SAVED, html_entity_decode($html, ENT_QUOTES));
            $this->assertStringContainsString('data-cc-resend="' . htmlspecialchars($words, ENT_QUOTES) . '">Send it as a change</button>', $html);
            $this->assertSame([], $this->svc->steeringNotes($id));
            $this->noteRead($words);
            $this->assertSame('note', $this->ask($id, $words, ['as_change' => '1'])['reply']['kind'], 'sent as a change, it goes the change path');
            $this->assertSame([$words], array_column($this->svc->steeringNotes($id), 'text'));
        } finally {
            AssistantProvider::set(null);
        }
    }
}
