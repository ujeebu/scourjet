<?php
namespace App\Lib\Harvester\Read;

/**
 * Splits long page text into chunks under a character cap, on block boundaries (lines, so blank
 * lines, headings and list items), with the end of each chunk repeated at the start of the next
 * so an entry cut at a boundary is whole in one of them. A single line longer than the cap
 * (e.g. HTML text, which has no line breaks) is cut at whitespace.
 */
final class TextChunker
{
    public const OVERLAP = 500;

    /** @return list<string> */
    public static function split(string $text, int $cap, int $overlap = self::OVERLAP): array
    {
        if ($cap < 1 || mb_strlen($text) <= $cap) {
            return [$text];
        }
        $overlap = max(0, min($overlap, intdiv($cap, 4)));
        $units = [];
        foreach (preg_split('/(?<=\n)/u', $text) ?: [$text] as $line) {
            foreach (self::cut($line, $cap, $overlap) as $piece) {
                $units[] = $piece;
            }
        }
        $chunks = [];
        $cur = [];
        $len = 0;
        foreach ($units as $u) {
            $ul = mb_strlen($u);
            if ($cur !== [] && $len + $ul > $cap) {
                $chunks[] = implode('', $cur);
                // Carry the tail (whole units, up to $overlap chars) into the next chunk.
                $tail = [];
                $tl = 0;
                for ($i = count($cur) - 1; $i >= 0; $i--) {
                    $l = mb_strlen($cur[$i]);
                    if ($tl + $l > $overlap || $tl + $l + $ul > $cap) {
                        break;
                    }
                    array_unshift($tail, $cur[$i]);
                    $tl += $l;
                }
                $cur = $tail;
                $len = $tl;
            }
            $cur[] = $u;
            $len += $ul;
        }
        if ($cur !== []) {
            $chunks[] = implode('', $cur);
        }
        return $chunks;
    }

    /**
     * A line cut at whitespace into pieces of at most $cap characters; each piece starts about
     * $overlap characters before the end of the previous one (at a word start), so text that
     * straddles a cut is whole in one piece.
     * @return list<string>
     */
    private static function cut(string $line, int $cap, int $overlap): array
    {
        $out = [];
        while (mb_strlen($line) > $cap) {
            $head = mb_substr($line, 0, $cap);
            $at = mb_strrpos($head, ' ');
            $at = ($at === false || $at < $cap / 2) ? $cap : $at + 1;
            $out[] = mb_substr($line, 0, $at);
            $start = max(1, $at - $overlap);
            $sp = $start < $at ? mb_strpos($line, ' ', $start) : false;
            $start = ($sp !== false && $sp + 1 < $at) ? $sp + 1 : $at;
            $line = mb_substr($line, $start);
        }
        if ($line !== '') {
            $out[] = $line;
        }
        return $out;
    }
}
