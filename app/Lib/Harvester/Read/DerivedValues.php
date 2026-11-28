<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Harvester\Entity\Countries;

/**
 * Values a read computed or borrowed instead of reading them as the entity's: never stored as fact.
 *  - a region that only restates where the request looks ("Europe" as the country of a "tech
 *    conference in Europe" whose venue is undecided);
 *  - a year copied from the one date a page shows (a page that gives only "13 Oct 2026" shows no
 *    separate year: the year column stays empty, its date column keeps the date).
 * (A date a page does not show in any form, such as a start date plus "4 days", is left out by
 * the targeted reads: Validators\RangeEvidence::untracedDates.)
 */
final class DerivedValues
{
    /**
     * @param array<string,mixed> $values one entry's values
     * @param array<string,string> $types field => type
     * @return array<string,string> field => why its value is no fact of the entity
     */
    public static function of(array $values, array $types, string $pageText, string $objective): array
    {
        $out = [];
        $countries = Countries::standard();
        $scope = $countries->locationsIn($objective);
        foreach ($values as $f => $v) {
            if (!is_string($v) || trim($v) === '') { continue; }
            $type = $types[$f] ?? 'string';
            // A region (a place standing for several countries) the request itself names.
            if ($type === 'string' && $scope !== [] && ($codes = $countries->resolve([trim($v)])) !== null && count($codes) > 1
                && array_diff($codes, $scope) === [] && count($codes) >= count($scope)) {
                $out[$f] = 'restates_scope';
            }
        }
        // A label of the request's own scope stored as a value (CS19): a place in a column that holds no place (a
        // tender's buyer "Canada", a company "Lyon, France") is the page's or the request's label, not the entity's; an
        // address that writes only places, no street number or postcode ("Lyon", "Lyon, France"), is incomplete: wanted.
        $objectiveWords = array_flip(\App\Lib\Harvester\Entity\IdentityTokens::sequence($objective));
        foreach ($values as $f => $v) {
            if (isset($out[$f]) || !is_string($v) || trim($v) === '' || !in_array($types[$f] ?? 'string', ['string', 'text', 'address'], true)) { continue; }
            $kind = self::placeColumn((string) $f, $types[$f] ?? 'string');
            if ($kind === 'place') { continue; }
            // Only places: every part (between commas, slashes, brackets) a country, a region or a word of the request.
            $parts = array_values(array_filter(array_map('trim', preg_split('/[,\/()|;]+/u', $v) ?: []), 'strlen'));
            $isPlace = $parts !== [];
            foreach ($parts as $part) {
                $words = \App\Lib\Harvester\Entity\IdentityTokens::sequence($part);
                $inRequest = $words !== [] && count($words) <= 3 && array_diff($words, array_keys($objectiveWords)) === [];
                if (!$inRequest && $countries->resolve([$part]) === null) { $isPlace = false; break; }
            }
            $isPlace = $isPlace && array_filter($parts, static fn(string $p): bool => $countries->resolve([$p]) !== null || preg_match('/\p{Lu}/u', $p) === 1) !== [];
            if ($kind === 'address') {
                // ("Bergen, Norway": a "City, Country" form is a place too.)
                if (preg_match('/\d/', $v) !== 1 && ($isPlace || $countries->resolve([trim($v)]) !== null)) { $out[$f] = 'place_only_address'; }
                continue;
            }
            // In a column of no place, only a country or region counts (a word of the request alone may be the entity's own word).
            // (a short code alone, "GT", is no place name there: a company's initials).
            if ($isPlace && $scope !== [] && array_filter($parts, static fn(string $p): bool => mb_strlen($p) > 3 && $countries->resolve([$p]) !== null) !== []) { $out[$f] = 'restates_scope'; }
        }
        // A year that is only the year of a date the page shows.
        foreach ($values as $f => $v) {
            if (!in_array($types[$f] ?? '', ['number', 'integer', 'int'], true) || !is_scalar($v) || !preg_match('/^\s*(19|20)\d{2}\s*$/', (string) $v)) { continue; }
            $year = trim((string) $v);
            $dated = false;
            foreach ($values as $g => $w) {
                if (($types[$g] ?? '') === 'date' && is_string($w) && str_contains($w, $year)) { $dated = true; }
            }
            if ($dated && $pageText !== '' && !self::standalone($year, $pageText)) { $out[$f] = 'year_of_a_date'; }
        }
        return $out;
    }

    /** @var ?array{place_words: list<string>, address_words: list<string>, coordinate_words: list<string>} app/Config/place_columns.json */
    private static ?array $placeColumns = null;

    /** @return array{place_words: list<string>, address_words: list<string>, coordinate_words: list<string>} */
    private static function placeWords(): array
    {
        return self::$placeColumns ??= (array) json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/place_columns.json'), true)
            + ['place_words' => [], 'address_words' => [], 'coordinate_words' => []];
    }

    /** Whether a record's key is a coordinate: its last segment made only of coordinate words ("latitude", "gps_coordinates.lng"). */
    public static function coordinateKey(string $key): bool
    {
        $leaf = str_contains($key, '.') ? substr($key, (int) strrpos($key, '.') + 1) : $key;
        $words = \App\Lib\Harvester\Entity\IdentityTokens::sequence(str_replace('_', ' ', (string) preg_replace('/([a-z])([A-Z])/', '$1 $2', $leaf)));
        return $words !== [] && array_diff($words, (array) self::placeWords()['coordinate_words']) === [];
    }

    /** Whether a column holds coordinates: its name holds a coordinate word ("Latitude", "GPS coordinates", "lat_lng"). */
    public static function coordinateColumn(string $field): bool
    {
        $words = \App\Lib\Harvester\Entity\IdentityTokens::sequence(str_replace('_', ' ', $field));
        return array_intersect($words, (array) self::placeWords()['coordinate_words']) !== [];
    }

    /** 'address' for a street-address column, 'place' for another column of places, '' for a column that holds no place. */
    public static function placeColumn(string $field, string $type): string
    {
        self::placeWords();
        $words = \App\Lib\Harvester\Entity\IdentityTokens::sequence(str_replace('_', ' ', $field));
        $has = static fn(array $list): bool => array_filter($words, static fn(string $w): bool => in_array($w, $list, true) || array_filter($list, static fn(string $l): bool => str_starts_with($w, $l)) !== []) !== [];
        if ($type === 'address' || $has((array) self::$placeColumns['address_words'])) { return 'address'; }
        return $has((array) self::$placeColumns['place_words']) ? 'place' : '';
    }

    /** Whether a column holds a city: a text column whose name holds a city word and no address word (place_columns.json). */
    public static function cityColumn(string $field, string $type): bool
    {
        if (!in_array($type, ['', 'string', 'text'], true) || self::placeColumn($field, $type) === 'address') { return false; }
        $words = \App\Lib\Harvester\Entity\IdentityTokens::sequence(str_replace('_', ' ', $field));
        return array_intersect($words, (array) (self::placeWords()['city_words'] ?? [])) !== [];
    }

    /** Dates as pages write them (ISO, day month year, month day year, numeric). */
    private const DATE = '/\b\d{4}-\d{1,2}-\d{1,2}\b|\b\d{1,2}(st|nd|rd|th)?\s+\p{L}{3,9}\.?,?\s+\d{4}\b|\b\p{L}{3,9}\.?\s+\d{1,2}(st|nd|rd|th)?,?\s+\d{4}\b|\b\d{1,2}[\/.]\d{1,2}[\/.]\d{4}\b/u';

    /** True when the page writes $year outside a full date. */
    private static function standalone(string $year, string $text): bool
    {
        $bare = (string) preg_replace(self::DATE, ' ', strip_tags($text));
        return preg_match('/(?<![\d-])' . preg_quote($year, '/') . '(?![\d-])/', $bare) === 1;
    }
}
