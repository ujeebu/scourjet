<?php
namespace App\Lib\Harvester\Entity;

/**
 * What one row of a search is (the planner's entity type, free text from the request, with the
 * list noun and synonyms the planner says sources use for it) against what a source's items are
 * (a recipe's list name): the same when they share a word, in its singular or plural form. The
 * entity's words in other languages come with its terms: a search not in English carries the
 * drafter's entity terms in each of its languages, English among them (sources.terms), so an
 * entity named "chaîne YouTube" meets a list named "channels". Either side unknown, or a list name that says nothing of its items
 * (items, results, data...), never tells them apart.
 */
final class EntityType
{
    /** List names that name no kind of item. */
    private const GENERIC = ['item', 'result', 'entry', 'record', 'row', 'data', 'list', 'node', 'element', 'object', 'hit', 'card', 'match'];

    /** @param list<string> $terms the list noun and synonyms the sources use for the entity (the planner's) */
    public static function same(string $itemKind, string $entityType, array $terms = []): bool
    {
        $items = self::words($itemKind);
        $entity = self::words(implode(' ', [$entityType, ...array_map('strval', $terms)]));
        if ($items === [] || $entity === [] || array_diff($items, self::GENERIC) === []) {
            return true;
        }
        return array_intersect($items, $entity) !== [];
    }

    /**
     * @return list<string> the text's words, lower-cased, each in its singular form (English endings);
     *         a run of a script written with no spaces cut into its words, which count from 2 characters
     */
    private static function words(string $text): array
    {
        $out = [];
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (\App\Lib\Harvester\Language\TextUnits::split($tokens) as $w) {
            if (!\App\Lib\Harvester\Language\TextUnits::isEvidence($w)) { continue; }
            $out[] = self::singular($w);
        }
        return array_values(array_unique($out));
    }

    /** A word in its singular form (English endings): the form kinds of entity are compared in. */
    public static function singular(string $w): string
    {
        return match (true) {
            str_ends_with($w, 'ies') && mb_strlen($w) > 4 => mb_substr($w, 0, -3) . 'y',
            (bool) preg_match('/(ss|sh|ch|x|z)es$/', $w) => mb_substr($w, 0, -2),
            str_ends_with($w, 's') && !str_ends_with($w, 'ss') && mb_strlen($w) > 3 => mb_substr($w, 0, -1),
            default => $w,
        };
    }
}
