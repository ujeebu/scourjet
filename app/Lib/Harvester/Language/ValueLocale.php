<?php
namespace App\Lib\Harvester\Language;

/**
 * The languages a search's values are read in (M5): the search's languages (sources.languages,
 * else its request's language), English when it says none, as searches made before it did. Set
 * where a search's values are read (Harvester\RowNormalizer for a pass, Service\RelevanceCuts at a
 * pass end) and read by the number and date readers (LocaleNumbers, LocaleDates), so "1.250" and
 * "03/04/2026" are read as the search's languages write them, and a search wholly in English reads
 * them exactly as before.
 *
 * Each language's conventions come from ICU's data (CLDR): its decimal mark (NumberFormatter) and
 * the order of day and month in its short dates (IntlDateFormatter).
 */
final class ValueLocale
{
    /** @var list<string> */
    private static array $languages = ['en'];

    /** @param array<string, mixed> $sources a search's sources */
    public static function forSearch(array $sources): void
    {
        $langs = array_values(array_filter(array_map(static fn($l): string => is_scalar($l) ? self::code((string) $l) : '', (array) ($sources['languages'] ?? []))));
        if ($langs === [] && is_scalar($sources['request_language'] ?? null)) { $langs = [self::code((string) $sources['request_language'])]; }
        self::set($langs);
    }

    /** @param list<string> $languages codes or names; none (or none that is a language): English */
    public static function set(array $languages): void
    {
        $langs = array_values(array_unique(array_filter(array_map(self::code(...), $languages))));
        self::$languages = $langs === [] ? ['en'] : $langs;
    }

    /** @var ?array<string, string> a language's name (in English or in itself, lower case) => its code (ICU's) */
    private static ?array $names = null;

    /**
     * A language as its primary code: a code as it is ("pt", "pt-BR", "pt_BR": "pt"), a name in English or in the
     * language itself as ICU names it ("Portuguese", "português": "pt"); '' for anything else. A search's languages
     * may be names (a template, the planner's answer), and the first two letters of a name are no code: "Portuguese"
     * read as "po" made every number formatter of the search throw.
     */
    public static function code(string $language): string
    {
        $l = mb_strtolower(trim($language));
        $names = self::names();
        // A code ICU knows (without intl, any code-shaped word: there is nothing to check it against).
        if (preg_match('/^([a-z]{2,3})(?:[-_][a-z0-9]+)*$/', $l, $m) === 1 && ($names === [] || in_array($m[1], $names, true))) {
            return $m[1];
        }
        return $names[$l] ?? '';
    }

    /** @return array<string, string> */
    private static function names(): array
    {
        if (self::$names !== null) { return self::$names; }
        $out = [];
        if (class_exists(\ResourceBundle::class) && class_exists(\Locale::class)) {
            foreach ((array) \ResourceBundle::getLocales('') as $locale) {
                $code = (string) \Locale::getPrimaryLanguage((string) $locale);
                if ($code === '' || strlen($code) > 3) { continue; }
                foreach ([(string) \Locale::getDisplayLanguage($code, 'en'), (string) \Locale::getDisplayLanguage($code, $code)] as $name) {
                    $name = mb_strtolower(trim($name));
                    if ($name !== '' && $name !== $code) { $out[$name] ??= $code; }
                }
                $out[$code] ??= $code;
            }
        }
        return self::$names = $out;
    }

    /** @return list<string> */
    public static function languages(): array
    {
        return self::$languages;
    }

    /** True when the search is read in English only (the readers then read as before). */
    public static function englishOnly(): bool
    {
        return self::$languages === ['en'];
    }

    /** @var array<string, string> */
    private static array $marks = [];

    /** A language's decimal mark, '.' or ',' (ICU), '.' without intl. */
    public static function decimalMark(string $language): string
    {
        $l = strtolower(substr(trim($language), 0, 2));
        if (isset(self::$marks[$l])) { return self::$marks[$l]; }
        $mark = '.';
        if (class_exists(\NumberFormatter::class)) {
            // A locale ICU refuses (it throws on some) reads as a point, as without intl.
            try { $s = (new \NumberFormatter($l, \NumberFormatter::DECIMAL))->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL); } catch (\Throwable) { $s = '.'; }
            // Arabic's own mark (٫) is read as a point (LocaleNumbers turns it into one); a comma is a comma.
            $mark = in_array($s, [',', '،'], true) ? ',' : '.';
        }
        return self::$marks[$l] = $mark;
    }

    /** The decimal mark every language of the search agrees on, or null when they disagree. */
    public static function agreedDecimalMark(): ?string
    {
        $marks = array_values(array_unique(array_map(self::decimalMark(...), self::$languages)));
        return count($marks) === 1 ? $marks[0] : null;
    }

    /** @var array<string, string> */
    private static array $orders = [];

    /** A language's order of day and month in a short date: 'dm', 'md' or 'ymd' (ICU); 'md' without intl for English. */
    public static function dayMonthOrder(string $language): string
    {
        $l = strtolower(substr(trim($language), 0, 2));
        if (isset(self::$orders[$l])) { return self::$orders[$l]; }
        $order = $l === 'en' ? 'md' : 'dm';
        if (class_exists(\IntlDateFormatter::class)) {
            try { $p = (string) (new \IntlDateFormatter($l, \IntlDateFormatter::SHORT, \IntlDateFormatter::NONE, 'UTC'))->getPattern(); } catch (\Throwable) { $p = ''; }
            $d = strpos($p, 'd');
            $m = strpos($p, 'M');
            $y = strpos($p, 'y');
            if ($d !== false && $m !== false) {
                $order = $y !== false && $y < $m && $m < $d ? 'ymd' : ($d < $m ? 'dm' : 'md');
            }
        }
        return self::$orders[$l] = $order;
    }

    /** The order of day and month every language of the search agrees on, or null. */
    public static function agreedDayMonthOrder(): ?string
    {
        $o = array_values(array_unique(array_map(self::dayMonthOrder(...), self::$languages)));
        return count($o) === 1 ? $o[0] : null;
    }
}
