<?php
namespace App\Test\Extract;

use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Llm\FakeLlm;
use PHPUnit\Framework\TestCase;

/** A listing read told what one row of the search is reads rows of that kind only. */
final class LlmExtractorEntityTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void
    {
        $this->clearSwitches();   // the switches as committed whatever the suite's environment says,
        $this->parked([], ['evidence_gate']);   // and the evidence gate (on as committed) off: each test turns it on
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    public function test_a_listing_read_told_what_one_row_is_reads_rows_of_that_kind_only(): void
    {
        $llm = (new FakeLlm())->pushExtract(['rows' => []])->pushExtract(['rows' => []]);
        $x = new LlmExtractor($llm, 'm');

        $x->rows('text', ['name'], 'https://x.test/', 'video channel');
        $this->assertStringContainsString('Each row is one video channel', $llm->promptText(0));

        $x->rows('text', ['name'], 'https://x.test/');
        $this->assertStringNotContainsString('Each row is one', $llm->promptText(1), 'unsaid: the prompt as it was');
    }

    public function test_with_the_evidence_gate_the_reader_is_told_to_fill_a_field_only_from_what_the_page_shows(): void
    {
        $llm = (new FakeLlm())->pushExtract(['rows' => []])->pushExtract(['name' => 'x'])->pushExtract(['rows' => []]);
        $x = new LlmExtractor($llm, 'm');
        $this->parked(['evidence_gate']);
        try {
            $x->rows('text', ['name'], 'https://x.test/');
            $x->record('text', ['name'], 'https://x.test/');
        } finally {
            $this->parked([], ['evidence_gate']);
        }
        $this->assertStringContainsString(\App\Lib\Engine\Evidence\EvidenceGate::READER_LINE, $llm->promptText(0));
        $this->assertStringContainsString(\App\Lib\Engine\Evidence\EvidenceGate::READER_LINE, $llm->promptText(1));
        $x->rows('text', ['name'], 'https://x.test/');
        $this->assertStringNotContainsString('Fill a field only with what this page itself shows', $llm->promptText(2), 'off: the prompt as it was, so recorded answers replay');
    }
}
