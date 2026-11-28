<?php
namespace App\Lib\Harvester\Language;

/**
 * The engine's vocabulary as language-keyed data, through one loader: app/Config/<file>.json in
 * the shape of reveal_deny.json, {"version": 2, "about": "...", "categories": {category:
 * {language: [words]}}}, a language a BCP-47 primary code ("en", "fr", "ar", "ja") or "any" for
 * marks no language owns ("…", "+3"). The languages grow by editing the data, never the code.
 *
 * words() gives a category's words in the languages asked for (every language when none are
 * asked: a page may be in any of them), "any" always included, in file order, without repeats.
 * Month names come from ICU (CLDR, IntlDateFormatter), not from a hand-written list (months()).
 */
final class Vocabulary
{
    /** The languages every vocabulary file holds at least (VocabularyTest). */
    public const LANGUAGES = ['en', 'fr', 'es', 'de', 'ar', 'ja'];

    /** @var array<string, array<string, array<string, list<string>>>> file => category => language => words */
    private static array $files = [];

    /**
     * @param list<string>|null $languages primary codes; null for all
     * @return list<string>
     */
    public static function words(string $file, string $category, ?array $languages = null): array
    {
        $byLang = self::load($file)[$category] ?? [];
        $want = $languages === null ? null : array_map(static fn(string $l): string => strtolower(substr(trim($l), 0, 2)), $languages);
        $out = [];
        foreach ($byLang as $lang => $words) {
            if ($want !== null && $lang !== 'any' && !in_array($lang, $want, true)) { continue; }
            foreach ($words as $w) { $out[$w] = true; }
        }
        return array_map('strval', array_keys($out));
    }

    /** @return list<string> the languages a file's category holds words in ("any" left out) */
    public static function languagesOf(string $file, string $category): array
    {
        return array_values(array_filter(array_map('strval', array_keys(self::load($file)[$category] ?? [])), static fn(string $l): bool => $l !== 'any'));
    }

    /** @return list<string> the categories of a file */
    public static function categories(string $file): array
    {
        return array_map('strval', array_keys(self::load($file)));
    }

    /** @var array<string, array<string, int>> */
    private static array $months = [];

    /**
     * A language's month names, full and abbreviated, folded (lower case, accents and a closing
     * dot dropped), each to its month number: from ICU's data (CLDR), in the forms a date writes
     * ("15 mars", "mars 2026") and alone. Empty without intl.
     *
     * @return array<string, int>
     */
    public static function months(string $language): array
    {
        $lang = strtolower(substr(trim($language), 0, 2));
        if (isset(self::$months[$lang])) { return self::$months[$lang]; }
        $out = [];
        if ($lang !== '' && class_exists(\IntlDateFormatter::class)) {
            foreach (['MMMM', 'MMM', 'LLLL', 'LLL'] as $pattern) {
                $f = new \IntlDateFormatter($lang, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', \IntlDateFormatter::GREGORIAN, $pattern);
                for ($m = 1; $m <= 12; $m++) {
                    $name = $f->format(gmmktime(0, 0, 0, $m, 15, 2026));
                    if (is_string($name) && ($k = self::foldMonth($name)) !== '' && !preg_match('/^\d+$/', $k)) { $out[$k] ??= $m; }
                }
            }
        }
        return self::$months[$lang] = $out;
    }

    /** A month name as months() keys it: lower case, accents dropped, a closing dot dropped. */
    public static function foldMonth(string $name): string
    {
        $s = mb_strtolower(trim($name));
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_D);
            if (is_string($n)) { $s = (string) preg_replace('/\p{Mn}+/u', '', $n); }
        }
        return rtrim($s, '.');
    }

    /** @return array<string, array<string, list<string>>> category => language => words */
    private static function load(string $file): array
    {
        if (isset(self::$files[$file])) { return self::$files[$file]; }
        $path = dirname(__DIR__, 3) . '/Config/' . basename($file) . (str_ends_with($file, '.json') ? '' : '.json');
        $j = json_decode((string) @file_get_contents($path), true);
        $out = [];
        foreach ((array) ($j['categories'] ?? []) as $cat => $byLang) {
            foreach ((array) $byLang as $lang => $words) {
                $out[(string) $cat][strtolower((string) $lang)] = array_values(array_filter(array_map('strval', (array) $words), static fn(string $w): bool => $w !== ''));
            }
        }
        return self::$files[$file] = $out;
    }

    /** Forget what was loaded (tests). */
    public static function reset(): void
    {
        self::$files = [];
        self::$months = [];
    }
}
