<?php
namespace App\Lib;

/**
 * A clock time as the reader's own: the server writes it as <time datetime="...Z" data-local="hm|hms|dhm">, its text the UTC
 * time until sj.js says it in the browser's time zone (on first paint, after every swap, and on lines scripts add), so a
 * page never mixes the server's clock with the reader's (the Log said its first lines in UTC and its live ones in local
 * time). '' when the timestamp is empty or not a time.
 */
final class LocalTime
{
    /** @param bool $day with its day before the time ("23 Nov 2026, 09:17", data-local="dhm"), for a moment not of today */
    public static function tag(string $ts, bool $seconds = false, bool $day = false): string
    {
        if (trim($ts) === '') { return ''; }
        try { $d = (new \DateTimeImmutable($ts))->setTimezone(new \DateTimeZone('UTC')); } catch (\Throwable) { return ''; }
        [$kind, $format] = $day ? ['dhm', 'j M Y, H:i'] : ($seconds ? ['hms', 'H:i:s'] : ['hm', 'H:i']);
        return '<time datetime="' . $d->format('Y-m-d\TH:i:s\Z') . '" data-local="' . $kind . '">' . $d->format($format) . '</time>';
    }
}
