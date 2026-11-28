<?php
namespace App\Lib\Harvester\Entity;

/**
 * What the duplicate matcher knows of a search beyond its rows (EntityResolver::sameNameInPlace, through the generic-token
 * settings it is given):
 * - its kind's words, in every language it reads (`kind_words`: "restaurant", "michelin", "starred"; "yoga", "studio",
 *   "estudio", "ioga"): the understanding's kind, its plural and synonyms, the entity type and the entity terms per language.
 *   Many names carry them beside their own words ("Geranium Restaurant", "Restaurant AOC", "Tattva Yoga Studio"): they tell
 *   no one entity's name from another's;
 * - its city (`city`): the first part of its location when that is no country ("Copenhagen"; "Barcelona" of "Barcelona,
 *   Catalonia, Spain"), as a place's words (IdentityTokens::place). A row that names no place is in it: a guide's
 *   "Noma Restaurant" with no address is in the Copenhagen the search looks in. A search of a country, or of no place,
 *   has none.
 * Folded like names.
 */
final class SearchContext
{
    /** @return list<string> the folded words of $sources' kind (a dataset's `sources`) */
    public static function kindWords(array $sources): array
    {
        $u = is_array($sources['understanding'] ?? null) ? $sources['understanding'] : [];
        $phrases = [$u['kind'] ?? null, $u['kind_plural'] ?? null, ...(array) ($u['kind_synonyms'] ?? []), $sources['entity_type'] ?? null,
            ...(array) ($sources['entity_terms'] ?? [])];
        foreach ((array) ($sources['terms'] ?? []) as $t) {
            if (is_array($t)) { array_push($phrases, ...(array) ($t['entity'] ?? [])); }
        }
        $out = [];
        foreach ($phrases as $p) {
            foreach (IdentityTokens::sequence(is_scalar($p) ? (string) $p : '') as $w) { $out[$w] = true; }
        }
        return array_map('strval', array_keys($out));
    }

    /** @return list<string> the place words of the city $sources' location names first; [] for a country or no location */
    public static function city(array $sources): array
    {
        $loc = is_scalar($sources['serp_location'] ?? null) ? trim((string) $sources['serp_location']) : '';
        $first = trim(explode(',', $loc)[0]);
        $words = $first !== '' ? IdentityTokens::place($first) : [];
        if ($words === []) { return []; }
        $named = PlaceNames::standard()->named($words);
        // A country's name (or a region code) is no city; a city that is a country's name too (Luxembourg, Singapore) is one.
        if (($named['countries'] !== [] && $named['cities'] === []) || preg_match('/^[A-Za-z]{2}$/', $first) === 1) { return []; }
        return $words;
    }

    /**
     * The generic-token settings (HarvesterConfig::entityGenericTokens) with the search's kind words and city.
     *
     * @param array{share?:float, min_rows?:int} $generic
     * @return array{share?:float, min_rows?:int, kind_words: list<string>, city: list<string>}
     */
    public static function with(array $generic, array $sources): array
    {
        return ['kind_words' => self::kindWords($sources), 'city' => self::city($sources)] + $generic;
    }
}
