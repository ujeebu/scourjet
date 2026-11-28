<?php
namespace App\Lib\Harvester\Read;

/**
 * An entry's own text on the page it was read from: a short snippet starting where the page names it, so a check can
 * judge a row whose values give only an acronym ("NeurIPS 2027") by what its listing says of it. Bounded (MAX
 * characters), from the page already read: no extra read. '' when the page does not name the entry.
 */
final class EntryText
{
    /** Longest snippet kept, in characters. */
    public const MAX = 240;

    /** Shortest name looked for: a shorter one matches too much. */
    private const MIN_NAME = 3;

    /** The page's text as the snippets are cut from it: markup out, every run of spaces one space. */
    public static function plain(string $page): string
    {
        $t = str_contains($page, '<') && preg_match('/<\/?[a-z][^>]*>/i', $page) === 1
            ? html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $page)), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $page;
        // Markdown links keep their words, not their addresses; emphasis marks go.
        $t = (string) preg_replace(['/!?\[([^\]]*)\]\([^)]*\)/u', '/[*_`#>|]+/u'], ['$1', ' '], $t);
        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    /** The snippet of $plain (plain()) that starts where it names $name, at most MAX characters, ended at a word. */
    public static function of(string $name, string $plain): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if (mb_strlen($name) < self::MIN_NAME || $plain === '') { return ''; }
        $at = mb_stripos($plain, $name);
        if ($at === false) { return ''; }
        $s = mb_substr($plain, $at, self::MAX + 1);
        if (mb_strlen($s) > self::MAX) {
            $s = mb_substr($s, 0, self::MAX);
            $cut = mb_strrpos($s, ' ');
            if ($cut !== false && $cut > mb_strlen($name)) { $s = mb_substr($s, 0, $cut); }
        }
        return trim($s);
    }
}
