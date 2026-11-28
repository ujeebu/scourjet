<?php

declare(strict_types=1);

namespace App\Lib\Engine\Evidence;

use App\Lib\Harvester\Entity\{CityNames, Countries, IdentityTokens};

/**
 * Where a page writes a value (EntityCheck: whose a value is depends on where it stands): every place its words stand
 * whole, case and accents aside ("España" for "espana"), a country by any of its names ("Deutschland" for "Germany", "U.S."
 * for "USA"), a city by any of its listed names ("København" for "Copenhagen"). Character offsets in the page's own text.
 * A value it cannot find as written (a figure written another way, a date) has no span: whose it is is not read.
 */
final class ValueSpans
{
    /** Most places one value is looked at. */
    public const MAX = 6;

    /** A letter and the accented letters a page may write it with. */
    private const LETTERS = ['a' => 'aàáâãäåāăą', 'c' => 'cçćč', 'e' => 'eèéêëēėęě', 'i' => 'iìíîïīį', 'n' => 'nñńň', 'o' => 'oòóôõöøōő', 's' => 'sśšş',
        'u' => 'uùúûüūůű', 'y' => 'yýÿ', 'z' => 'zźżž', 'l' => 'lł', 'd' => 'dď', 'r' => 'rř', 't' => 'tť', 'g' => 'gğ'];

    /** Dotted abbreviations a page names a country with. */
    private const ABBREVIATIONS = ['US' => '(?<![\p{L}.])U\.S\.(?:A\.?)?(?!\p{L})', 'GB' => '(?<![\p{L}.])U\.K\.?(?!\p{L})'];

    /**
     * @return list<array{start: int, end: int}> the value's places in $text, in reading order, at most MAX
     */
    public static function find(string $text, string $value): array
    {
        $v = trim($value);
        if ($v === '' || $text === '') { return []; }
        $patterns = [];
        $countries = Countries::standard();
        $code = $countries->named($v);
        if ($code !== null) {
            $forms = $countries->nameForms();
            $first = $forms[implode(' ', IdentityTokens::sequence($v))] ?? null;
            foreach ($forms as $name => $canonical) { if ($canonical === $first) { $patterns[] = self::words((string) $name); } }
            if (isset(self::ABBREVIATIONS[$code])) { $patterns[] = self::ABBREVIATIONS[$code]; }
        } elseif (($city = CityNames::standard()->cityOf($v)) !== null) {
            foreach ($city as $name) { $patterns[] = self::words((string) $name); }
        }
        $patterns[] = self::words(implode(' ', IdentityTokens::sequence($v)), $v);
        $spans = [];
        foreach (array_unique(array_filter($patterns)) as $p) {
            if (@preg_match_all('/' . $p . '/iu', $text, $m, PREG_OFFSET_CAPTURE) === false) { continue; }
            foreach ($m[0] as [$found, $byte]) {
                $start = mb_strlen(substr($text, 0, (int) $byte));
                $spans[$start] = ['start' => $start, 'end' => $start + mb_strlen((string) $found)];
            }
        }
        ksort($spans);
        return array_slice(array_values($spans), 0, self::MAX);
    }

    /**
     * Where a page writes a name: its words in a row, case and accents aside, held apart from letters only (a table's cells
     * run together: "2Dreame L20 Ultra" writes "Dreame").
     *
     * @return list<array{start: int, end: int}>
     */
    public static function names(string $text, string $name): array
    {
        $p = self::words(implode(' ', IdentityTokens::sequence($name)));
        if ($p === '' || $text === '') { return []; }
        $p = str_replace(['(?<![\p{L}\p{N}])', '(?![\p{L}\p{N}])'], ['(?<!\p{L})', '(?!\p{L})'], $p);
        if (@preg_match_all('/' . $p . '/iu', $text, $m, PREG_OFFSET_CAPTURE) === false) { return []; }
        $out = [];
        foreach ($m[0] as [$found, $byte]) {
            $start = mb_strlen(substr($text, 0, (int) $byte));
            $out[] = ['start' => $start, 'end' => $start + mb_strlen((string) $found)];
        }
        return $out;
    }

    /**
     * A pattern for folded words standing whole in a page, each letter in any of its accented forms, any marks between
     * the words; '' when the words are none. $asWritten: the value as written, tried as it is too (a value with signs:
     * "C++", "€1,299").
     */
    private static function words(string $folded, string $asWritten = ''): string
    {
        $parts = array_values(array_filter(explode(' ', $folded), 'strlen'));
        if ($parts === []) { return $asWritten !== '' ? '(?<![\p{L}\p{N}])' . preg_quote($asWritten, '/') . '(?![\p{L}\p{N}])' : ''; }
        $word = static function (string $w): string {
            $out = '';
            foreach (mb_str_split($w) as $ch) {
                $out .= isset(self::LETTERS[$ch]) ? '[' . self::LETTERS[$ch] . ']' : preg_quote($ch, '/');
            }
            return $out;
        };
        $p = '(?<![\p{L}\p{N}])' . implode('[^\p{L}\p{N}]{1,4}', array_map($word, $parts)) . '(?![\p{L}\p{N}])';
        // As written too, held apart from Latin letters and digits only: a value in a script written without spaces
        // ("一蘭 渋谷店") stands among letters of its own.
        return $asWritten !== '' ? '(?:' . $p . '|(?<![a-z0-9])' . preg_quote($asWritten, '/') . '(?![a-z0-9]))' : $p;
    }
}
