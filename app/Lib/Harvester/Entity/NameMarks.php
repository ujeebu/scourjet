<?php
namespace App\Lib\Harvester\Entity;

/**
 * An entry's name without the marks its page's markup and notes leave in it as a reader copies it (app/Config/name_marks.json):
 * - emphasis around words ("**Noma**", "_Kadeau_", "The *Samuel*") is markup: the words stay, the marks go. A mark opens only
 *   where no letter or digit is before it and closes only where none is after it, so a mark inside a word ("camelot_py",
 *   "M*A*S*H") is the name's own;
 * - an emphasised fragment the name ends with, after a spaced dash or beginning with a dash ("Kadeau _- ny_" as a list of
 *   Copenhagen's starred restaurants writes a new one, "Aure - *new*"), is the page's note on the entry, not its name: it goes.
 *   A dash with no emphasis ("Hotel Arts - Spa") or an emphasised last word with no dash before it stays.
 * A name that would be left with no letter or digit keeps its words. Used where a name is stored (RowNormalizer) and where it
 * is matched (EntityKeys), so a row stored before is matched as one stored now.
 */
final class NameMarks
{
    /** @var array{0: list<string>, 1: list<string>, 2: string}|null the emphasis marks (longest first), the dashes, the marks' bytes: read once */
    private static ?array $marks = null;

    public static function strip(string $name): string
    {
        [$emphasis, $dashes, $chars] = self::marks();
        $s = trim($name);
        // Most names carry no mark at all: left as they are, at no regex's cost.
        if ($s === '' || $chars === '' || strpbrk($s, $chars) === false) {
            return $s;
        }
        $dash = $dashes !== [] ? '[' . implode('', array_map(static fn(string $d): string => preg_quote($d, '/'), $dashes)) . ']' : null;
        foreach ($emphasis as $mark) {
            $m = preg_quote($mark, '/');
            $inside = '(?:(?!' . $m . ').)+';
            if ($dash !== null) {
                // The page's note last: "X _- note_" (its dash inside the emphasis) or "X - _note_" (before it).
                $note = '/(?:\s+' . $m . '\s*' . $dash . $inside . '|\s+' . $dash . '\s*' . $m . $inside . ')' . $m . '\s*$/u';
                $without = (string) preg_replace($note, '', $s);
                if ($without !== $s && preg_match('/[\p{L}\p{N}]/u', $without) === 1) { $s = trim($without); }
            }
        }
        foreach ($emphasis as $mark) {
            $m = preg_quote($mark, '/');
            $s = (string) preg_replace('/(?<![\p{L}\p{N}])' . $m . '(?=\S)((?:(?!' . $m . ').)+?)(?<=\S)' . $m . '(?![\p{L}\p{N}])/u', '$1', $s);
        }
        return trim($s);
    }

    /** @return array{0: list<string>, 1: list<string>, 2: string} the emphasis marks (longest first), the dashes, the marks' bytes */
    private static function marks(): array
    {
        if (self::$marks === null) {
            $data = (array) json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/name_marks.json'), true);
            $list = static fn(string $key): array => array_values(array_filter(array_map('strval', (array) ($data[$key] ?? [])), 'strlen'));
            $emphasis = $list('emphasis');
            usort($emphasis, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            self::$marks = [$emphasis, $list('dashes'), count_chars(implode('', $emphasis), 3)];
        }
        return self::$marks;
    }
}
