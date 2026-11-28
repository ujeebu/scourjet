<?php

declare(strict_types=1);

namespace App\Lib\Engine\Plan;

/**
 * The person's own sources in a v2 plan (source-selection 6.1: only what the person typed is pinned, and it runs first):
 * a search or a page the person adds to the plan (Setup, an edit of the plan: an edit whose source is the person's) joins
 * the plan's `v2.person` list, which the action model pins. What a self-check or a note's reading adds is not the person's.
 * A v1 plan (no v2 block) is left as it is.
 */
final class PersonEdits
{
    /** The edit's source when the person made it (PlanWorkflow::editPlan). */
    public const PERSON = 'user';

    /**
     * @param array<string, mixed> $before the plan's body before the edit
     * @param array<string, mixed> $after the edited body
     * @return array<string, mixed> $after, with the person's additions in v2.person
     */
    public static function mark(array $before, array $after, string $source): array
    {
        if ($source !== self::PERSON || !is_array($after['v2'] ?? null) || isset($after['v2']['fallback'])) { return $after; }
        $had = array_flip(array_map([self::class, 'key'], [...self::entries($before)]));
        $person = array_values(array_filter(array_map('strval', (array) ($before['v2']['person'] ?? [])), 'strlen'));
        $now = array_map([self::class, 'key'], self::entries($after));
        foreach (self::entries($after) as $i => $value) {
            if (!isset($had[$now[$i]]) && !in_array($value, $person, true)) { $person[] = $value; }
        }
        // A source the person took out of the plan is no longer theirs to pin.
        $kept = array_flip($now);
        $person = array_values(array_filter($person, static fn(string $v): bool => isset($kept[self::key($v)])));
        $after['v2']['person'] = $person;
        return $after;
    }

    /** @return list<string> the plan's plain searches and its pages (queries and seeds) */
    private static function entries(array $body): array
    {
        $out = [];
        foreach ([...(array) ($body['queries'] ?? []), ...(array) ($body['seeds'] ?? [])] as $v) {
            if (is_string($v) && trim($v) !== '') { $out[] = trim($v); }
        }
        return $out;
    }

    public static function key(string $v): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $v)));
    }
}
