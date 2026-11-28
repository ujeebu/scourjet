<?php
namespace App\Lib\Harvester\Discovery;

/**
 * The names an answer engine's reply gives (asked for one name per line, ToolPolicy's prompt): each
 * line or list item, its numbering, bullets, emphasis and links taken off, cut before what follows
 * a name (" - ", ": ", " (", a sentence's end); a line that reads as a sentence (more than
 * MAX_WORDS words, or the reply's own preamble) is no name. Once each (folded), at most $max, the
 * names in $exclude (the subject the request names) left out. Names only: nothing of the reply is
 * a value of a row.
 */
final class AnswerCandidates
{
    public const MAX_WORDS = 8;
    public const MAX_CHARS = 80;

    /** @param list<string> $exclude names never taken (the request's own subject) @return list<string> */
    public static function names(string $reply, int $max = 20, array $exclude = []): array
    {
        $skip = [];
        foreach ($exclude as $e) { $k = self::fold($e); if ($k !== '') { $skip[$k] = true; } }
        $out = [];
        $seen = [];
        $lines = preg_split('/\r\n|\r|\n/u', $reply) ?: [];
        // A reply on one line that lists names with commas or semicolons.
        if (count(array_filter($lines, static fn(string $l): bool => trim($l) !== '')) === 1 && preg_match('/[,;]/u', $reply)) {
            $lines = preg_split('/\s*[,;]\s*|\s+and\s+/u', trim($reply)) ?: [];
        }
        foreach ($lines as $line) {
            $n = self::clean($line);
            if ($n === null) { continue; }
            $k = self::fold($n);
            if ($k === '' || isset($seen[$k]) || isset($skip[$k])) { continue; }
            $seen[$k] = true;
            $out[] = $n;
            if (count($out) >= $max) { break; }
        }
        return $out;
    }

    private static function clean(string $line): ?string
    {
        $s = trim($line);
        if ($s === '' || preg_match('/^(#|>|```|\|)/u', $s)) { return null; }
        $s = (string) preg_replace('/^\s*(?:[-*•·–]+|\(?\d{1,3}[.)\]]|[a-z][.)])\s*/u', '', $s);   // a bullet or a number
        $s = (string) preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $s);                       // a markdown link: its text
        $s = (string) preg_replace('/[*_`]+/u', '', $s);                                         // emphasis
        $s = (string) preg_replace('/(?:\s+[-–—]\s|:\s|\s+\().*$/u', '', $s);                     // what follows the name
        $s = (string) preg_replace('/[.:;,!?]+$/u', '', trim($s));
        $s = trim($s);
        if ($s === '' || mb_strlen($s) > self::MAX_CHARS || mb_strlen($s) < 2) { return null; }
        $words = preg_split('/\s+/u', $s) ?: [];
        if (count($words) > self::MAX_WORDS) { return null; }
        // The reply's own words around the list ("Here are", "Sure", "Note"), not a name.
        if (preg_match('/^(here|sure|note|these|the following|i |i\'m|as of|based on|please|sorry|certainly|below)\b/iu', $s)) { return null; }
        if (!preg_match('/[\p{L}\p{N}]/u', $s)) { return null; }
        return $s;
    }

    private static function fold(string $s): string
    {
        return implode(' ', \App\Lib\Harvester\Entity\IdentityTokens::sequence($s));
    }
}
