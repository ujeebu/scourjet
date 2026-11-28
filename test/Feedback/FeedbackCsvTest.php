<?php
namespace App\Test\Feedback;

use App\Lib\Harvester\Feedback\FeedbackCsv;
use PHPUnit\Framework\TestCase;

class FeedbackCsvTest extends TestCase
{
    public function test_parses_action_and_reason_rows_ignoring_blanks(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fb');
        file_put_contents($file, "row_id,name,action,reason\n"
            . "1,Cabinet A,boost,great clinic\n"
            . "2,Lab X,exclude,this is a lab\n"
            . "3,Cabinet C,,\n");

        $items = FeedbackCsv::parse($file);
        unlink($file);

        $this->assertCount(2, $items);
        $this->assertSame('1', $items[0]['row_id']);
        $this->assertSame('boost', $items[0]['verdict']);
        $this->assertSame('great clinic', $items[0]['reason']);
        $this->assertSame('exclude', $items[1]['verdict']);
        $this->assertSame(['row_id' => '2', 'name' => 'Lab X'], $items[1]['row']);
    }

    public function test_exclude_and_boost_items_gain_empty_corrected_value(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fb');
        file_put_contents($file, "row_id,name,action,reason\n"
            . "1,Cabinet A,boost,great clinic\n"
            . "2,Lab X,exclude,this is a lab\n");

        $items = FeedbackCsv::parse($file);
        unlink($file);

        $this->assertArrayHasKey('corrected_value', $items[0]);
        $this->assertSame('', $items[0]['corrected_value']);
        $this->assertArrayHasKey('corrected_value', $items[1]);
        $this->assertSame('', $items[1]['corrected_value']);
    }

    public function test_parses_correct_action_with_corrected_value(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fb');
        file_put_contents($file, "row_id,name,action,reason,corrected_value\n"
            . "5,dr.casablanca.ma,correct,name looks like a hostname,Dr Mohamed Benali\n");

        $items = FeedbackCsv::parse($file);
        unlink($file);

        $this->assertCount(1, $items);
        $this->assertSame('correct', $items[0]['verdict']);
        $this->assertSame('Dr Mohamed Benali', $items[0]['corrected_value']);
        $this->assertSame('name looks like a hostname', $items[0]['reason']);
    }

    public function test_parse_guidance_extracts_leading_guidance_comments(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fb');
        file_put_contents($file, "# guidance: Focus only on private clinics.\n"
            . "# guidance: Skip anything that looks like a pharmacy.\n"
            . "row_id,name,action,reason\n"
            . "1,Cabinet A,boost,good\n");

        $guidance = FeedbackCsv::parseGuidance($file);
        unlink($file);

        $this->assertStringContainsString('Focus only on private clinics', $guidance);
        $this->assertStringContainsString('Skip anything that looks like a pharmacy', $guidance);
    }

    public function test_parse_guidance_returns_empty_when_no_guidance_lines(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fb');
        file_put_contents($file, "row_id,name,action,reason\n"
            . "1,Cabinet A,boost,good\n");

        $guidance = FeedbackCsv::parseGuidance($file);
        unlink($file);

        $this->assertSame('', $guidance);
    }
}
