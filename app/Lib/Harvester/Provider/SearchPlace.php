<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\Entity\Countries;

/**
 * The place a search is sent with (its `location` option: a country's code, a country, or a place on a map such as "Denver,
 * Colorado, United States": Discovery\SerpPlace), as a search API takes it: the country it is in, as a lower-case ISO code
 * (Serper's and SerpApi's gl, ScrapingBee's country_code, Firecrawl's country), and the place itself when it is finer than
 * a country (Serper's and SerpApi's location, Firecrawl's location). A place the vocabulary does not know has no country:
 * the place alone is sent where the API takes one; a group of countries ("Europe") is neither.
 */
final class SearchPlace
{
    private function __construct(public readonly ?string $country, public readonly ?string $place) {}

    /** The place of a search's options (none: no country, no place). @param array<string, mixed> $opts */
    public static function of(array $opts, ?Countries $countries = null): self
    {
        $location = is_scalar($opts['location'] ?? null) ? trim((string) $opts['location']) : '';
        if ($location === '') { return new self(null, null); }
        if (preg_match('/^[A-Za-z]{2}$/', $location) === 1) { return new self(strtolower($location), null); }
        $countries ??= Countries::standard();
        $named = $countries->named($location);
        if ($named !== null) { return new self(strtolower($named), null); }   // a country by its name: the country alone
        $codes = $countries->resolve($location) ?? [];
        // A group of countries ("Europe") is no place a search API finds on a map: neither is sent.
        if (count($codes) > 1) { return new self(null, null); }
        return new self(count($codes) === 1 ? strtolower($codes[0]) : null, $location);
    }
}
