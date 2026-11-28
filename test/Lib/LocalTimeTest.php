<?php
namespace App\Test\Lib;

use App\Lib\Harvester\Service\{LogRedactor, LogView};
use App\Lib\LocalTime;
use PHPUnit\Framework\TestCase;

/**
 * One clock on a page (the operator, Nov 23: the Log said its first lines in the server's time and its live ones in his):
 * the server writes a time as the moment, the page says it in the reader's zone, and Copy log says the same.
 */
final class LocalTimeTest extends TestCase
{
    public function test_a_time_is_written_as_the_moment_in_utc_for_the_page_to_say_locally(): void
    {
        $this->assertSame('<time datetime="2026-11-23T09:17:11Z" data-local="hm">09:17</time>', LocalTime::tag('2026-11-23T09:17:11Z'));
        $this->assertSame('<time datetime="2026-11-23T09:17:11Z" data-local="hms">09:17:11</time>', LocalTime::tag('2026-11-23T10:17:11+01:00', true), 'any offset, said in UTC');
        $this->assertSame('', LocalTime::tag(''));
        $this->assertSame('', LocalTime::tag('not a time'));
    }

    public function test_copy_log_says_the_readers_clock_when_the_page_sends_it(): void
    {
        $e = ['ts' => '2026-11-23T09:17:11Z', 'message' => 'search: dentists', 'stage' => 'search', 'type' => 'progress'];
        $r = new LogRedactor(false);
        $this->assertStringStartsWith('09:17:11 ', LogView::copyLine($e, $r), 'no clock sent: UTC');
        $this->assertStringStartsWith('10:17:11 ', LogView::copyLine($e, $r, 60), 'an hour east');
        $this->assertStringStartsWith('04:47:11 ', LogView::copyLine($e, $r, -270), 'four and a half hours west');
    }
}
