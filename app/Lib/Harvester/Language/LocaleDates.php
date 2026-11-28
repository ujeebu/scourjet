<?php
namespace App\Lib\Harvester\Language;

/**
 * Dates as the search's languages write them (M5), to their day (Y-m-d): "25 mai 2027",
 * "15. März 2026", "15 de marzo de 2026", "15 مارس 2027", "2026年3月15日", "2026년 3월 15일",
 * "mai 25, 2027", ISO days, and a numeric day whose order (03/04/2026) the search's languages
 * agree on (ICU's short date patterns); digits of any script read as ASCII. Month names come
 * from ICU's data in each language (Language\Vocabulary::months), English always among them.
 * A numeric date the languages read in different orders is no date (never guessed).
 */
final class LocaleDates
{
    /** The one day a value writes, or null (none, several, or one that cannot be told). */
    public static function iso(string $value): ?string
    {
        $all = self::all($value);
        return count($all) === 1 ? $all[0] : null;
    }

    /**
     * Every day a text writes, in order, without repeats.
     *
     * @return list<string>
     */
    public static function all(string $text): array
    {
        $t = LocaleNumbers::ascii($text);
        $out = [];
        $add = static function (int $y, int $m, int $d) use (&$out): void {
            if ($y >= 1000 && $m >= 1 && $m <= 12 && $d >= 1 && checkdate($m, $d, $y)) { $out[sprintf('%04d-%02d-%02d', $y, $m, $d)] = true; }
        };
        preg_match_all('/(?<!\d)(\d{4})-(\d{2})-(\d{2})(?!\d)/', $t, $mm, PREG_SET_ORDER);
        foreach ($mm as $x) { $add((int) $x[1], (int) $x[2], (int) $x[3]); }
        // Written with the year, month and day signs (Japanese, Chinese, Korean).
        preg_match_all('/(\d{4})\s*[年년]\s*(\d{1,2})\s*[月월]\s*(\d{1,2})\s*[日일]/u', $t, $mm, PREG_SET_ORDER);
        foreach ($mm as $x) { $add((int) $x[1], (int) $x[2], (int) $x[3]); }
        // A month written by name, in any of the search's languages and English.
        $months = [];
        foreach (array_unique([...ValueLocale::languages(), 'en']) as $l) { $months += Vocabulary::months($l); }
        if ($months !== []) {
            $folded = self::fold($t);
            $names = array_keys($months);
            usort($names, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            $alt = implode('|', array_map(static fn(string $n): string => preg_quote($n, '/'), $names));
            $name = '(' . $alt . ')\.?';
            preg_match_all('/(?<!\d)(\d{1,2})(?:er|º|°|\.)?\s*(?:de\s+)?' . $name . '(?![\p{L}])[\s,]*(?:de\s+)?(\d{4})(?!\d)/u', $folded, $mm, PREG_SET_ORDER);
            foreach ($mm as $x) { $add((int) $x[3], $months[$x[2]], (int) $x[1]); }
            preg_match_all('/(?<![\p{L}])' . $name . '\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})(?!\d)/u', $folded, $mm, PREG_SET_ORDER);
            foreach ($mm as $x) { $add((int) $x[3], $months[$x[1]], (int) $x[2]); }
        }
        // A numeric day: its order of day and month from the search's languages, unless the day says it (past 12). Written with
        // dots it is day first (parked: multi_country_reading): no language writes a short date month first with dots (ICU).
        $order = ValueLocale::agreedDayMonthOrder();
        $dotted = \App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Entity\CountryGroups::SWITCH);
        preg_match_all('#(?<![\d/.-])(\d{1,2})([./-])(\d{1,2})([./-])(\d{4})(?![\d/.-])#', $t, $mm, PREG_SET_ORDER);
        foreach ($mm as $x) {
            [$a, $b, $y] = [(int) $x[1], (int) $x[3], (int) $x[5]];
            if ($a > 12 && $b <= 12) { $add($y, $b, $a); continue; }
            if ($b > 12 && $a <= 12) { $add($y, $a, $b); continue; }
            if ($a === $b) { $add($y, $a, $b); continue; }
            if ($dotted && $x[2] === '.' && $x[4] === '.') { $add($y, $b, $a); continue; }
            if ($order === 'dm') { $add($y, $b, $a); } elseif ($order === 'md') { $add($y, $a, $b); }
        }
        preg_match_all('#(?<![\d/.-])(\d{4})[./](\d{1,2})[./](\d{1,2})(?![\d/.-])#', $t, $mm, PREG_SET_ORDER);
        foreach ($mm as $x) { $add((int) $x[1], (int) $x[2], (int) $x[3]); }
        return array_map('strval', array_keys($out));
    }

    /**
     * The one numeric day a value writes (day, month and a four-digit year) whose order the value itself tells, whatever the
     * search's languages: its day past 12 ("15/02/2027"), or written with dots, day first (no language writes a short date
     * month first with dots, ICU's patterns). Null when it writes none, several, or one whose order only a country could tell
     * ("05/02/2027").
     */
    public static function toldDay(string $value): ?string
    {
        $t = LocaleNumbers::ascii($value);
        if (preg_match_all('#(?<![\d/.-])(\d{1,2})([./-])(\d{1,2})([./-])(\d{4})(?![\d/.-])#', $t, $mm, PREG_SET_ORDER) !== 1) { return null; }
        [$a, $b, $y] = [(int) $mm[0][1], (int) $mm[0][3], (int) $mm[0][5]];
        [$m, $d] = match (true) {
            $a > 12 && $b <= 12 => [$b, $a],
            $b > 12 && $a <= 12 => [$a, $b],
            $a === $b, $mm[0][2] === '.' && $mm[0][4] === '.' => [$b, $a],
            default => [0, 0],
        };
        return $y >= 1000 && $m >= 1 && $m <= 12 && $d >= 1 && checkdate($m, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $m, $d) : null;
    }

    /** Lower case, accents dropped (month names are keyed so: Vocabulary::foldMonth). */
    private static function fold(string $t): string
    {
        $s = mb_strtolower($t);
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_D);
            if (is_string($n)) { $s = (string) preg_replace('/\p{Mn}+/u', '', $n); }
        }
        return $s;
    }
}
