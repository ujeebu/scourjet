<?php
namespace App\Lib\Harvester\Entity;

/**
 * Compares names written in two scripts ("الدكتور كريم بنعلي" and "Dr Karim BENALI"), with the
 * table in app/Config/name_skeleton.json. Each folded word is read as its consonants and the
 * vowel classes between them (parse()):
 * - a non-Latin letter becomes the Latin spelling commonly used for it (a leading article such
 *   as "ال" dropped first), a long vowel letter its vowel class, a final ta marbuta or
 *   alif-hamza the feminine ending; a letter the table lacks goes through the ICU Any-Latin
 *   transliterator when PHP has it;
 * - Latin spellings of one sound become one letter ("ch" and "sh", "q" and "k"), Latin vowels
 *   their class ("ou", "o" and "u" are one class).
 * The consonants, a doubled letter written once, are the word's skeleton (of(): "كريم" and
 * "karim" are "krm"); two words agree when their skeletons are the same and every long vowel
 * of the non-Latin word is written between the same consonants of the Latin one, with a
 * feminine ending on one side only a disagreement (agree(): "كريمة" is not "karim", "إيمان" is
 * not "amine", "محمود" is not "mohamed"). A skeleton is a comparison form only: it is never
 * stored or shown. Two names in one script are compared as they are written (EntityKeys).
 */
final class NameSkeleton
{
    /** Marks of the parsed form: vowel classes 1 (a, e), 2 (o, u), 3 (i, y), and the feminine ending. */
    private const FEMININE = 'F';

    /** @var array<string, mixed>|null */
    private static ?array $table = null;
    private static ?\Transliterator $icu = null;
    private static bool $icuTried = false;
    /** @var array<string, array{cons: list<string>, gaps: list<list<string>>, femA: bool}> */
    private static array $parsed = [];

    /** True when every letter of these folded tokens is a basic Latin letter. @param list<string> $tokens */
    public static function latin(array $tokens): bool
    {
        foreach ($tokens as $t) {
            if (preg_match('/[^a-z0-9]/', $t) === 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * Two token sequences are in different scripts: one side is all Latin and the other has a
     * letter of another script.
     *
     * @param list<string> $a
     * @param list<string> $b
     */
    public static function crossScript(array $a, array $b): bool
    {
        return $a !== [] && $b !== [] && self::latin($a) !== self::latin($b);
    }

    /**
     * The skeletons of folded tokens, in reading order. A skeleton of one letter or none is
     * left out: it is too short to tell names apart, and never counts toward their agreement.
     *
     * @param list<string> $tokens
     * @return list<string>
     */
    public static function of(array $tokens): array
    {
        $out = [];
        foreach ($tokens as $t) {
            $s = self::token($t);
            if (strlen($s) >= 2) { $out[] = $s; }
        }
        return $out;
    }

    /** One folded token's skeleton: its consonants, a doubled letter (no vowel between) written once. */
    public static function token(string $token): string
    {
        return implode('', self::parse($token)['cons']);
    }

    /**
     * A non-Latin word and a Latin one are one name: the same consonants, each long vowel and a
     * feminine ending of $other written in $latin's matching place (a Latin word may write short
     * vowels the other script leaves out), and a Latin final "a" matched by a final vowel or a
     * feminine ending ("karima" is not "كريم").
     */
    public static function agree(string $other, string $latin): bool
    {
        $o = self::parse($other);
        $l = self::parse($latin);
        if ($o['cons'] === [] || $o['cons'] !== $l['cons']) {
            return false;
        }
        $last = count($o['gaps']) - 1;
        foreach ($o['gaps'] as $i => $gap) {
            $want = array_values(array_filter($gap, static fn(string $m): bool => $m !== self::FEMININE));
            if (!self::subsequence($want, $l['gaps'][$i])) {
                return false;
            }
        }
        $feminine = in_array(self::FEMININE, $o['gaps'][$last], true);
        $latinTail = $l['gaps'][$last];
        if ($feminine && ($latinTail === [] || end($latinTail) !== '1')) {
            return false;
        }
        if ($l['femA'] && $o['gaps'][$last] === []) {
            return false;
        }
        return true;
    }

    /** @param list<string> $needle @param list<string> $hay */
    private static function subsequence(array $needle, array $hay): bool
    {
        $j = 0;
        foreach ($hay as $h) {
            if ($j < count($needle) && $needle[$j] === $h) { $j++; }
        }
        return $j === count($needle);
    }

    /**
     * A folded word as consonants and the vowel marks between them: gaps[i] are the marks before
     * consonant i, the last gap those after the last consonant. `femA`: a Latin word ending in "a".
     *
     * @return array{cons: list<string>, gaps: list<list<string>>, femA: bool}
     */
    private static function parse(string $token): array
    {
        if (isset(self::$parsed[$token])) {
            return self::$parsed[$token];
        }
        $t = self::table();
        $s = $token;
        $femA = false;
        if (!self::latin([$s])) {
            foreach ($t['articles'] as $article) {
                if (str_starts_with($s, $article) && mb_strlen($s) > mb_strlen($article) + 1) {
                    $s = substr($s, strlen($article));
                    break;
                }
            }
            $feminine = false;
            foreach ($t['feminine'] as $end) {
                if (str_ends_with($s, $end) && mb_strlen($s) > mb_strlen($end)) {
                    $s = substr($s, 0, -strlen($end));
                    $feminine = true;
                    break;
                }
            }
            // A leading alif carries a vowel the script does not tell: no mark.
            $first = mb_substr($s, 0, 1);
            if (($t['letters'][$first] ?? null) === '1') {
                $s = mb_substr($s, 1);
            }
            $s = strtr($s, $t['letters']);
            if (preg_match('/[^a-z0-9]/', $s) === 1) {
                $s = self::transliterate($s);
            }
            $s = strtr($s, $t['digraphs']);
            $s = strtr($s, $t['latin']);
            if ($feminine) { $s .= self::FEMININE; }
        } else {
            $femA = str_ends_with($s, 'a');
            $s = strtr($s, $t['digraphs']);
            $s = strtr($s, $t['latin']);
            $s = strtr($s, $t['vowels']);
        }
        $cons = [];
        $gaps = [[]];
        foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            if ($ch === '1' || $ch === '2' || $ch === '3' || $ch === self::FEMININE) {
                $g = &$gaps[count($gaps) - 1];
                if (end($g) !== $ch) { $g[] = $ch; }   // "oo", "ou" + "u": one vowel
                unset($g);
                continue;
            }
            if (preg_match('/[A-Za-z0-9]/', $ch) !== 1) {
                continue;
            }
            if ($cons !== [] && end($cons) === $ch && $gaps[count($gaps) - 1] === []) {
                continue;   // a doubled letter, nothing between
            }
            $cons[] = $ch;
            $gaps[] = [];
        }
        return self::$parsed[$token] = ['cons' => $cons, 'gaps' => $gaps, 'femA' => $femA];
    }

    /** What is left of another script, in Latin letters (folded), or '' without ICU. */
    private static function transliterate(string $s): string
    {
        if (!self::$icuTried) {
            self::$icuTried = true;
            self::$icu = class_exists(\Transliterator::class) ? (\Transliterator::create('Any-Latin; Latin-ASCII; Lower') ?: null) : null;
        }
        // Keep the marks already written (digits and the feminine mark) as they are.
        return preg_replace_callback('/[^\x00-\x7F]+/u', static function (array $m): string {
            $l = self::$icu?->transliterate($m[0]);
            return is_string($l) ? (preg_replace('/[^a-z]+/', '', $l) ?? '') : '';
        }, $s) ?? '';
    }

    private static function table(): array
    {
        if (self::$table === null) {
            $d = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/name_skeleton.json'), true);
            $d = is_array($d) ? $d : [];
            $letters = [];
            foreach ((array) ($d['letters'] ?? []) as $k => $v) {
                $letters[(string) $k] = (string) $v;
                // Folded like names: a letter with a hamza is folded to its bare letter first.
                $f = IdentityTokens::fold((string) $k);
                if ($f !== '' && !isset($letters[$f])) { $letters[$f] = (string) $v; }
            }
            $digraphs = array_map('strval', (array) ($d['digraphs'] ?? []));
            uksort($digraphs, static fn($a, $b) => strlen((string) $b) <=> strlen((string) $a));
            self::$table = [
                'letters' => $letters,
                'feminine' => array_values(array_filter(array_map(static fn($a) => IdentityTokens::fold((string) $a), (array) ($d['feminine_endings'] ?? [])))),
                'articles' => array_values(array_filter(array_map(static fn($a) => IdentityTokens::fold((string) $a), (array) ($d['article_prefixes'] ?? [])))),
                'digraphs' => $digraphs,
                'latin' => array_map('strval', (array) ($d['letters_latin'] ?? [])),
                'vowels' => array_map('strval', (array) ($d['vowel_classes'] ?? [])),
            ];
        }
        return self::$table;
    }
}
