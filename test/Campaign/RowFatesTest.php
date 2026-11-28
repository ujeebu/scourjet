<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\Campaign\RowFates;
use PHPUnit\Framework\TestCase;

/** What became of the rows past the gate, counted, said in one line and read back. */
final class RowFatesTest extends TestCase
{
    public function test_a_page_line_says_what_was_stored_then_what_was_not_and_why(): void
    {
        $f = new RowFates();
        $f->note(RowFates::STORED, 12);
        $f->note(RowFates::MERGED, 3);
        $f->note(RowFates::TARGET_MET, 8);
        $f->note(RowFates::ROW_CHECK, 5);
        $f->note(RowFates::DUPLICATE, 0);

        $this->assertSame('rows past the gate: 28; stored 12, merged 3; not stored: row_check 5, target_met 8', $f->line());
        $this->assertSame(['passed_gate' => 28, 'stored' => 12, 'merged' => 3, 'row_check' => 5, 'target_met' => 8, 'not_stored' => 13], $f->summary());
        $this->assertSame(13, $f->lost());
        $this->assertFalse($f->allNew());
    }

    public function test_a_line_reads_back_as_its_counts(): void
    {
        $f = new RowFates();
        $f->note(RowFates::STORED_PAST_TARGET, 4);
        $f->note(RowFates::NAMED_ONLY, 2);
        $f->note(RowFates::STORED, 1);

        $this->assertSame($f->summary(), RowFates::parse($f->line()));
        $this->assertNull(RowFates::parse('scoring: 3 of 4 rows passed the gate'));
        $this->assertNull(RowFates::parse('rows past the gate: soon'));
    }

    public function test_a_page_whose_rows_were_all_stored_new_needs_no_line(): void
    {
        $f = new RowFates();
        $f->note(RowFates::STORED, 2);
        $this->assertTrue($f->allNew());
        $f->note(RowFates::STORED_PAST_TARGET, 1);
        $this->assertFalse($f->allNew(), 'a row stored past the target is said');
        $this->assertSame([], (new RowFates())->summary(), 'nothing past the gate: no counts');
    }

    public function test_what_the_sink_answered_is_a_fate(): void
    {
        $this->assertSame(RowFates::STORED, RowFates::ofUpsert('inserted'));
        $this->assertSame(RowFates::STORED_PAST_TARGET, RowFates::ofUpsert('inserted', true));
        $this->assertSame(RowFates::MERGED, RowFates::ofUpsert('merged'));
        $this->assertSame(RowFates::EXCLUDED, RowFates::ofUpsert('excluded'));
        $this->assertSame(RowFates::HALTED, RowFates::ofUpsert('halted'));
        $this->assertSame(RowFates::DUPLICATE, RowFates::ofUpsert('duplicate'));
    }

    public function test_pages_add_up_to_the_pass_and_an_unknown_fate_is_a_mistake(): void
    {
        $pass = new RowFates();
        foreach ([[RowFates::STORED, 2], [RowFates::TARGET_MET, 3]] as [$fate, $n]) {
            $page = new RowFates();
            $page->note($fate, $n);
            $pass->add($page);
        }
        $this->assertSame(5, $pass->total());
        $this->assertSame(3, $pass->count(RowFates::TARGET_MET));
        $this->expectException(\InvalidArgumentException::class);
        $pass->note('lost_somehow');
    }
}
