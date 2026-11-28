<?php
namespace App\Lib\Harvester\Entity;

use App\Lib\Harvester\Language\TextUnits;

/**
 * Folds free text (an entity's identity, or a place) into comparable tokens: lowercase,
 * diacritics removed, punctuation removed, leading title abbreviations dropped.
 *
 * Token sets are compared with `coverage()`: one side is covered by the other when every
 * one of its tokens appears on the other side, either as is or glued to its neighbour
 * ("el amrani" and "elamrani" are the same tokens written two ways).
 */
final class IdentityTokens
{
    /**
     * Title abbreviations dropped from the start of identity text, in every language
     * (app/Config/honorifics.json through Language\Vocabulary). Titles only, never profession
     * words, and never a single letter: a single letter is an initial.
     *
     * @return list<string>
     */
    public static function honorifics(): array
    {
        return \App\Lib\Harvester\Language\Vocabulary::words('honorifics', 'titles');
    }

    /** Tokens at least this long count as shared evidence (2 in a script written with no spaces: Language\TextUnits::evidenceLength). */
    public const MIN_SHARED_LEN = 3;

    /** @var array<string,true>|null */
    private static ?array $honorificSet = null;

    /** Lowercase, diacritics removed, every non letter or digit turned into a single space (Language\TextUnits::fold). */
    public static function fold(string $text): string
    {
        return TextUnits::fold($text);
    }

    /**
     * The folded tokens in reading order, leading title abbreviations removed.
     *
     * @return list<string>
     */
    public static function sequence(string $text): array
    {
        $fold = self::fold($text);
        if ($fold === '') {
            return [];
        }
        $set = self::honorificSet();
        // A run written with no spaces (Japanese, Chinese, Thai) is cut into its words.
        $tokens = TextUnits::split(explode(' ', $fold));
        while ($tokens !== [] && isset($set[$tokens[0]])) {
            array_shift($tokens);
        }
        return $tokens;
    }

    /** The text starts with a title abbreviation (honorifics()): it names a person ("Dr. Karim Benali"). */
    public static function titled(string $text): bool
    {
        $first = explode(' ', self::fold($text))[0];
        return $first !== '' && isset(self::honorificSet()[$first]);
    }

    /**
     * The folded tokens of a place (an address, a city), each address word in the form it is
     * compared in (MatchVocabulary::placeWord: "fourth" is "4th", "boulevard" is "bd"), and each
     * country's and listed city's name in its one form, whatever language writes it (PlaceNames:
     * "Deutschland" is "germany", "Lisboa" "lisbon"; the words for "number" left out). $asWritten:
     * the names as the text writes them.
     *
     * @return list<string>
     */
    public static function place(string $text, bool $asWritten = false): array
    {
        $tokens = $asWritten ? self::sequence($text) : PlaceNames::standard()->canonical(self::sequence($text));
        return array_map(static fn(string $t): string => MatchVocabulary::placeWord($t), $tokens);
    }

    /**
     * Tokens long enough to count as shared evidence, each once.
     *
     * @param list<string> $sequence
     * @return list<string>
     */
    public static function significant(array $sequence): array
    {
        return array_values(array_unique(array_filter($sequence, static fn(string $t) => TextUnits::isEvidence($t))));
    }

    /**
     * Single-letter tokens (initials), each once.
     *
     * @param list<string> $sequence
     * @return list<string>
     */
    public static function initials(array $sequence): array
    {
        return array_values(array_unique(array_filter($sequence, static fn(string $t) => mb_strlen($t) === 1 && !ctype_digit($t) && !TextUnits::hasNoSpaceScript($t))));
    }

    /**
     * The folded tokens, unique and sorted.
     *
     * @return list<string>
     */
    public static function of(string $text): array
    {
        $t = array_values(array_unique(self::sequence($text)));
        sort($t, SORT_STRING);
        return $t;
    }

    /**
     * Each pair of neighbouring tokens written as one.
     *
     * @param list<string> $sequence
     * @return list<string>
     */
    public static function glued(array $sequence): array
    {
        $out = [];
        for ($i = 0, $n = count($sequence) - 1; $i < $n; $i++) {
            $out[] = $sequence[$i] . $sequence[$i + 1];
        }
        return $out;
    }

    /**
     * When every token of $inner is found on the $outer side, the number of matched units of
     * at least MIN_SHARED_LEN characters (units $ignore accepts don't count); null when some
     * token of $inner is not there. A token matches as is or glued to its neighbour, on either side.
     *
     * @param list<string> $outer token sequence
     * @param list<string> $inner token sequence
     * @param (callable(string): bool)|null $ignore matched units that don't count as shared evidence
     */
    public static function coverage(array $outer, array $inner, ?callable $ignore = null): ?int
    {
        $counts = static fn(string $u): int => TextUnits::isEvidence($u) && ($ignore === null || !$ignore($u)) ? 1 : 0;
        $have = array_fill_keys(array_merge($outer, self::glued($outer)), true);
        $count = count($inner);
        $covered = array_fill(0, $count, false);
        $shared = 0;
        for ($i = 0; $i < $count; $i++) {
            if ($covered[$i]) {
                continue;
            }
            if (isset($have[$inner[$i]])) {
                $covered[$i] = true;
                $shared += $counts($inner[$i]);
            } elseif ($i + 1 < $count && isset($have[$inner[$i] . $inner[$i + 1]])) {
                $covered[$i] = $covered[$i + 1] = true;
                $shared += $counts($inner[$i] . $inner[$i + 1]);
            } else {
                return null;
            }
        }
        return $shared;
    }

    /** A folded token is a title abbreviation (honorifics()), wherever it is written ("Cabinet Dr X"). */
    public static function isHonorific(string $token): bool
    {
        return isset(self::honorificSet()[$token]);
    }

    /** @return array<string,true> */
    private static function honorificSet(): array
    {
        return self::$honorificSet ??= array_fill_keys(array_map(static fn(string $h) => str_replace('.', '', $h), self::honorifics()), true);
    }
}
