<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Entity\Countries;

/**
 * The order a pass runs its web searches in, when the request looks in several places ("US and UK
 * retailers"): each place's searches take turns (the first of each place, then searches naming no
 * one place, then the second of each...), the order within each kept. A pass cut short by its
 * deadline then covers every place rather than the first one the plan listed. With one place or
 * none, the plan's order stands.
 */
final class QueryOrder
{
    /**
     * @param list<string> $queries
     * @param mixed $location the search's serp_location (a name, a list of names, or null)
     * @return list<string>
     */
    public static function interleave(array $queries, mixed $location): array
    {
        $countries = Countries::standard();
        $places = array_fill_keys(array_keys(self::places($location)), []);
        if (count($places) < 2) { return $queries; }
        $any = [];
        foreach ($queries as $q) {
            $named = array_values(array_intersect(array_keys($places), $countries->placesIn((string) $q)['named']));
            if (count($named) === 1) { $places[$named[0]][] = $q; } else { $any[] = $q; }
        }
        $buckets = [...array_values($places), $any];
        $out = [];
        for ($i = 0; count($out) < count($queries); $i++) {
            foreach ($buckets as $b) { if (isset($b[$i])) { $out[] = $b[$i]; } }
        }
        return $out;
    }

    /**
     * The places a search location names one by one, as it writes them: each name of a list, and
     * each part of one written as a list ("US,UK", "France; Belgium"), that is one country. A
     * region ("Europe") stands for no one place, so its searches keep the plan's order.
     *
     * @param mixed $location the search's serp_location
     * @return array<string,string> ISO2 code => the place as the location writes it
     */
    public static function places(mixed $location): array
    {
        $countries = Countries::standard();
        $out = [];
        foreach (is_array($location) ? $location : [$location] as $l) {
            foreach (is_scalar($l) ? (preg_split('/[,;|\/]+/', (string) $l) ?: []) : [] as $part) {
                $part = trim($part);
                $codes = $part !== '' ? ($countries->resolve([$part]) ?? []) : [];
                if (count($codes) === 1) { $out[$codes[0]] ??= $part; }
            }
        }
        return $out;
    }

    /**
     * Searches for each place the location names that no search of the plan names (a request for
     * US and UK prices whose plan names only the US): the plan's first search that names no place,
     * with the place as the location writes it. The order they run in is interleave's.
     *
     * @param list<string> $queries
     * @return list<string> the searches to add
     */
    public static function missingPlaces(array $queries, mixed $location): array
    {
        $places = self::places($location);
        if (count($places) < 2) { return []; }
        $countries = Countries::standard();
        $named = [];
        $base = '';
        foreach ($queries as $q) {
            $in = $countries->placesIn((string) $q)['named'];
            foreach ($in as $c) { $named[$c] = true; }
            $plain = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/(?<!\S)-?site:\S+/i', '', (string) $q)));
            if ($base === '' && $in === [] && $plain !== '') { $base = $plain; }
        }
        if ($base === '') { return []; }
        $out = [];
        foreach ($places as $code => $written) {
            if (!isset($named[$code])) { $out[] = $base . ' ' . $written; }
        }
        return $out;
    }
}
