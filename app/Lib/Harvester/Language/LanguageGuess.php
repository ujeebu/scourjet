<?php
namespace App\Lib\Harvester\Language;

/**
 * The language a text is written in, guessed from its script alone (app/Config/language_scripts.json):
 * the fallback when the drafter gives a request no language, and the language of one search query
 * among the search's languages. No word list: a text written in a script of one language is that
 * language (Arabic, Hangul, kana...); Han characters are Japanese with kana, Korean with Hangul,
 * else Chinese; a Latin text is the one language its marks name most (ñ, ß, œ...), else no guess.
 * Deterministic: the same text always gets the same answer.
 */
final class LanguageGuess
{
    /** @var array<string, mixed>|null */
    private static ?array $data = null;

    /** The text's language as a BCP-47 code, or null when its script does not tell. */
    public static function of(string $text): ?string
    {
        $d = self::data();
        $counts = [];
        foreach ((array) ($d['scripts'] ?? []) as $script => $code) {
            $n = preg_match_all('/\p{' . $script . '}/u', $text);
            if ($n > 0) { $counts[(string) $script] = $n; }
        }
        $han = (int) preg_match_all('/\p{Han}/u', $text);
        $latin = (int) preg_match_all('/\p{Latin}/u', $text);
        $kana = 0;
        foreach ((array) ($d['kana'] ?? []) as $k) { $kana += $counts[(string) $k] ?? 0; }
        if ($han > 0 || $kana > 0) {
            if ($kana > 0) { return (string) ($d['scripts']['Hiragana'] ?? 'ja'); }
            if (($counts[(string) ($d['hangul'] ?? 'Hangul')] ?? 0) > 0) { return (string) ($d['scripts'][(string) ($d['hangul'] ?? 'Hangul')] ?? 'ko'); }
            return (string) ($d['han'] ?? 'zh');
        }
        // The script most of the text's letters are in, when it is not Latin.
        arsort($counts);
        $top = array_key_first($counts);
        if ($top !== null && $counts[$top] >= $latin) {
            return (string) $d['scripts'][$top];
        }
        return $latin > 0 ? self::latin($text) : null;
    }

    /**
     * The language of a search query among the search's languages ($languages, BCP-47 codes): its
     * guess when that is one of them; for a query in Latin letters the marks do not place, the one
     * language of the search written in Latin letters when there is one; else null (the query then
     * searches in the search's own language).
     *
     * @param list<string> $languages
     */
    public static function ofQuery(string $query, array $languages): ?string
    {
        $g = self::of($query);
        if ($g !== null) {
            foreach ($languages as $l) {
                if (self::primary((string) $l) === $g) { return (string) $l; }
            }
        }
        // A query in Latin letters whose marks do not tell (or tell another language) is in the one
        // language of the search written in Latin letters, when the search has exactly one: the French
        // query of a search in Arabic and French, the English one of a search in Japanese and English.
        $latin = (int) preg_match_all('/\p{Latin}/u', $query);
        $letters = (int) preg_match_all('/\p{L}/u', $query);
        if ($latin === 0 || $latin < $letters) { return null; }
        $written = array_values(array_filter($languages, static fn($l): bool => is_string($l) && trim($l) !== '' && self::writtenInLatin($l)));
        return count($written) === 1 ? (string) $written[0] : null;
    }

    /** True for a language written in Latin letters: one no script of language_scripts.json writes, nor Han. */
    private static function writtenInLatin(string $code): bool
    {
        $d = self::data();
        $p = self::primary($code);
        $others = array_map(static fn($c): string => self::primary((string) $c), array_values((array) ($d['scripts'] ?? [])));
        return $p !== '' && !in_array($p, $others, true) && $p !== self::primary((string) ($d['han'] ?? 'zh'));
    }

    /** A BCP-47 code's primary language, lower case ("pt-BR" is "pt"). */
    public static function primary(string $code): string
    {
        return strtolower((string) preg_replace('/[-_].*$/', '', trim($code)));
    }

    /** The one language a Latin text's marks name most, each mark weighing 1 shared among the languages it names; null on none or a tie. */
    private static function latin(string $text): ?string
    {
        $score = [];
        $lower = mb_strtolower($text, 'UTF-8');
        foreach ((array) (self::data()['latin_marks'] ?? []) as $mark => $langs) {
            $n = mb_substr_count($lower, (string) $mark);
            $langs = array_values(array_map('strval', (array) $langs));
            if ($n === 0 || $langs === []) { continue; }
            foreach ($langs as $l) { $score[$l] = ($score[$l] ?? 0) + $n / count($langs); }
        }
        if ($score === []) { return null; }
        arsort($score);
        $best = array_slice($score, 0, 2, true);
        $vals = array_values($best);
        return count($vals) === 1 || $vals[0] - $vals[1] > 1e-9 ? (string) array_key_first($best) : null;
    }

    /** @return array<string, mixed> */
    private static function data(): array
    {
        return self::$data ??= (array) json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/language_scripts.json'), true);
    }
}
