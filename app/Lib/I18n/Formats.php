<?php

namespace App\Lib\I18n;

use Taphra\L10n;

/**
 * Numbers and days as the page's language writes them. English keeps the forms the pages always had (number_format's
 * "1,234", "21 November 2026"); French and Spanish take CLDR's through intl ("1 234", "21 novembre 2026",
 * "21 de noviembre de 2026").
 */
final class Formats
{
    public static function number(int|float $n, int $decimals = 0): string
    {
        $lang = Lang::current();
        if ($lang === Lang::SOURCE || $lang === Lang::PSEUDO) {
            return number_format($n, $decimals);
        }
        return L10n::number((float) $n, $decimals);
    }

    /** A Unix time as the day it is in UTC, written in full: "21 November 2026", "21 novembre 2026". */
    public static function day(int $time): string
    {
        $lang = Lang::current();
        if ($lang === Lang::SOURCE || $lang === Lang::PSEUDO || !class_exists(\IntlDateFormatter::class)) {
            return gmdate('j F Y', $time);
        }
        $f = \IntlDateFormatter::create($lang, \IntlDateFormatter::LONG, \IntlDateFormatter::NONE, 'UTC');
        $s = $f !== null ? $f->format($time) : false;
        return is_string($s) ? $s : gmdate('j F Y', $time);
    }

    /** A day written in English ("15 November 2026") in the page's language; as written when it is not one. */
    public static function englishDay(string $day): string
    {
        if (Lang::current() === Lang::SOURCE || Lang::current() === Lang::PSEUDO) { return $day; }
        $t = \DateTimeImmutable::createFromFormat('!j F Y', trim($day), new \DateTimeZone('UTC'));
        return $t !== false ? self::day($t->getTimestamp()) : $day;
    }
}
