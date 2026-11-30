<?php
namespace App\Test\Assist;

use App\Lib\Harvester\Assist\{PlanDataAssistant, QuestionAssistant};
use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Llm\{ModelPrices, Usage};
use App\Lib\Harvester\Service\{AiActionRefused, AssistantProvider, AssistReply, BudgetLedger, RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, Workbook};
use App\Test\Support\{FakeAnswerLlm, SearchStates, TestDir};
use PHPUnit\Framework\TestCase;

/**
 * The plan-and-data assistant (spec item 17): a question gets an answer in one AI call over the search's plan, runs, log and
 * rows, metered and billed as an AI action of its own (llm:assist:answer); words that do not ask are left to the change path
 * with no call; a message the model reads as a change, in any language, is not answered and gets "Send it as a change"; words
 * sent as a question are answered whatever their grammar. Refused for want of funds or failed, it says so and nothing is
 * charged. It is installed where there is an AI, by the app's own service only.
 */
final class PlanDataAssistantTest extends TestCase
{
    private const PREFIX = 'sj_plan_assistant_';
    private const USAGE = [5200, 180];

    private string $dir;
    private FakeAnswerLlm $fake;
    private RunService $svc;
    private string|false $errorLog = false;

    protected function setUp(): void
    {
        $this->dir = TestDir::make(self::PREFIX);
        $this->errorLog = ini_set('error_log', $this->dir . '/php-error.log');
        $this->fake = new FakeAnswerLlm(FakeAnswerLlm::answer('Run 1 read 3 sites and kept 12 rows.', [['label' => 'Rows kept', 'value' => '12']],
            [['label' => 'Rows without a phone', 'column' => 'phone', 'op' => 'empty', 'value' => '']]), new Usage(...self::USAGE));
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->dir, $this->fake, $exec, $dispatcher);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->errorLog);
        AssistantProvider::set(null);
        TestDir::remove($this->dir, self::PREFIX);
    }

    /** @return array{0: Dataset, 1: array} */
    private function done(): array
    {
        $id = SearchStates::done($this->svc, $this->dir);
        return [$this->svc->getDataset($id), (new Workbook($this->svc))->snapshot($id)['state']];
    }

    /** The search's answer lines: [op, credits]. @return list<array{0: string, 1: float}> */
    private function answerLines(string $id): array
    {
        $lines = array_values(array_filter($this->svc->cost('dataset', $id)->entries, static fn($e): bool => str_ends_with($e->op, ':answer')));
        return array_map(static fn($e): array => [$e->op, $e->credits], $lines);
    }

    public function test_a_question_is_answered_in_one_metered_call(): void
    {
        [$ds, $state] = $this->done();
        $r = PlanDataAssistant::of($this->svc)->reply($ds, 'Why only 12 rows?', $state);

        $answerLines = $this->answerLines($ds->id);
        $this->assertSame(['answer', 1, 1], [$r['kind'], $this->fake->calls, count($answerLines)]);
        $this->assertSame(['kind' => 'answer', 'text' => 'Run 1 read 3 sites and kept 12 rows.', 'facts' => [['label' => 'Rows kept', 'value' => '12']],
            'links' => [['label' => 'Rows without a phone', 'filter' => ['column' => 'phone', 'empty' => true]]], 'sources' => [], 'credits' => 0.0], $r);
        $this->assertSame(AssistReply::clean($r), $r, 'the contract, as it is');
        $this->assertSame(BudgetLedger::ACTION_OP . ':answer', $answerLines[0][0]);
        $usd = ModelPrices::usd((string) $this->fake->opts['model'], new Usage(...self::USAGE));
        $this->assertGreaterThan(0.0, $usd);
        $this->assertEqualsWithDelta($usd * 1000, $answerLines[0][1], 1e-6, 'at the usage the API reported');
        $this->assertSame(1500, $this->fake->opts['max_tokens'], 'the answer\'s output room');
        $this->assertStringContainsString('QUESTION: Why only 12 rows?', $this->fake->messages[1]['content']);
        $this->assertStringContainsString('Run 1: done, 12 rows, 6 complete', $this->fake->messages[1]['content'], 'it saw the runs');
        $this->assertSame([], $this->svc->steeringNotes($ds->id), 'nothing saved');
    }

    public function test_the_links_show_the_rows_the_answer_names(): void
    {
        [$ds, $state] = $this->done();
        $this->fake->answer = FakeAnswerLlm::answer('Six rows have a phone.', [], [
            ['label' => 'With a phone', 'column' => 'phone', 'op' => 'filled', 'value' => ''],
            ['label' => 'On a site', 'column' => 'website', 'op' => 'contains', 'value' => 'clinic 3'],
            ['label' => 'Clinic 1', 'column' => 'name', 'op' => 'equals', 'value' => 'Clinic 1'],
        ]);
        $this->assertSame([
            ['label' => 'With a phone', 'filter' => ['column' => 'phone', 'empty' => false]],
            ['label' => 'On a site', 'filter' => ['column' => 'website', 'contains' => 'clinic 3']],
            ['label' => 'Clinic 1', 'filter' => ['column' => 'name', 'equals' => 'Clinic 1']],
        ], PlanDataAssistant::of($this->svc)->reply($ds, 'Which rows have a phone?', $state)['links']);
    }

    public function test_a_change_is_left_to_the_change_path(): void
    {
        [$ds, $state] = $this->done();
        $assistant = PlanDataAssistant::of($this->svc);
        $this->assertFalse($assistant->takes('Drop the second condition'));
        $this->assertNull($assistant->reply($ds, 'Drop the second condition', $state));
        $this->assertNull($assistant->reply($ds, 'Only rows with a website', $state));
        $this->assertSame([0, []], [$this->fake->calls, $this->answerLines($ds->id)], 'no call, nothing charged');
    }

    /**
     * The ruling (progress.md, routed to E7): words the grammar rule takes for a question (a "?" in any language) that the model
     * reads as a change are not answered: one line says so and offers "Send it as a change"; nothing is saved. The call was made
     * and is metered.
     */
    public function test_a_question_the_model_reads_as_a_change_offers_to_send_it_as_one(): void
    {
        [$ds, $state] = $this->done();
        $this->fake->answer = FakeAnswerLlm::answer('', [], [], 'change');
        $assistant = PlanDataAssistant::of($this->svc);
        $words = 'Enlève les lignes sans téléphone ?';
        $this->assertTrue($assistant->takes($words), 'the grammar rule reads it as a question');
        $r = $assistant->reply($ds, $words, $state);
        $this->assertSame(['kind' => 'answer', 'text' => PlanDataAssistant::CHANGE . ' ' . PlanDataAssistant::NOTHING_SAVED, 'facts' => [], 'links' => [], 'sources' => [],
            'credits' => 0.0, 'resend' => true, PlanDataAssistant::READ_AS => 'change'], $r);
        $this->assertSame("That reads as a change to the search, not a question, so I did not answer it. Nothing was saved.", $r['text']);
        // Marked read as a change: after a run the command center hands the words to the change path in the same message (SteerAsk),
        // and shows this line only where there is none; the contract keeps its resend, never the mark.
        $this->assertSame(array_diff_key($r, [PlanDataAssistant::READ_AS => 1]), AssistReply::clean($r), 'the contract keeps its resend');
        $this->assertSame([1, 1], [$this->fake->calls, count($this->answerLines($ds->id))], 'the call was made and is metered');
        $this->assertSame([], $this->svc->steeringNotes($ds->id), 'nothing saved');

        // Sent as a question already (its words a note before): no offer to send it again as a change.
        $again = $assistant->ask($ds, $words, $state, true);
        $this->assertSame([PlanDataAssistant::CHANGE, false], [$again['text'], isset($again['resend'])]);
    }

    /**
     * Live check fix 2: the live check's French instruction ("Remove the offers without a salary?") came back as an answer. The
     * prompt now says a message that asks ScourJet to do something to the search or its rows is a change in any language, even
     * when it ends with "?"; read so, it gets the one line and "Send it as a change".
     */
    public function test_an_instruction_put_as_a_question_in_another_language_is_told_to_be_a_change(): void
    {
        [$ds, $state] = $this->done();
        $this->fake->answer = FakeAnswerLlm::answer('', [], [], 'change');
        $words = 'Enlève les offres sans salaire ?';
        $r = PlanDataAssistant::of($this->svc)->reply($ds, $words, $state);
        $this->assertSame([PlanDataAssistant::CHANGE . ' ' . PlanDataAssistant::NOTHING_SAVED, true], [$r['text'], $r['resend'] ?? false]);
        $system = $this->fake->messages[0]['content'];
        $this->assertStringContainsString('A message that asks ScourJet to do something to the search or its rows (add, remove, drop, keep, only, exclude, include, find '
            . 'more, look elsewhere) is a change, in any language, even when it ends with "?" or is put as a question', $system);
        $this->assertStringContainsString('QUESTION: ' . $words, $this->fake->messages[1]['content']);
    }

    /**
     * Live check fix 3: the model's own lines in the person's language are what the person reads: the change line (the English
     * one only when it gives none), and the note line of words sent as a question (the model told NOTE).
     */
    public function test_the_lines_are_in_the_persons_language(): void
    {
        [$ds, $state] = $this->done();
        $assistant = PlanDataAssistant::of($this->svc);
        $line = "Cela se lit comme un changement de la recherche, pas une question, donc je n'y ai pas répondu. Rien n'a été enregistré.";
        $this->fake->answer = FakeAnswerLlm::answer($line, [], [], 'change');
        $r = $assistant->reply($ds, 'Enlève les offres sans salaire ?', $state);
        $this->assertSame([$line, true], [$r['text'], $r['resend'] ?? false]);

        $this->svc->saveSteering($ds->id, new \App\Lib\Harvester\Steering\SteeringProfile('Montrez le coût'), 'Montrez le coût');
        $this->fake->answer = FakeAnswerLlm::answer('Oui: la recherche a dépensé 300 crédits.') + ['note_line' => 'Votre note est toujours enregistrée. Supprimez-la si vous vouliez seulement la réponse.'];
        $r = $assistant->ask($ds, 'Montrez le coût', $state, true);
        $this->assertSame("Oui: la recherche a dépensé 300 crédits.\nVotre note est toujours enregistrée. Supprimez-la si vous vouliez seulement la réponse.", $r['text']);
        $this->assertStringContainsString("NOTE: these words are saved as a note too, which steers the next run.\nQUESTION: Montrez le coût", $this->fake->messages[1]['content']);
        // A note line the model gives when NOTE was not given is never said.
        $r = $assistant->reply($ds, 'Combien de lignes ont un site ?', $state);
        $this->assertSame('Oui: la recherche a dépensé 300 crédits.', $r['text']);
        $this->assertStringNotContainsString('NOTE: ', $this->fake->messages[1]['content']);
    }

    /**
     * Live check fix 1: "Did you use the google jobs API?" got "I don't know from this search" though the plan read job listings
     * (serp.jobs): the prompt now says what each tool is and whose it is, from the tool knowledge base and providers.yml.
     */
    public function test_the_prompt_names_each_tool_of_the_plan_in_plain_words(): void
    {
        [$ds, $state] = $this->done();
        $plan = $this->svc->getPlan($ds->id);
        (new \App\Lib\Harvester\Repository\File\FilePlanVersionRepository($this->dir . '/plans'))->save(new \App\Lib\Harvester\Domain\PlanVersion($plan->id, $ds->id,
            $plan->version, $plan->cycle, $plan->body + ['inputs' => [['query' => 'remote roles', 'params' => ['search_type' => 'jobs']]]],
            $plan->status, $plan->provenance, $plan->feasibility, $plan->creditEstimate, $plan->createdAt, $plan->approvedAt));
        $this->fake->answer = FakeAnswerLlm::answer('Yes: run 1 read job listings from Google Jobs searches through Ujeebu.');
        $this->assertSame('answer', PlanDataAssistant::of($this->svc)->reply($ds, 'Did you use the google jobs API?', $state)['kind']);
        $user = $this->fake->messages[1]['content'];
        $catalog = \App\Lib\Harvester\Knowledge\ToolCatalog::installed()->tool('serp:jobs');
        // Each source with its tool (the plan card's Sources line), and each tool with what it is and its provider.
        $this->assertStringContainsString('planned sources: ' . $catalog['short'] . ': "remote roles"; ', $user, 'the typed search with its words, named from the catalog');
        $this->assertStringContainsString($catalog['label'] . ' through Ujeebu: ', $user, 'what the tool is, from the catalog and providers.yml');
        $this->assertStringContainsString(\App\Lib\Harvester\Knowledge\ToolCatalog::installed()->tool('serp:search')['label'] . ' through Ujeebu: ', $user);
        $this->assertSame('Google Jobs searches', $catalog['label'], 'the catalog\'s plain name, the one the live check needed');
    }

    /** Routed to E7: phrasings the grammar rule saves as notes are answered when the person asks them as a question. */
    public function test_words_sent_as_a_question_are_answered_whatever_their_grammar(): void
    {
        [$ds, $state] = $this->done();
        $assistant = PlanDataAssistant::of($this->svc);
        foreach (['Tell me what you will include and exclude', 'Show the cost'] as $n => $words) {
            $this->assertFalse($assistant->takes($words), "$words: a change by the grammar rule");
            $r = $assistant->ask($ds, $words, $state, true);
            $this->assertSame(['answer', 'Run 1 read 3 sites and kept 12 rows.', $n + 1], [$r['kind'], $r['text'], $this->fake->calls], $words . ': no note in these words, no line about one');
            $this->assertStringContainsString('QUESTION: ' . $words, $this->fake->messages[1]['content']);
        }
    }

    /**
     * Review fix 2: words sent as a question after the change path saved them keep their note, which steers the next run; the
     * answer says so on a line of its own. Asked as a plain question, or once the note is deleted, it says nothing of a note.
     */
    public function test_an_answer_to_words_sent_as_a_question_says_their_note_is_still_saved(): void
    {
        [$ds, $state] = $this->done();
        $assistant = PlanDataAssistant::of($this->svc);
        $this->svc->saveSteering($ds->id, new \App\Lib\Harvester\Steering\SteeringProfile('Show the cost'), 'Show the cost');
        $r = $assistant->ask($ds, 'Show the cost', $state, true);
        $this->assertSame("Run 1 read 3 sites and kept 12 rows.\nYour note is still saved. Delete it if you only wanted the answer.", $r['text']);
        $this->assertSame($r, AssistReply::clean($r), 'the line is part of the answer\'s text');
        $this->assertSame('Run 1 read 3 sites and kept 12 rows.', $assistant->ask($ds, 'Show the cost', $state)['text'], 'not sent as a question: no line');

        $note = $this->svc->steeringNotes($ds->id)[0];
        $this->svc->deleteNote($ds->id, (string) $note['id']);
        $this->assertSame('Run 1 read 3 sites and kept 12 rows.', $assistant->ask($ds, 'Show the cost', $state, true)['text'], 'the note deleted: no line');
    }

    public function test_refused_funds_and_ai_down_say_so(): void
    {
        [$ds, $state] = $this->done();
        $assistant = PlanDataAssistant::of($this->svc);

        $this->fake->answer = new AiActionRefused('out_of_credits');
        $this->fake->usage = null;
        $r = $assistant->reply($ds, 'Why only 12 rows?', $state);
        $this->assertSame(['refused', 'funds'], [$r['kind'], $r['reason']]);
        $this->assertSame(AssistReply::funds(new AiActionRefused('out_of_credits'))['message'], $r['message']);
        $this->assertSame([], $this->answerLines($ds->id), 'refused: nothing spent, nothing recorded');

        // Self-hosted (this test's edition) an unusable answer's tokens are the person's own AI bill: it says nothing of charges.
        $this->fake->answer = new \RuntimeException('no answer');
        $r = $assistant->reply($ds, 'Why only 12 rows?', $state);
        $this->assertSame(['kind' => 'command', 'name' => 'answer', 'result' => 'I could not answer. No answer came back. Try again.'], $r);

        $this->fake->answer = FakeAnswerLlm::answer('');   // an answer with no words: none
        $this->assertSame(PlanDataAssistant::AI_DOWN_SELF_HOSTED, $assistant->reply($ds, 'Why only 12 rows?', $state)['result']);

        // Hosted, an unusable answer is ScourJet's own cost: it says nothing was charged.
        $hosted = new PlanDataAssistant(new \App\Lib\Harvester\Assist\QuestionText(), new \App\Lib\Harvester\Assist\AssistContext($this->svc), $this->svc->answers(), true);
        $this->assertSame(['kind' => 'command', 'name' => 'answer', 'result' => 'I could not answer: the AI did not answer. Nothing was charged. Try again.'],
            $hosted->reply($ds, 'Why only 12 rows?', $state));
        $this->assertSame([], $this->answerLines($ds->id), 'no tokens used, nothing recorded');
        $this->assertSame([], $this->svc->steeringNotes($ds->id), 'nothing saved');
        // Hosted, an answer that used tokens and cannot be used is ScourJet's own cost, never the account's
        // (AiActionBillingTest::test_a_questions_answer_is_debited_once_and_one_with_no_answer_is_not_charged).
    }

    public function test_it_answers_with_an_ai_only_and_makes_no_proposals(): void
    {
        $this->assertNull(PlanDataAssistant::of(RunServiceFactory::fileBacked($this->dir . '/none')), 'no AI, no assistant: the free reply stays');
        $assistant = PlanDataAssistant::of($this->svc);
        $this->assertInstanceOf(QuestionAssistant::class, $assistant);
        [$ds] = $this->done();
        $this->assertNull($assistant->answer($ds, 'p1', 'apply'));
    }

    /** The app's own service installs it (production); a service a test sets gets none, and takes back the one installed. */
    public function test_the_app_installs_it_where_there_is_an_ai(): void
    {
        RunServiceProvider::reset();
        AssistantProvider::set(null);
        putenv('SCOURJET_STORAGE=' . $this->dir . '/app');
        putenv('ANTHROPIC_API_KEY=test-key-never-used');
        try {
            $svc = RunServiceProvider::resolve();
            $this->assertInstanceOf(PlanDataAssistant::class, AssistantProvider::get());
            $this->assertSame($svc, RunServiceProvider::resolve());
            RunServiceProvider::set($this->svc);
            $this->assertNull(AssistantProvider::get(), 'a service a test sets gets none');

            RunServiceProvider::reset();
            putenv('ANTHROPIC_API_KEY');
            RunServiceProvider::resolve();
            $this->assertNull(AssistantProvider::get(), 'no AI, none');

            $mine = PlanDataAssistant::of($this->svc);
            AssistantProvider::set($mine);
            RunServiceProvider::reset();
            $this->assertSame($mine, AssistantProvider::get(), 'reset takes back only the one it installed');
        } finally {
            RunServiceProvider::reset();
            putenv('SCOURJET_STORAGE');
            putenv('ANTHROPIC_API_KEY');
            \Taphra\Ai\AI::reset();
        }
    }
}
