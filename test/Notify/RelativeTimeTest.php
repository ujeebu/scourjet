<?php
namespace Test\Notify;

use App\Lib\Notify\RelativeTime;
use PHPUnit\Framework\TestCase;

/**
 * When a notification happened, in words, as the server first draws it (UTC; sj.js says the same
 * in the reader's zone): just now, N min ago, N h ago, yesterday, N days ago, then a short date;
 * the exact date and time for its title.
 */
final class RelativeTimeTest extends TestCase
{
    public function test_the_words_from_just_now_to_a_short_date(): void
    {
        $now = strtotime('2026-11-17T14:30:00Z');
        $at = static fn(string $iso): string => RelativeTime::words($iso, $now);
        $this->assertSame('just now', $at('2026-11-17T14:30:00Z'));
        $this->assertSame('just now', $at('2026-11-17T14:29:01Z'));
        $this->assertSame('just now', $at('2026-11-17T14:31:00Z'), 'a clock a little ahead');
        $this->assertSame('1 min ago', $at('2026-11-17T14:29:00Z'));
        $this->assertSame('5 min ago', $at('2026-11-17T14:24:30Z'));
        $this->assertSame('59 min ago', $at('2026-11-17T13:30:01Z'));
        $this->assertSame('1 h ago', $at('2026-11-17T13:30:00Z'));
        $this->assertSame('2 h ago', $at('2026-11-17T12:10:00Z'));
        $this->assertSame('23 h ago', $at('2026-11-16T15:00:00Z'), 'under a day: hours, whatever the date');
        $this->assertSame('yesterday', $at('2026-11-16T14:00:00Z'));
        $this->assertSame('yesterday', $at('2026-11-16T00:00:00Z'));
        $this->assertSame('2 days ago', $at('2026-11-15T23:59:00Z'));
        $this->assertSame('3 days ago', $at('2026-11-14T09:00:00Z'));
        $this->assertSame('6 days ago', $at('2026-11-11T00:00:00Z'));
        $this->assertSame('Nov 10', $at('2026-11-10T23:00:00Z'));
        $this->assertSame('Jan 2', $at('2026-01-02T08:00:00Z'));
        $this->assertSame('Dec 30, 2025', $at('2025-12-30T08:00:00Z'), 'another year says it');
        $this->assertSame('5 min ago', $at('2026-11-17T15:25:00+01:00'), 'any offset');
    }

    public function test_days_are_the_readers(): void
    {
        $tokyo = new \DateTimeZone('Asia/Tokyo');           // UTC+9: 14:30 UTC is 23:30 there
        $now = strtotime('2026-11-17T14:30:00Z');
        $this->assertSame('yesterday', RelativeTime::words('2026-11-16T14:00:00Z', $now), 'Nov 16 in UTC');
        $this->assertSame('yesterday', RelativeTime::words('2026-11-16T14:00:00Z', $now, $tokyo), 'Nov 16, 23:00 in Tokyo');
        $this->assertSame('2 days ago', RelativeTime::words('2026-11-15T14:40:00Z', $now, $tokyo), 'Nov 15, 23:40 in Tokyo');
        $this->assertSame('yesterday', RelativeTime::words('2026-11-15T15:00:00Z', $now, $tokyo), 'already Nov 16 in Tokyo');
        $this->assertSame('Jan 1', RelativeTime::words('2025-12-31T15:00:00Z', strtotime('2026-01-20T00:00:00Z'), $tokyo), 'the new year in Tokyo');
        // Over a change of the clocks (Paris, Oct 25 2026): a day of 25 hours is one day.
        $paris = new \DateTimeZone('Europe/Paris');
        $this->assertSame('2 days ago', RelativeTime::words('2026-10-24T10:00:00Z', strtotime('2026-10-26T10:00:00Z'), $paris));
    }

    public function test_the_exact_time_and_the_datetime_attribute(): void
    {
        $this->assertSame('Nov 17, 2026, 09:05', RelativeTime::exact('2026-11-17T09:05:59Z'));
        $this->assertSame('Jan 2, 2026, 23:00', RelativeTime::exact('2026-01-03T00:00:00+01:00'));
        $this->assertSame('Jan 3, 2026, 08:00', RelativeTime::exact('2026-01-02T23:00:00Z', new \DateTimeZone('Asia/Tokyo')));
        $this->assertSame('2026-01-02T23:00:00Z', RelativeTime::attr('2026-01-03T00:00:00+01:00'));
    }

    public function test_no_time_says_nothing(): void
    {
        foreach (['', '   ', 'soon', '2026-13-45T99:00:00Z'] as $bad) {
            $this->assertSame(['', '', ''], [RelativeTime::words($bad), RelativeTime::exact($bad), RelativeTime::attr($bad)], var_export($bad, true));
        }
    }
}
