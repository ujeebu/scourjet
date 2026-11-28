<?php
namespace App\Test\Steering;

use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Steering\FeedbackProposer;
use PHPUnit\Framework\TestCase;

class FeedbackProposerTest extends TestCase
{
    private const SCHEMA_FIELDS = ['name', 'phone', 'address', 'url'];

    /** @return list<array<string,mixed>> */
    private function buildRows(int $count = 5): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'name'    => "Cabinet {$i}",
                'phone'   => $i % 2 === 0 ? "0522-{$i}" : '',
                'address' => "Rue {$i}, Casablanca",
                'url'     => "https://example.com/dentist-{$i}",
            ];
        }
        return $rows;
    }

    /** @return array{summary:string,blanket_guidance:string,pattern_rules:list<array<string,mixed>>,row_marks:list<array<string,mixed>>> */
    private function buildCannedProposal(int $rowMarkCount = 80): array
    {
        $rowMarks = [];
        for ($i = 0; $i < $rowMarkCount; $i++) {
            $rowMarks[] = ['row_id' => $i, 'action' => 'exclude', 'reason' => "Suspicious row {$i}"];
        }
        return [
            'summary'          => 'Dataset has several quality issues including name-host matches and low coverage.',
            'blanket_guidance' => 'Vary SERP terms; prefer clinic-type listings over directory aggregators.',
            'pattern_rules'    => [
                ['action' => 'correct', 'field' => 'name', 'contains' => 'cabinet', 'reason' => 'Normalize cabinet names'],
                ['action' => 'exclude', 'field' => 'name', 'contains' => 'Lab', 'reason' => 'Exclude labs'],
            ],
            'row_marks' => $rowMarks,
        ];
    }

    // ── Test 1: aggregate always present ─────────────────────────────────────

    public function test_aggregate_fields_always_returned(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->buildCannedProposal());
        $proposer = new FeedbackProposer($llm, 'claude-sonnet-4-6');
        $config = ['ai_row_feedback' => 'on', 'ai_row_threshold' => 300, 'max_ai_rows' => 50];

        $result = $proposer->propose('Find dentists in Casablanca', $this->buildRows(), self::SCHEMA_FIELDS, $config);

        $this->assertNotEmpty($result['summary'], 'summary must be non-empty');
        $this->assertNotEmpty($result['blanket_guidance'], 'blanket_guidance must be non-empty');
        $this->assertNotEmpty($result['pattern_rules'], 'pattern_rules must be non-empty');
        $this->assertArrayHasKey('summary', $result);
        $this->assertArrayHasKey('blanket_guidance', $result);
        $this->assertArrayHasKey('pattern_rules', $result);
        $this->assertArrayHasKey('row_marks', $result);
    }

    // ── Test 2: off → no row marks ────────────────────────────────────────

    public function test_off_mode_produces_no_row_marks(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->buildCannedProposal(80));
        $proposer = new FeedbackProposer($llm, 'claude-sonnet-4-6');
        $config = ['ai_row_feedback' => 'off', 'ai_row_threshold' => 300, 'max_ai_rows' => 50];

        $result = $proposer->propose('Find dentists', $this->buildRows(5), self::SCHEMA_FIELDS, $config);

        $this->assertSame([], $result['row_marks'], 'row_marks must be empty when ai_row_feedback is off');
    }

    // ── Test 3: auto over threshold → no row marks ───────────────────────

    public function test_auto_over_threshold_produces_no_row_marks(): void
    {
        // 10 rows with threshold=5 → auto fires row-level only when count <= threshold → 10 > 5 → off
        $llm = (new FakeLlm())->pushExtract($this->buildCannedProposal(80));
        $proposer = new FeedbackProposer($llm, 'claude-sonnet-4-6');
        $config = ['ai_row_feedback' => 'auto', 'ai_row_threshold' => 5, 'max_ai_rows' => 50];

        $result = $proposer->propose('Find dentists', $this->buildRows(10), self::SCHEMA_FIELDS, $config);

        $this->assertSame([], $result['row_marks'], 'row_marks must be empty when auto mode and count exceeds threshold');
    }

    // ── Test 4: on → row marks capped at max_ai_rows ─────────────────────

    public function test_on_mode_caps_row_marks_at_max_ai_rows(): void
    {
        // LLM returns 80 row_marks; max_ai_rows = 50 → expect exactly 50
        $llm = (new FakeLlm())->pushExtract($this->buildCannedProposal(80));
        $proposer = new FeedbackProposer($llm, 'claude-sonnet-4-6');
        $config = ['ai_row_feedback' => 'on', 'ai_row_threshold' => 300, 'max_ai_rows' => 50];

        $result = $proposer->propose('Find dentists', $this->buildRows(5), self::SCHEMA_FIELDS, $config);

        $this->assertCount(50, $result['row_marks'], 'row_marks must be capped at max_ai_rows (50)');
    }

    // ── Additional: auto under threshold → row marks present ─────────────

    public function test_auto_under_threshold_allows_row_marks(): void
    {
        $marks = [
            ['row_id' => 0, 'action' => 'exclude', 'reason' => 'bad row'],
        ];
        $proposal = $this->buildCannedProposal(0);
        $proposal['row_marks'] = $marks;

        $llm = (new FakeLlm())->pushExtract($proposal);
        $proposer = new FeedbackProposer($llm, 'claude-sonnet-4-6');
        // 5 rows, threshold 300 → 5 <= 300 → row level active
        $config = ['ai_row_feedback' => 'auto', 'ai_row_threshold' => 300, 'max_ai_rows' => 50];

        $result = $proposer->propose('Find dentists', $this->buildRows(5), self::SCHEMA_FIELDS, $config);

        $this->assertNotEmpty($result['row_marks'], 'row_marks should be present when auto + count <= threshold');
    }

    // ── Additional: verify LLM is called exactly once ─────────────────────

    public function test_exactly_one_llm_call(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->buildCannedProposal());
        $proposer = new FeedbackProposer($llm, 'test-model');
        $config = ['ai_row_feedback' => 'on', 'ai_row_threshold' => 300, 'max_ai_rows' => 50];

        $proposer->propose('Find dentists', $this->buildRows(), self::SCHEMA_FIELDS, $config);

        $this->assertCount(1, $llm->calls, 'FeedbackProposer must issue exactly one LLM call');
        $this->assertSame('extract', $llm->calls[0]['kind']);
    }

    // ── Additional: system message content sanity ─────────────────────────

    public function test_system_message_mentions_data_quality(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->buildCannedProposal());
        $proposer = new FeedbackProposer($llm, 'test-model');
        $config = ['ai_row_feedback' => 'off', 'ai_row_threshold' => 300, 'max_ai_rows' => 50];

        $proposer->propose('Objective here', $this->buildRows(), self::SCHEMA_FIELDS, $config);

        $this->assertStringContainsStringIgnoringCase('data-quality', $llm->lastSystemMessage());
    }

    // ── Additional: empty LLM response → safe defaults ───────────────────

    public function test_empty_llm_response_returns_safe_defaults(): void
    {
        $llm = (new FakeLlm())->pushExtract([]);
        $proposer = new FeedbackProposer($llm, 'test-model');
        $config = ['ai_row_feedback' => 'on', 'ai_row_threshold' => 300, 'max_ai_rows' => 50];

        $result = $proposer->propose('Find dentists', $this->buildRows(), self::SCHEMA_FIELDS, $config);

        $this->assertSame('', $result['summary']);
        $this->assertSame('', $result['blanket_guidance']);
        $this->assertSame([], $result['pattern_rules']);
        $this->assertSame([], $result['row_marks']);
    }
}
