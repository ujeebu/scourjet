<?php
namespace App\Lib\Harvester\Entity;

/**
 * The other ways a name writes the same entity, for a shared key whose names conflict as written
 * (EntityKeys::formsCompatible):
 * - an acronym in brackets right after the words it is the initials of ("Mobile World Congress
 *   (MWC)") stands for them: the name reads as the expansion alone and as the acronym alone
 *   (aliases()). Only where a name writes both: an acronym is never expanded by guess;
 * - a year the row's own dates hold, written in the name ("2027") or glued to it ("MWC27",
 *   "MWC2027"), and a word of the row's own place fields ("Barcelona" in "MWC Barcelona 2027")
 *   say when and where, not which entity: reduce() leaves them out. A year no date of the row
 *   holds, or a place not its own, stays in the name and still tells two entities apart.
 * No word list: the dates and places are the row's own values.
 */
final class NameForms
{
    /** Longest word an acronym may skip between the words it is the initials of ("on", "of", "the", "de"). */
    private const SKIPPABLE_LEN = 3;

    /**
     * The expansion alone and the acronym alone, each with the words written after the bracket,
     * when the name writes an acronym in brackets after the words it is the initials of (in
     * order, short words allowed in between); [] otherwise.
     *
     * @return list<list<string>>
     */
    public static function aliases(string $name): array
    {
        if (preg_match('/^(.*?)\s*[\(\[]\s*([^\(\)\[\]]+?)\s*[\)\]]\s*(.*)$/u', $name, $m) !== 1) {
            return [];
        }
        $acronym = IdentityTokens::sequence($m[2]);
        if (count($acronym) !== 1 || !preg_match('/^\p{L}{2,}$/u', $acronym[0])) {
            return [];
        }
        $letters = preg_split('//u', $acronym[0], -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $before = IdentityTokens::sequence($m[1]);
        $after = IdentityTokens::sequence($m[3]);
        // Walk back from the last word before the bracket, one initial per letter.
        $l = count($letters) - 1;
        $start = null;
        for ($w = count($before) - 1; $w >= 0 && $l >= 0; $w--) {
            $word = $before[$w];
            if (mb_substr($word, 0, 1) === $letters[$l]) {
                $l--;
                $start = $w;
            } elseif ($start === null || mb_strlen($word) > self::SKIPPABLE_LEN) {
                return [];
            }
        }
        if ($l >= 0 || $start === null) {
            return [];
        }
        $head = array_slice($before, 0, $start);
        return [
            [...$head, ...array_slice($before, $start), ...$after],
            [...$head, $acronym[0], ...$after],
        ];
    }

    /**
     * The name without the years $years holds (written apart, or glued after two letters or more:
     * "mwc27", "mwc2027") and without the words of $place (the row's own place fields). Empty
     * when nothing else is left.
     *
     * @param list<string> $tokens folded name tokens
     * @param list<string> $years four-digit years the row's own dates hold
     * @param list<string> $place the folded tokens of the row's own place fields
     * @return list<string>
     */
    public static function reduce(array $tokens, array $years, array $place): array
    {
        $isYear = static function (string $digits) use ($years): bool {
            $full = strlen($digits) === 2 ? '20' . $digits : $digits;
            return in_array($full, $years, true);
        };
        $out = [];
        foreach ($tokens as $i => $t) {
            if (in_array($t, $place, true)) {
                continue;
            }
            if (ctype_digit($t) && (strlen($t) === 4 || ($i > 0 && strlen($t) === 2)) && $isYear($t)) {
                continue;
            }
            if (preg_match('/^(\p{L}{2,})(\d{2}|\d{4})$/u', $t, $m) === 1 && $isYear($m[2])) {
                $out[] = $m[1];
                continue;
            }
            $out[] = $t;
        }
        return $out;
    }
}
