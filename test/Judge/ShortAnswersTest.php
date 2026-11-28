<?php
namespace App\Test\Judge;

use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Row;
use PHPUnit\Framework\TestCase;

/**
 * The parked change short_answers: the listing read and the relevance judge are asked for shorter
 * answers (no empty fields; reasons only where they are read). What is read from an answer is the
 * same: a row without a field is the row with that field empty, a verdict without its reasons
 * keeps the row as one with them does.
 */
final class ShortAnswersTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void { $this->clearSwitches(); }

    protected function tearDown(): void { $this->restoreSwitches(); }

    public function test_the_listing_read_is_asked_to_leave_out_what_an_entry_does_not_show(): void
    {
        $llm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'A', 'city' => 'X', 'website' => ''], ['name' => 'B', 'city' => 'Y', 'website' => '']]]);
        $off = (new LlmExtractor($llm, 'm'))->rows('A in X. B in Y.', ['name', 'city', 'website']);
        $this->assertStringContainsString('Use an empty string for any field not present', $llm->lastSystemMessage());

        putenv('SJ_PARKED_ON=short_answers');
        $llm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'A', 'city' => 'X'], ['name' => 'B', 'city' => 'Y']]]);
        $on = (new LlmExtractor($llm, 'm'))->rows('A in X. B in Y.', ['name', 'city', 'website']);
        $this->assertStringContainsString('Leave out of a row any field the entry does not show', $llm->lastSystemMessage());
        $this->assertStringNotContainsString('Use an empty string', $llm->lastSystemMessage());

        $norm = static fn(array $rows): array => array_map(static fn(array $r): array => array_filter($r, static fn($v): bool => $v !== '' && $v !== null), $rows);
        $this->assertSame($norm($off), $norm($on), 'the same rows read');
    }

    public function test_the_judge_is_asked_for_reasons_only_where_they_are_read_and_its_verdicts_keep_the_same_rows(): void
    {
        $rows = [new Row(data: ['name' => 'Clinic A']), new Row(data: ['name' => 'Expo B'])];
        $answer = static fn(bool $short): array => ['verdicts' => [
            ['index' => 0, 'on_target' => true, 'plausible' => true, 'completeness' => 1, 'confidence' => 0.9, 'escalate' => false, 'on_subject' => 'yes', 'subject_confidence' => 0.9]
                + ($short ? [] : ['subject_quote' => 'Clinic A', 'subject_reason' => 'a clinic', 'missing_fields' => []]),
            ['index' => 1, 'on_target' => true, 'plausible' => true, 'completeness' => 1, 'confidence' => 0.9, 'escalate' => false, 'on_subject' => 'no', 'subject_confidence' => 0.9,
                'subject_quote' => 'Expo B', 'subject_reason' => 'a trade show'] + ($short ? [] : ['missing_fields' => []]),
        ]];

        $llm = (new FakeLlm())->pushExtract($answer(false));
        $off = (new RowJudge($llm, 'm'))->judgeBatch($rows, 'clinics in town', ['name']);
        $this->assertStringNotContainsString('Keep each verdict short', $llm->lastSystemMessage());
        $offNotes = [$rows[0]->provenance['subject'] ?? null, $rows[1]->provenance['subject'] ?? null];

        putenv('SJ_PARKED_ON=short_answers');
        $rows = [new Row(data: ['name' => 'Clinic A']), new Row(data: ['name' => 'Expo B'])];
        $llm = (new FakeLlm())->pushExtract($answer(true));
        $on = (new RowJudge($llm, 'm'))->judgeBatch($rows, 'clinics in town', ['name']);
        $this->assertStringContainsString('leave subject_quote and subject_reason out when on_subject is "yes"', $llm->lastSystemMessage());

        $this->assertSame([$off[0]->onTarget, $off[1]->onTarget, $off[0]->subject, $off[1]->subject], [$on[0]->onTarget, $on[1]->onTarget, $on[0]->subject, $on[1]->subject]);
        $this->assertSame($offNotes, [$rows[0]->provenance['subject'] ?? null, $rows[1]->provenance['subject'] ?? null], 'the same subject notes: none for a row on the subject');
    }
}
