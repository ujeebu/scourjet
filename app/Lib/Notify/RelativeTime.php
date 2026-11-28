<?php
namespace App\Lib\Notify;

use App\Lib\Clock;

/**
 * When a notification happened, in words: "just now", "5 min ago", "2 h ago", "yesterday",
 * "3 days ago", then a short date ("Nov 12", with the year when it is another year's). The exact
 * date and time go in the title of its <time datetime> (hover, or a long press on a phone).
 *
 * Days are counted in a time zone: the reader's. sj.js says the same with the same rules in the
 * reader's own zone, and brings the words up to date while the page stays open. The server draws
 * the first ones in UTC (it does not know the reader's zone), and says UTC after the exact time.
 */
final class RelativeTime
{
    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /** The words for $iso as of $now (unix seconds, default the clock), days counted in $zone (UTC); '' when $iso is no time. */
    public static function words(string $iso, ?int $now = null, ?\DateTimeZone $zone = null): string
    {
        $t = self::parse($iso);
        if ($t === null) { return ''; }
        $now ??= Clock::now();
        $s = $now - $t;
        if ($s < 60) { return 'just now'; }            // a clock a little ahead says just now too
        $m = intdiv($s, 60);
        if ($m < 60) { return $m . ' min ago'; }
        $h = intdiv($m, 60);
        if ($h < 24) { return $h . ' h ago'; }
        $zone ??= new \DateTimeZone('UTC');
        $at = (new \DateTimeImmutable('@' . $t))->setTimezone($zone);
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone);
        // Whole days between the two dates (a day of 23 or 25 hours still counts as one).
        $days = (int) round(($today->setTime(0, 0)->getTimestamp() - $at->setTime(0, 0)->getTimestamp()) / 86400);
        if ($days <= 1) { return 'yesterday'; }
        if ($days < 7) { return $days . ' days ago'; }
        return self::MONTHS[(int) $at->format('n') - 1] . ' ' . $at->format('j') . ($at->format('Y') === $today->format('Y') ? '' : ', ' . $at->format('Y'));
    }

    /** The exact date and time in $zone (UTC): "Nov 17, 2026, 14:05"; '' when $iso is no time. */
    public static function exact(string $iso, ?\DateTimeZone $zone = null): string
    {
        $t = self::parse($iso);
        if ($t === null) { return ''; }
        $at = (new \DateTimeImmutable('@' . $t))->setTimezone($zone ?? new \DateTimeZone('UTC'));
        return self::MONTHS[(int) $at->format('n') - 1] . $at->format(' j, Y, H:i');
    }

    /** The datetime attribute: the time in ISO 8601, UTC; '' when $iso is no time. */
    public static function attr(string $iso): string
    {
        $t = self::parse($iso);
        return $t === null ? '' : gmdate('Y-m-d\TH:i:s\Z', $t);
    }

    private static function parse(string $iso): ?int
    {
        if (trim($iso) === '') { return null; }
        try { return (new \DateTimeImmutable($iso, new \DateTimeZone('UTC')))->getTimestamp(); } catch (\Throwable) { return null; }
    }
}
