<?php
namespace App\Test\Judge;

use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Row;
use PHPUnit\Framework\TestCase;

class RowJudgeTest extends TestCase
{
    public function test_maps_llm_output_to_verdict_and_includes_context_in_prompt(): void
    {
        $llm = (new FakeLlm())->pushExtract([
            'completeness' => 0.66, 'on_target' => true, 'plausible' => true,
            'confidence' => 0.9, 'missing_fields' => ['email'], 'escalate' => true,
        ]);
        $judge = new RowJudge($llm, 'claude-haiku-4-5-20251001');
        $row = new Row(data: ['name' => 'Zenith Dental Austin', 'phone' => '+15125550142'], missingFields: ['email']);

        $verdict = $judge->judge($row, 'Find dentists in Austin', ['name', 'phone', 'email'],
            ['guidance' => 'Prefer independent practices over chains.']);

        $this->assertSame(0.66, $verdict->completeness);
        $this->assertTrue($verdict->onTarget);
        $this->assertTrue($verdict->escalate);
        $this->assertSame(['email'], $verdict->missingFields);

        $prompt = $llm->promptText(0);
        $this->assertStringContainsString('Find dentists in Austin', $prompt);
        $this->assertStringContainsString('Zenith Dental Austin', $prompt);
        $this->assertStringContainsString('independent practices', $prompt);
        $this->assertSame('claude-haiku-4-5-20251001', $llm->calls[0]['opts']['model']);
    }

    public function test_judge_batch_returns_verdict_per_index_in_one_call(): void
    {
        $llm = (new FakeLlm())->pushExtract(['verdicts' => [
            ['index' => 0, 'on_target' => true,  'plausible' => true, 'completeness' => 1.0, 'confidence' => 0.9, 'escalate' => false],
            ['index' => 1, 'on_target' => false, 'plausible' => true, 'completeness' => 0.3, 'confidence' => 0.7, 'escalate' => false],
        ]]);
        $judge = new RowJudge($llm, 'haiku');
        $rows = [new Row(data: ['name' => 'A']), new Row(data: ['name' => 'B'])];

        $verdicts = $judge->judgeBatch($rows, 'Find dentists in Austin', ['name']);

        $this->assertCount(2, $verdicts);
        $this->assertTrue($verdicts[0]->onTarget);
        $this->assertFalse($verdicts[1]->onTarget);
        $this->assertCount(1, $llm->calls, 'one LLM call for the whole batch');
    }

    /**
     * The conferences re-canary of 2026-11-24 (run 1b): the judge answered its verdicts as one string of malformed JSON, and
     * the foreach over it raised a PHP warning. An answer whose verdicts are not a list of verdicts is unreadable: no
     * verdict for that batch (its rows keep the gate's decision, as when the judge fails), never a warning; a malformed
     * verdict in a list is passed over, the others read.
     */
    public function test_verdicts_given_as_a_string_are_an_unreadable_answer_never_a_warning(): void
    {
        $recorded = '[{"index":0,"completeness":0.2,"confidence":0.5,"escalate":false,"missing_fields":["start_date","end_date","city"],'
            . '"on_subject":"unsure","on_target":true,"plausible":true,"subject_confidence":0.5,"subject_quote":"",'
            . '"subject_reason":"Tech-focused conference name, but no year, location or dates given to confirm 2027 Europe.","}"]}]';
        $llm = (new FakeLlm())->pushExtract(['verdicts' => $recorded])
            ->pushExtract(['verdicts' => ['not a verdict', ['index' => 1, 'on_target' => false, 'plausible' => true], ['on_target' => true]]]);
        $judge = new RowJudge($llm, 'haiku');
        $warnings = [];
        set_error_handler(static function (int $no, string $msg) use (&$warnings): bool { $warnings[] = $msg; return true; });
        try {
            $first = $judge->judgeBatch([new Row(data: ['name' => 'GITEX AI Europe'])], 'Collect tech conferences in Europe in 2027', ['name']);
            $second = $judge->judgeBatch([new Row(data: ['name' => 'A']), new Row(data: ['name' => 'B'])], 'Find dentists', ['name']);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings);
        $this->assertSame([], $first, 'no verdict: the row keeps the gate\'s decision');
        $this->assertSame([1], array_keys($second), 'the readable verdict is read, the others passed over');
        $this->assertFalse($second[1]->onTarget);
    }

    public function test_the_judge_is_told_what_one_row_is_and_rejects_another_kind(): void
    {
        $llm = (new FakeLlm())->pushExtract(['verdicts' => []])->pushExtract(['verdicts' => []]);
        $judge = new RowJudge($llm, 'haiku');

        $judge->judgeBatch([new Row(data: ['name' => 'A'])], 'Find channels', ['name'], [], 20, 'video channel');
        $this->assertStringContainsString('ONE ROW IS: video channel', $llm->promptText(0));
        $this->assertStringContainsString('another kind of thing', $llm->promptText(0));

        $judge->judgeBatch([new Row(data: ['name' => 'A'])], 'Find channels', ['name']);
        $this->assertStringNotContainsString('ONE ROW IS', $llm->promptText(1), 'unsaid: the prompt as it was');
    }

    public function test_the_subject_of_the_request_is_checked_and_an_off_subject_row_keeps_its_quote(): void
    {
        $llm = (new FakeLlm())->pushExtract(['verdicts' => [
            ['index' => 0, 'on_target' => true, 'plausible' => true, 'completeness' => 1.0, 'confidence' => 0.9, 'escalate' => false,
                'on_subject' => 'no', 'subject_confidence' => 0.9, 'subject_quote' => 'SpaceOps 2027', 'subject_reason' => 'a space operations conference'],
            ['index' => 1, 'on_target' => true, 'plausible' => true, 'completeness' => 1.0, 'confidence' => 0.9, 'escalate' => false,
                'on_subject' => 'yes', 'subject_confidence' => 0.9],
            ['index' => 2, 'on_target' => true, 'plausible' => true, 'completeness' => 1.0, 'confidence' => 0.9, 'escalate' => false,
                'on_subject' => 'no', 'subject_confidence' => 0.9, 'subject_quote' => 'a construction fair', 'subject_reason' => 'construction'],
            ['index' => 3, 'on_target' => true, 'plausible' => true, 'completeness' => 1.0, 'confidence' => 0.9, 'escalate' => false,
                'on_subject' => 'no', 'subject_confidence' => 0.6, 'subject_quote' => 'BIM World 2027', 'subject_reason' => 'construction software'],
            ['index' => 4, 'on_target' => true, 'plausible' => true, 'completeness' => 1.0, 'confidence' => 0.9, 'escalate' => false],
        ]]);
        $judge = new RowJudge($llm, 'haiku');
        $rows = [new Row(data: ['conference_name' => 'SpaceOps 2027', 'city' => 'Montreal']), new Row(data: ['conference_name' => 'Web Summit 2027']),
            new Row(data: ['conference_name' => 'BIMWORLD']), new Row(data: ['conference_name' => 'BIM World 2027']), new Row(data: ['conference_name' => 'X'])];

        $verdicts = $judge->judgeBatch($rows, 'Collect tech conferences in Europe in 2027', ['conference_name'], [], 20, 'tech conference');

        $prompt = $llm->promptText(0);
        $this->assertStringContainsString('on_subject', $prompt);
        $this->assertStringContainsString('SUBJECT', $prompt);
        $this->assertSame('no', $verdicts[0]->subject);
        $this->assertSame(['class' => 'off', 'quote' => 'SpaceOps 2027', 'reason' => 'a space operations conference'], $rows[0]->provenance['subject'] ?? null,
            'the verdict goes with the row: the pass end cuts it reversibly (Service\RelevanceCuts)');
        $this->assertArrayNotHasKey('subject', $rows[1]->provenance, 'on the subject: nothing to note');
        $this->assertSame('unsure', $rows[2]->provenance['subject']['class'] ?? null, 'a quote that is not one of the row\'s own values is no evidence');
        $this->assertSame('unsure', $rows[3]->provenance['subject']['class'] ?? null, 'not confident: kept and flagged');
        $this->assertArrayNotHasKey('subject', $rows[4]->provenance, 'no answer: nothing noted');
        $this->assertTrue($verdicts[0]->onTarget, 'the subject never drops a row: it is cut reversibly at the pass end');
    }
}
