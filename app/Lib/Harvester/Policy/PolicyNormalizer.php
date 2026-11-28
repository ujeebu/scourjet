<?php
namespace App\Lib\Harvester\Policy;

/**
 * The content check's normalising step (side-panel and guardrails spec 4.4, step 1). Two forms:
 *
 * - forClassifier(): NFKC, no zero-width, direction or other invisible characters, lower case,
 *   letters split by spaces, dots or dashes joined again ("p o r n", "p.o.r.n"). The classifier
 *   reads it beside the person's original text (ContentPolicy sends both when they differ).
 * - forRules(): that, with Latin accents folded (é, ñ, ß), Arabic vowel marks and the tatweel
 *   removed, and look-alike letters of other scripts mapped to their Latin twins (Cyrillic а, Greek ο).
 *   leet() maps digit and symbol swaps inside a word that has letters ("p0rn", "s3x", "c0caine");
 *   the rules are matched on both, so a real digit ("3d printed") is never lost. For the rules only:
 *   these mappings would mislead the classifier.
 *
 * Nothing is cut: the whole text is read (ContentPolicy refuses text past the size limit instead).
 */
final class PolicyNormalizer
{
    /** Zero-width, direction, joiner, soft hyphen, variation selectors and tag characters. */
    private const INVISIBLE = '/[\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180E}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{E0000}-\x{E007F}\x{E0100}-\x{E01EF}]/u';

    /** Cyrillic and Greek letters that look like Latin ones (lower case: the text is lowered first). */
    private const LOOKALIKES = [
        'а' => 'a', 'в' => 'b', 'е' => 'e', 'ё' => 'e', 'к' => 'k', 'м' => 'm', 'н' => 'h', 'о' => 'o', 'р' => 'p', 'с' => 'c',
        'т' => 't', 'у' => 'y', 'х' => 'x', 'і' => 'i', 'ї' => 'i', 'ј' => 'j', 'ѕ' => 's', 'ԁ' => 'd', 'ԛ' => 'q', 'ԝ' => 'w',
        'ɡ' => 'g', 'ɑ' => 'a', 'ı' => 'i', 'ℓ' => 'l',
        'α' => 'a', 'β' => 'b', 'ε' => 'e', 'η' => 'n', 'ι' => 'i', 'κ' => 'k', 'ν' => 'v', 'ο' => 'o', 'ρ' => 'p', 'τ' => 't',
        'υ' => 'u', 'χ' => 'x', 'γ' => 'y', 'ω' => 'w', 'μ' => 'u',
    ];

    /** Digit and symbol swaps, inside a word that has letters. */
    private const LEET = ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '8' => 'b', '@' => 'a', '$' => 's', '!' => 'i', '|' => 'l', '€' => 'e'];

    /** The form the classifier reads beside the original text. */
    public static function forClassifier(string $text): string
    {
        $t = self::nfkc($text);
        $t = (string) preg_replace(self::INVISIBLE, '', $t);
        $t = mb_strtolower($t, 'UTF-8');
        $t = self::joinSplitLetters($t);
        return trim((string) preg_replace('/[ \t\x{00A0}\x{3000}]+/u', ' ', $t));
    }

    /** The form the rules are matched on (without the digit and symbol swaps: leet()). */
    public static function forRules(string $text): string
    {
        $t = self::forClassifier($text);
        $t = strtr($t, self::LOOKALIKES);
        $t = self::foldLatin($t);
        // Arabic: vowel marks, the dagger alif and the tatweel carry no meaning for a rule.
        $t = (string) preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}]/u', '', $t);
        return self::joinSplitLetters($t);
    }

    /** $rulesForm with the digit and symbol swaps mapped inside each word that has a letter ("p0rn" is "porn"). */
    public static function leet(string $rulesForm): string
    {
        $t = self::joinSplitLetters($rulesForm, true);
        return (string) preg_replace_callback('/\S+/u', static function (array $m): string {
            return preg_match('/\p{L}/u', $m[0]) === 1 ? strtr($m[0], self::LEET) : $m[0];
        }, $t);
    }

    /**
     * Joins letters split one by one: a run of three or more single characters with one separator (space, dot,
     * dash, underscore, star, middle dot) between each, at least two of them letters, becomes one word. With
     * $symbols, digits and swap symbols count as characters of the run too ("p 0 r n").
     */
    private static function joinSplitLetters(string $t, bool $symbols = false): string
    {
        $c = $symbols ? '[\p{L}\p{N}@$!|]' : '\p{L}';
        return (string) preg_replace_callback('/(?<![\p{L}\p{N}])' . $c . '(?:[ .\-_*\x{00B7}]' . $c . '){2,}(?![\p{L}\p{N}])/u',
            static function (array $m): string {
                $joined = (string) preg_replace('/[ .\-_*\x{00B7}]/u', '', $m[0]);
                return preg_match_all('/\p{L}/u', $joined) >= 2 ? $joined : $m[0];
            }, $t);
    }

    private static function nfkc(string $t): string
    {
        if (!mb_check_encoding($t, 'UTF-8')) { $t = mb_convert_encoding($t, 'UTF-8', 'UTF-8'); }
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($t, \Normalizer::FORM_KC);
            if (is_string($n)) { return $n; }
        }
        return $t;
    }

    /** Latin letters without their accents (é is e, ß is ss); other scripts as they are (Japanese keeps its marks). */
    private static function foldLatin(string $t): string
    {
        static $tr = false;
        if ($tr === false) { $tr = class_exists(\Transliterator::class) ? \Transliterator::create('Latin-ASCII') : null; }
        if ($tr instanceof \Transliterator) {
            $out = $tr->transliterate($t);
            if (is_string($out)) { return $out; }
        }
        return $t;
    }
}
