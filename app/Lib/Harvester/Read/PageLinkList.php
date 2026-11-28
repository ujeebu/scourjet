<?php
namespace App\Lib\Harvester\Read;

/**
 * The link list that follows a page's text when the text itself keeps no link (a /markdown read's
 * references, Provider\UjeebuProvider): a heading, then "- [label](url)" lines in page order. A
 * page read in parts gives each part the links of its own entries: those whose label's words the
 * part holds, and the ones no part names (an unlabelled link, a label no part holds) beside the
 * link before them.
 */
final class PageLinkList
{
    public const HEADING = "\n\n## Links on the page\n";

    /** @return array{0: string, 1: list<array{0: string, 1: string}>} the text without its link list, and the list's [label, url] in order */
    public static function split(string $text): array
    {
        $at = strrpos($text, self::HEADING);
        if ($at === false) { return [$text, []]; }
        $links = [];
        preg_match_all('/^- \[(.*)\]\((\S+)\)$/m', substr($text, $at + strlen(self::HEADING)), $m, PREG_SET_ORDER);
        foreach ($m as $x) { $links[] = [$x[1], $x[2]]; }
        return [substr($text, 0, $at), $links];
    }

    /**
     * The parts, each followed by its links.
     *
     * @param list<string> $parts
     * @param list<array{0: string, 1: string}> $links
     * @return list<string>
     */
    public static function spread(array $parts, array $links): array
    {
        if ($links === [] || $parts === []) { return $parts; }
        $folded = array_map(static fn(string $p): string => mb_strtolower($p), $parts);
        $lines = array_fill(0, count($parts), []);
        $previous = [0];
        foreach ($links as [$label, $url]) {
            $words = $label === $url ? [] : self::words($label);
            $in = [];
            if ($words !== []) {
                foreach ($folded as $i => $p) {
                    $all = true;
                    foreach ($words as $w) { if (!str_contains($p, $w)) { $all = false; break; } }
                    if ($all) { $in[] = $i; }
                }
            }
            if ($in === []) { $in = $previous; }
            foreach ($in as $i) { $lines[$i][] = '- [' . $label . '](' . $url . ')'; }
            $previous = $in;
        }
        $out = [];
        foreach ($parts as $i => $p) {
            $out[] = $lines[$i] === [] ? $p : $p . self::HEADING . implode("\n", $lines[$i]);
        }
        return $out;
    }

    /** @return list<string> a label's words that tell it apart: three letters or more, or any number */
    private static function words(string $label): array
    {
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N},.]+/u', mb_strtolower($label), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
            $w = trim($w, '.,');
            if ($w !== '' && (mb_strlen($w) >= 3 || preg_match('/\d/', $w))) { $out[] = $w; }
        }
        return array_values(array_unique($out));
    }
}
