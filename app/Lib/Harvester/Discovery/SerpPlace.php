<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\Entity\CountryGroups;
use App\Lib\Harvester\Parked;

/**
 * The place a web search is sent with (its `location`), as the SERP provider can search in it. The provider searches in
 * one country or a place it can find on a map ("Berlin, Germany"); a group of countries ("European Union", "the Nordics")
 * or no place at all ("worldwide") is none it can find, and it answers such a search from its default country (the
 * operator's search 52a7da2e03f4deb1: IT tenders in EU countries, answered with US federal procurement sites). So such a
 * place is never sent as it is (parked: multi_country_reading):
 * - a group of countries: the member where the most people write the search's language (en: the group's English-speaking
 *   member), else the group's most populous member;
 * - no place: the country where the most people write the search's language; none known, no place is sent.
 * One country, a city, or a place the data does not know is sent as it is. Data only (Entity\CountryGroups).
 */
final class SerpPlace
{
    /**
     * The search's options with a place the provider can search in (the switch on; off, as they are).
     *
     * @param array<string, mixed> $opts a search's options (location, lang, ...)
     * @return array<string, mixed>
     */
    public static function settled(array $opts): array
    {
        return Parked::on(CountryGroups::SWITCH) ? self::settle($opts) : $opts;
    }

    /** @param array<string, mixed> $opts @return array<string, mixed> settled(), the switch aside */
    public static function settle(array $opts): array
    {
        $place = $opts['location'] ?? null;
        if (!is_scalar($place) || trim((string) $place) === '') { return $opts; }
        $groups = CountryGroups::standard();
        $lang = is_scalar($opts['lang'] ?? null) ? trim((string) $opts['lang']) : '';
        if ($groups->noPlace((string) $place)) {
            $home = $lang !== '' ? $groups->homeOf($lang) : null;
            if ($home !== null) { $opts['location'] = $home; } else { unset($opts['location']); }
            return $opts;
        }
        $members = $groups->members((string) $place);
        if ($members === null) { return $opts; }
        $opts['location'] = ($lang !== '' ? $groups->countryFor($members, $lang) : null) ?? $members[0];
        return $opts;
    }

    /**
     * What a pass says once when its search's place is no place the provider can search in (the switch on): where its web
     * searches run instead. '' when its place is one, or the switch is off.
     *
     * @param array<string, mixed> $serpOpts the search's options (location, or locations, and lang)
     */
    public static function notice(array $serpOpts): string
    {
        if (!Parked::on(CountryGroups::SWITCH)) { return ''; }
        $groups = CountryGroups::standard();
        $lang = is_scalar($serpOpts['lang'] ?? null) ? trim((string) $serpOpts['lang']) : '';
        $lines = [];
        foreach ([...(array) ($serpOpts['location'] ?? []), ...(array) ($serpOpts['locations'] ?? [])] as $place) {
            if (!is_scalar($place) || trim((string) $place) === '') { continue; }
            $place = trim((string) $place);
            if ($groups->noPlace($place)) {
                $home = $lang !== '' ? $groups->homeOf($lang) : null;
                $lines[] = '"' . $place . '" is no place a web search can be made in: each runs in the country that writes its language most'
                    . ($home !== null ? " ($lang: $home)" : '') . '.';
                continue;
            }
            $members = $groups->members($place);
            if ($members === null) { continue; }
            $own = $lang !== '' ? $groups->countryFor($members, $lang) : null;
            $lines[] = '"' . $place . '" is a group of ' . count($members) . ' countries, no place a web search can be made in: each runs in its country '
                . 'that writes the search\'s language most, else in its most populous (' . $members[0] . ')' . ($own !== null ? "; in $lang: $own" : '') . '.';
        }
        return implode(' ', $lines);
    }
}
