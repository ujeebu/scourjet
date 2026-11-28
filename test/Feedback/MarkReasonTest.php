<?php
namespace App\Test\Feedback;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Feedback\MarkReason;
use PHPUnit\Framework\TestCase;

class MarkReasonTest extends TestCase
{
    private static function row(string $state, ?string $reason, ?string $code = null, array $notes = []): DatasetRow
    {
        return new DatasetRow('r1', 'd1', 1, ['name' => 'A'], [], [], 0, $state, $reason, 'k', notes: $notes, reviewCode: $code);
    }

    public function test_free_text_cut_reasons_map_to_codes_by_keyword_else_other(): void
    {
        $this->assertSame('duplicate', MarkReason::fromText('cut', 'Duplicate of row 4'));
        $this->assertSame('not_entity', MarkReason::fromText('cut', 'this is a directory page'));
        $this->assertSame('not_entity', MarkReason::fromText('cut', 'Category, not a business'));
        $this->assertSame('outside_area', MarkReason::fromText('cut', 'outside the area'));
        $this->assertSame('outside_area', MarkReason::fromText('cut', 'wrong city'));
        $this->assertSame('wrong_entity', MarkReason::fromText('cut', 'irrelevant'));
        $this->assertSame('other', MarkReason::fromText('cut', 'meh'));
        $this->assertSame('other', MarkReason::fromText('cut', ''));
    }

    public function test_a_keep_is_verified_only_when_its_text_says_so(): void
    {
        $this->assertSame('verified', MarkReason::fromText('kept', 'checked by phone'));
        $this->assertSame('other', MarkReason::fromText('kept', 'nice one'));
        $this->assertNull(MarkReason::fromText('kept', ''));
        $this->assertNull(MarkReason::fromText('pending', 'whatever'));
    }

    public function test_a_rows_code_is_its_saved_one_else_its_text_mapped(): void
    {
        $this->assertSame('outside_area', MarkReason::of(self::row('cut', 'dup', 'outside_area')));
        $this->assertSame('duplicate', MarkReason::of(self::row('cut', 'dup')));
        $this->assertSame('other', MarkReason::of(self::row('cut', null)));
        $this->assertNull(MarkReason::of(self::row('kept', null)));
        $this->assertNull(MarkReason::of(self::row('pending', 'dup')));
        // The engine's own relevance cut is no user mark.
        $this->assertNull(MarkReason::of(self::row('cut', 'Outside the area', null, ['relevance' => ['cut' => true]])));
    }

    public function test_codes_are_valid_only_for_their_mark(): void
    {
        $this->assertTrue(MarkReason::valid('cut', 'duplicate'));
        $this->assertFalse(MarkReason::valid('keep', 'duplicate'));
        $this->assertTrue(MarkReason::valid('keep', 'verified'));
        $this->assertTrue(MarkReason::valid('cell', 'other_entity'));
        $this->assertFalse(MarkReason::valid('cell', 'verified'));
    }
}
