<?php
namespace App\Lib\Harvester\Attribution;

/**
 * Whether a page read for one entity (its detail page, a page a gap fill or a reveal reads)
 * shows its values as that entity's. The page must name the entity, and a value must stand in
 * the entity's own block, not in another entry's:
 * - NOT_ON_PAGE, every value: the page names the entity nowhere (its body, title, headings or
 *   breadcrumbs): a stale or reused link, a page about someone else;
 * - Attribution::OUTSIDE_BLOCK, a contact value: the page also names other entries of the search
 *   (seen on its host: a "nearby" or "similar" block, a practice's other people), and the value
 *   stands in one of their blocks or in none, never in the entity's (Attribution's blocks, read
 *   as on a listing page).
 * Other entries whose name is the entity's, or whose words are all its words or hold all of
 *   them (one entity written two ways), are not told apart from it. A name with no word to look
 * for is not judged.
 */
final class EntityOnPage
{
    public const NOT_ON_PAGE = 'entity_not_on_page';

    /** Most other entries' names looked for on one page. */
    private const MAX_OTHERS = 60;

    /** The key the entity's name is given under among the entries (no schema field is named so). */
    private const NAME = "\0name";

    /**
     * @param array<string,mixed> $values the values read for the entity, field => value
     * @param array<string,string> $types the contact fields (Attribution::contactTypes())
     * @param list<string> $others the names of the search's other entries seen on the page's host
     * @return array<string,string> field => why the value is not the entity's
     */
    public static function check(PageLayout $page, string $name, array $values, array $types, array $others = []): array
    {
        $words = PageLayout::nameWords($name);
        if ($values === [] || $words === []) { return []; }
        if (!self::named($page, $name, $words)) {
            return array_fill_keys(array_map('strval', array_keys($values)), self::NOT_ON_PAGE);
        }
        $near = self::othersOn($page, $words, $others);
        if ($near === []) { return []; }
        $entities = [[self::NAME => $name] + $values];
        foreach ($near as $n) { $entities[] = [self::NAME => $n]; }
        $out = [];
        foreach (Attribution::listingVerdicts($page, $entities, $types, self::NAME, $page->host())[0] ?? [] as $f => $v) {
            if ($v === Attribution::OUTSIDE_BLOCK) { $out[(string) $f] = $v; }
        }
        return $out;
    }

    /**
     * True when the page names the entity: its name stands in the body (PageLayout's anchors),
     * or its words do anywhere in the page's text or labels, however often (a one-word name a
     * page repeats all over is still named there): all of them for a name of one or two words,
     * two of them for a longer one (a name with a tail of trade and place words). A product's
     * model code counts in any spelling the page joins or splits ("OLED65C3" in "OLED65C3PSA").
     *
     * @param list<string> $words the name's words (PageLayout::nameWords)
     */
    private static function named(PageLayout $page, string $name, array $words): bool
    {
        if ($page->nameAnchors($name) !== []) { return true; }
        $onPage = PageLayout::nameWords($page->text() . ' ' . implode(' ', $page->labels()));
        $set = array_fill_keys($onPage, true);
        $joined = ' ' . implode(' ', $onPage) . ' ';
        $squeezed = str_replace(' ', '', $joined);
        $found = 0;
        foreach (array_unique($words) as $w) {
            $code = preg_match('/\d/', $w) === 1 && preg_match('/\p{L}/u', $w) === 1;
            if (isset($set[$w]) || ($code && str_contains($squeezed, $w))) { $found++; }
        }
        return $found >= (count(array_unique($words)) <= 2 ? count(array_unique($words)) : 2);
    }

    /**
     * The other entries' names the page may show: not the entity under another spelling, with
     * their words on the page.
     *
     * @param list<string> $words
     * @param list<string> $others
     * @return list<string>
     */
    private static function othersOn(PageLayout $page, array $words, array $others): array
    {
        if ($others === []) { return []; }
        $onPage = array_fill_keys(PageLayout::nameWords($page->text()), true);
        $mine = array_fill_keys($words, true);
        $out = [];
        foreach ($others as $o) {
            $w = array_values(array_unique(PageLayout::nameWords((string) $o)));
            if ($w === []) { continue; }
            $theirs = array_fill_keys($w, true);
            if (array_diff_key($theirs, $mine) === [] || array_diff_key($mine, $theirs) === []) { continue; }   // one entity written two ways
            $present = count(array_filter($w, static fn(string $x): bool => isset($onPage[$x])));
            if ($present < min(2, count($w))) { continue; }
            $out[] = (string) $o;
            if (count($out) >= self::MAX_OTHERS) { break; }
        }
        return $out;
    }
}
