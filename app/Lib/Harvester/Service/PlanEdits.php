<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Understanding\Assignment;

/**
 * The edits a plan's parts take, as pure functions over the values they change (preflight C17): the columns (a schema and
 * its duplicate key), the place (a search's sources), the searches (a plan's queries) and what one row is and what makes it
 * count (the reading of the request, on the plan and the search). The plan card's edits (PlanCardController,
 * PlanWorkflow::editUnderstanding) and a change applied in the person's words (PlanChange) all make them here, so a card edit
 * and an Apply make the same plan. Nothing is read or saved: each takes what it changes and gives it back changed.
 */
final class PlanEdits
{
    /** What a column added by name is: plain text, a value of the row, not required. */
    public const NEW_COLUMN = ['type' => 'string', 'role' => 'value', 'required' => false];

    /**
     * The index in $schema of the column named $name (ignoring case), or null; with $byLabel, one whose label
     * (Workbook::label) is $name counts too. @param array<int, mixed> $schema
     */
    public static function columnAt(array $schema, string $name, bool $byLabel = false): ?int
    {
        $want = mb_strtolower(trim($name));
        foreach (array_values($schema) as $i => $f) {
            $n = is_array($f) ? (string) ($f['name'] ?? '') : '';
            if ($n !== '' && (mb_strtolower($n) === $want || ($byLabel && mb_strtolower(Workbook::label($n)) === $want))) { return $i; }
        }
        return null;
    }

    /** $schema with a column named $name at its end (NEW_COLUMN). @param array<int, mixed> $schema @return list<mixed> */
    public static function withColumn(array $schema, string $name): array
    {
        return [...array_values($schema), ['name' => $name] + self::NEW_COLUMN];
    }

    /**
     * True when the column at $at may be removed: it is not the schema's last, it does not tell rows apart (its role is not
     * identity) and no entry of the duplicate key names it. @param array<int, mixed> $schema @param list<mixed> $dedupKey
     */
    public static function removable(array $schema, array $dedupKey, int $at): bool
    {
        $schema = array_values($schema);
        $f = $schema[$at] ?? null;
        if (!is_array($f) || count($schema) <= 1 || ($f['role'] ?? '') === 'identity') { return false; }
        foreach ($dedupKey as $k) {
            if (in_array((string) ($f['name'] ?? ''), explode('+', (string) $k), true)) { return false; }
        }
        return true;
    }

    /**
     * The duplicate key kept to the columns still in $schema: an entry (columns joined by "+") stays only while every column
     * it names is there. @param list<mixed> $dedupKey @param array<int, mixed> $schema @return list<string>
     */
    public static function dedupKeyFor(array $dedupKey, array $schema): array
    {
        $names = array_map(static fn($f): string => is_array($f) ? (string) ($f['name'] ?? '') : '', array_values($schema));
        return array_values(array_filter(array_map('strval', $dedupKey), static function (string $k) use ($names): bool {
            foreach (explode('+', $k) as $part) { if (!in_array($part, $names, true)) { return false; } }
            return true;
        }));
    }

    /**
     * $sources with the place $where, as the person gave it (location and serp_location, location_source "caller"), or with
     * no place at all for '' (it searches anywhere). @param array<string, mixed> $sources @return array<string, mixed>
     */
    public static function where(array $sources, string $where): array
    {
        if (trim($where) === '') {
            unset($sources['location'], $sources['serp_location'], $sources['location_source']);
            return $sources;
        }
        return array_replace($sources, ['location' => $where, 'serp_location' => $where, 'location_source' => 'caller']);
    }

    /**
     * The reading of the request with what one row is ($kind) and what makes it count ($criteria) changed (null: as it is),
     * marked edited: [the plan's body, the search's sources], both with it, or null when there is no reading to change (the
     * plan's, else the search's own, as PlanCard::build reads it). Another kind drops the old kind's other words (its plural,
     * its synonyms, its entity terms); the body's entity_type is the kind, and the search keeps the entity terms the plan has.
     * The plan's body holds the reading when it had one.
     *
     * @param array<string, mixed> $body @param array<string, mixed> $sources
     * @return ?array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function understanding(array $body, array $sources, ?string $kind, ?string $criteria): ?array
    {
        $a = Assignment::fromArray($body['understanding'] ?? ($sources['understanding'] ?? null));
        if ($a === null) { return null; }
        $kind ??= $a->kind;
        $same = mb_strtolower($kind) === mb_strtolower($a->kind);
        $a = $a->with(['kind' => $kind, 'criteria' => $criteria ?? $a->criteria, 'edited' => true] + ($same ? [] : ['kind_plural' => '', 'kind_synonyms' => []]));
        $terms = $same ? array_values((array) ($body['entity_terms'] ?? [])) : [];
        $body = array_replace($body, ['entity_type' => $kind, 'entity_terms' => $terms] + (isset($body['understanding']) ? ['understanding' => $a->toArray()] : []));
        $sources = array_replace($sources, ['entity_type' => $kind, 'understanding' => $a->toArray()]);
        if ($terms === []) { unset($sources['entity_terms']); } else { $sources['entity_terms'] = $terms; }
        return [$body, $sources];
    }

    /**
     * $queries without those in $drop and with those of $add it does not have, in order (each compared as written). With
     * $neverEmpty, a plan whose every search is dropped and none added keeps its first one: a plan always has a search.
     *
     * @param list<string> $queries @param list<string> $drop @param list<string> $add @return list<string>
     */
    public static function searches(array $queries, array $drop, array $add, bool $neverEmpty = false): array
    {
        $out = array_values(array_filter($queries, static fn(string $q): bool => !in_array($q, $drop, true)));
        foreach ($add as $q) {
            if ($q !== '' && !in_array($q, $out, true)) { $out[] = $q; }
        }
        return $out === [] && $neverEmpty && $queries !== [] ? [$queries[0]] : $out;
    }
}
