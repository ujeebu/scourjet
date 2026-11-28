<?php
namespace App\Lib\Harvester\Language;

/**
 * The one Unicode-aware way text is cut into comparable units, for every script:
 *
 * - fold(): lower case, accents and other marks taken off (a Latin, Greek, Cyrillic or Arabic
 *   letter's), every run of what is not a letter or digit one space; Japanese voicing marks kept
 *   (が is not か) and Hangul kept as syllables;
 * - words(): the folded words in reading order, a run written in a script with no spaces
 *   between words (Han, kana, Thai, Lao, Khmer, Myanmar) cut into its words: by ICU's word
 *   breaker (IntlBreakIterator) when the intl extension is there, else at each change of script
 *   (株式会社ABC渋谷 is 株式会社, abc, 渋谷), which never joins two words but may leave several
 *   as one; text with no such run is cut exactly as before (on spaces);
 * - script(): the script most of a text's letters are written in;
 * - evidenceLength(): how long a word must be to count as a name's evidence: 2 characters in a
 *   script with no spaces (田中, 渋谷), else 3;
 * - columnKey(): a column name as a key that keeps every script's letters (two Arabic or two
 *   Japanese column names stay two columns), never empty.
 */
final class TextUnits
{
    /** Scripts written with no space between words (PCRE script names). */
    public const NO_SPACE = ['Han', 'Hiragana', 'Katakana', 'Thai', 'Lao', 'Khmer', 'Myanmar'];

    private const NO_SPACE_CLASS = '\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\x{30FC}';

    /** Whether ICU's word breaker is used (null: when the intl extension is there). Tests set it to try the fallback. */
    private static ?bool $icu = null;

    /** For tests: use ICU's word breaker (true), the script-change fallback (false), or whatever is there (null). */
    public static function useIcu(?bool $on): void
    {
        self::$icu = $on;
    }

    public static function icu(): bool
    {
        return self::$icu ?? class_exists(\IntlBreakIterator::class);
    }

    /** Lower case, marks off (voicing marks kept), every non letter or digit run one space, trimmed. */
    public static function fold(string $text): string
    {
        $s = mb_strtolower($text, 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $d = \Normalizer::normalize($s, \Normalizer::FORM_D);
            if (is_string($d)) {
                // Combining marks off, but the kana voicing marks (U+3099, U+309A); then composed again (Hangul syllables, が).
                $d = preg_replace('/[^\P{Mn}\x{3099}\x{309A}]+/u', '', $d) ?? $d;
                $c = preg_match('/[\x{1100}-\x{11FF}\x{3099}\x{309A}]/u', $d) ? \Normalizer::normalize($d, \Normalizer::FORM_C) : $d;
                $s = is_string($c) ? $c : $d;
            }
        } else {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            $s = is_string($t) ? $t : $s;
        }
        $s = preg_replace('/[^\p{L}\p{N}\x{3099}\x{309A}\x{30FC}]+/u', ' ', $s) ?? $s;
        return trim($s);
    }

    /** @return list<string> the folded words in reading order */
    public static function words(string $text): array
    {
        $fold = self::fold($text);
        return $fold === '' ? [] : self::split(explode(' ', $fold));
    }

    /**
     * Folded tokens (fold()'s, split on spaces) with each token holding a run of a no-space script
     * cut into its words; every other token as it is.
     *
     * @param list<string> $tokens
     * @return list<string>
     */
    public static function split(array $tokens): array
    {
        $out = [];
        foreach ($tokens as $t) {
            if ($t === '') { continue; }
            if (!self::hasNoSpaceScript($t)) { $out[] = $t; continue; }
            foreach (self::segment($t) as $w) { $out[] = $w; }
        }
        return $out;
    }

    /** True when the text holds a letter of a script written with no spaces. */
    public static function hasNoSpaceScript(string $text): bool
    {
        return preg_match('/[' . self::NO_SPACE_CLASS . ']/u', $text) === 1;
    }

    /** How many characters a word needs to count as a name's evidence. */
    public static function evidenceLength(string $word): int
    {
        return self::hasNoSpaceScript($word) ? 2 : 3;
    }

    /** True when the word is long enough to count as a name's evidence. */
    public static function isEvidence(string $word): bool
    {
        return mb_strlen($word) >= self::evidenceLength($word);
    }

    /** The script most of the text's letters are written in (a PCRE script name), '' when it has no letter. */
    public static function script(string $text): string
    {
        $best = '';
        $most = 0;
        foreach (['Latin', 'Arabic', 'Cyrillic', 'Greek', 'Hebrew', 'Han', 'Hiragana', 'Katakana', 'Hangul', 'Thai', 'Devanagari'] as $s) {
            $n = (int) preg_match_all('/\p{' . $s . '}/u', $text);
            if ($n > $most) { [$best, $most] = [$s, $n]; }
        }
        return $best;
    }

    /**
     * A column name as a key: its folded words joined by "_" (letters of every script kept,
     * "Phone number" and "phone_number" alike, "téléphone" is "telephone"); a name with no letter
     * or digit is "col_" and a short hash of it, so no two names collide on an empty key.
     */
    public static function columnKey(string $name): string
    {
        $words = explode(' ', self::fold($name));
        $key = implode('_', array_filter($words, static fn(string $w): bool => $w !== ''));
        return $key !== '' ? $key : 'col_' . substr(md5($name), 0, 8);
    }

    /** @return list<string> one folded token cut into its words */
    private static function segment(string $token): array
    {
        if (self::icu()) {
            $it = \IntlBreakIterator::createWordInstance('');
            if ($it !== null) {
                $it->setText($token);
                $out = [];
                $prev = 0;
                foreach ($it as $boundary) {
                    if ($boundary > $prev) {
                        $w = substr($token, $prev, $boundary - $prev);
                        if (preg_match('/[\p{L}\p{N}]/u', $w)) { $out[] = $w; }
                    }
                    $prev = $boundary;
                }
                if ($out !== []) { return $out; }
            }
        }
        // The fallback: cut where the script changes (Han, kana, Latin and digits, Thai...).
        preg_match_all('/\p{Han}+|[\p{Hiragana}\x{3099}\x{309A}]+|[\p{Katakana}\x{30FC}]+|\p{Thai}+|\p{Lao}+|\p{Khmer}+|\p{Myanmar}+|[^' . self::NO_SPACE_CLASS . ']+/u', $token, $m);
        return array_values(array_filter($m[0], static fn(string $w): bool => $w !== ''));
    }
}
