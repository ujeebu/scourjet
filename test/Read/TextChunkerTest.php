<?php
namespace App\Test\Read;

use App\Lib\Harvester\Read\TextChunker;
use PHPUnit\Framework\TestCase;

class TextChunkerTest extends TestCase
{
    public function test_long_text_is_split_on_block_boundaries_under_cap(): void
    {
        $blocks = [];
        for ($i = 1; $i <= 40; $i++) {
            $blocks[] = "## Entry {$i}\n- name {$i}, street {$i}\n- phone 555-{$i}\n";
        }
        $text = implode("\n", $blocks);
        $chunks = TextChunker::split($text, 500, 100);

        $this->assertGreaterThan(2, count($chunks));
        foreach ($chunks as $c) {
            $this->assertLessThanOrEqual(500, mb_strlen($c));
            $this->assertStringEndsWith("\n", $c, 'cut on a line boundary');
            $this->assertMatchesRegularExpression('/^(## Entry|- |\n)/', $c, 'starts on a block line');
        }
        // Every entry is whole in at least one chunk; overlap repeats the tail of the previous one.
        foreach ($blocks as $b) {
            $this->assertNotEmpty(array_filter($chunks, fn($c) => str_contains($c, $b)));
        }
        $this->assertStringContainsString(trim(substr($chunks[0], -20)), $chunks[1]);
    }

    public function test_short_text_is_one_chunk_and_a_single_long_line_is_cut_at_spaces(): void
    {
        $this->assertSame(['abc'], TextChunker::split('abc', 100));
        $line = implode(' ', array_fill(0, 200, 'word'));
        $chunks = TextChunker::split($line, 120, 20);
        foreach ($chunks as $c) {
            $this->assertLessThanOrEqual(120, mb_strlen($c));
            $this->assertStringStartsWith('word', ltrim($c));
        }
        $this->assertGreaterThan(1, count($chunks));
    }

    public function test_a_long_single_line_chunks_share_an_overlap(): void
    {
        $words = [];
        for ($i = 1; $i <= 1500; $i++) {
            $words[] = "w{$i}";
        }
        $line = implode(' ', $words);
        $chunks = TextChunker::split($line, 2000, 500);

        $this->assertGreaterThan(2, count($chunks));
        for ($i = 1; $i < count($chunks); $i++) {
            $this->assertLessThanOrEqual(2000, mb_strlen($chunks[$i]));
            $first = explode(' ', $chunks[$i])[0];
            $at = mb_strpos($chunks[$i - 1], ' ' . $first . ' ');
            $this->assertNotFalse($at, 'the chunk starts inside the previous one');
            $shared = mb_strlen($chunks[$i - 1]) - $at;
            $this->assertGreaterThan(300, $shared);
            $this->assertLessThanOrEqual(500, $shared);
        }
        foreach ($words as $w) {
            $this->assertNotEmpty(array_filter($chunks, fn($c) => str_contains(' ' . $c . ' ', " {$w} ")));
        }
    }
}
