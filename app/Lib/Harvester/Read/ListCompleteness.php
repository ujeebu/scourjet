<?php
namespace App\Lib\Harvester\Read;

/**
 * List values a listing page shows cut short (an author list "A, B et al.", "A, B … Z", "+3 more",
 * or only its first few: a page that shows every entry's list at the same small length). Such a
 * value is the entry's, but incomplete: it is stored flagged FLAG, its column stays wanted, and the
 * entity's own page completes it (Enrich\GapFillCandidates, Entity\MergePolicy).
 *
 * A column is a list on a page when most of its values there hold several items (split at commas,
 * semicolons, "and", line ends). The markers are data (app/Config/list_truncation.json).
 */
final class ListCompleteness
{
    public const FLAG = 'incomplete';

    /** Fewest list values on a page before a common length reads as the page's cap. */
    private const CAP_MIN_VALUES = 3;
    /** Longest list length taken as a page's cap (a page showing up to 4 names of each). */
    private const CAP_MAX_ITEMS = 4;

    /**
     * @param list<array<string,mixed>> $entries the page's entries (raw values)
     * @param array<string,string> $types field => type (text columns only are lists)
     * @param list<string> $places the place columns (Entity\Normalizer::localityFieldNames): never lists
     * @return array<int, list<string>> entry index => the list fields it shows cut short
     */
    public static function truncated(array $entries, array $types, ?string $identity, array $places = []): array
    {
        $out = [];
        foreach ($types as $f => $type) {
            // A place (an address's parts) is no list of things.
            if ($f === $identity || in_array($f, $places, true) || !in_array($type, ['string', 'text'], true)) { continue; }
            $counts = [];
            $filled = 0;
            foreach ($entries as $i => $e) {
                $v = $e[$f] ?? null;
                if (!is_string($v) || trim($v) === '') { continue; }
                $filled++;
                if (self::marked($v)) { $out[$i][] = (string) $f; continue; }
                $items = self::items($v);
                // Items of a list of things: short, with no number (never an address's parts or a sentence).
                $named = array_filter($items, static fn(string $x): bool => preg_match('/\d/', $x) === 0 && count(preg_split('/\s+/u', $x) ?: []) <= 5);
                if (count($items) >= 2 && count($named) === count($items)) { $counts[$i] = count($items); }
            }
            // A list column: most of its values on the page hold several items.
            if ($counts === [] || count($counts) * 2 < $filled) { continue; }
            $cap = max($counts);
            $atCap = array_keys(array_filter($counts, static fn(int $n): bool => $n === $cap));
            if (count($counts) >= self::CAP_MIN_VALUES && $cap <= self::CAP_MAX_ITEMS && count($atCap) * 2 >= count($counts)) {
                foreach ($atCap as $i) { $out[$i][] = (string) $f; }
            }
        }
        ksort($out);
        return array_map(static fn(array $fs): array => array_values(array_unique($fs)), $out);
    }

    /** True when the value says it is cut short. */
    public static function marked(string $value): bool
    {
        foreach (self::markers() as $m) {
            if (@preg_match('/' . str_replace('/', '\/', $m) . '/iu', $value) === 1) { return true; }
        }
        return false;
    }

    /** @return list<string> a list value's items */
    public static function items(string $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\s*[,;\n]\s*|\s+and\s+|\s+&\s+/u', $value) ?: []), 'strlen'));
    }

    /** @var list<string>|null */
    private static ?array $markers = null;

    /** @return list<string> */
    private static function markers(): array
    {
        if (self::$markers === null) {
            // Every language's and the marks no language owns: app/Config/list_truncation.json through Language\Vocabulary.
            self::$markers = \App\Lib\Harvester\Language\Vocabulary::words('list_truncation', 'markers');
        }
        return self::$markers;
    }
}
