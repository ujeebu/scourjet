<?php
namespace App\Lib\Harvester\Entity;

/**
 * The city a postal address names, as a city column holds it: "Alte Schönhauser Str. 50, 10119 Berlin, Deutschland" is
 * Berlin, "123 Main St, Springfield, IL 62701, United States" Springfield, "10 Downing St, London SW1A 2AA, United Kingdom"
 * London. A maps place gives its address only, so a search that asks for a city and not an address got none (battery run 1,
 * tea-shops-germany: City empty on all 40 kept rows) or the whole address in its city column (refugee-legal-aid-germany).
 *
 * The address's parts are its comma-separated ones: its last part when it is a country (Countries) goes, so do a region's
 * code with or without a postal code ("IL 62701", "ON M5V 2T6") and a part that is only a postal code; the city is the last
 * part left, its postal code (its words holding a digit, with the letters a Dutch one ends with: "1098 XH") out. A city part
 * a district follows ("10969 Berlin-Bezirk Friedrichshain-Kreuzberg", "München-Ludwigsvorstadt-Isarvorstadt") is the listed
 * city it starts with (CityNames). An address of one part (no street and city to tell apart), or whose city part is no
 * plain name (a digit left, more than four words), names no city here: null.
 */
final class AddressCity
{
    /** Most words a city's name has. */
    private const MAX_WORDS = 4;

    public static function of(string $address): ?string
    {
        $parts = array_values(array_filter(array_map(static fn(string $p): string => trim($p), explode(',', $address)), 'strlen'));
        if (count($parts) < 2) { return null; }
        if (Countries::standard()->named((string) end($parts)) !== null) { array_pop($parts); }
        while (count($parts) >= 2 && self::codeOrPostal((string) end($parts))) { array_pop($parts); }
        if (count($parts) < 2) { return null; }
        $city = (string) end($parts);
        // Its postal code out: a number at its start with a Dutch code's two letters, then any word holding a digit.
        $city = (string) preg_replace('/^\d[\d-]*\s+\p{Lu}{2}(?=\s)/u', '', $city);
        $words = array_values(array_filter(preg_split('/\s+/u', trim($city)) ?: [], static fn(string $w): bool => $w !== '' && preg_match('/\d/', $w) !== 1));
        $city = trim(implode(' ', $words), " \t-–");
        if ($city === '' || count($words) > self::MAX_WORDS || preg_match('/\p{L}/u', $city) !== 1) { return null; }
        // A district after the city's name: the listed city it starts with.
        if (str_contains($city, '-')) {
            $first = trim(explode('-', $city, 2)[0]);
            if ($first !== '' && CityNames::standard()->cityOf($first) !== null && CityNames::standard()->citiesIn($first) !== []) { return $first; }
        }
        return $city;
    }

    /** A part that is a region's code with or without a postal code ("IL 62701", "NY", "ON M5V 2T6"), or only a postal code ("01310-200"). */
    private static function codeOrPostal(string $part): bool
    {
        $p = trim($part);
        return preg_match('/^\p{Lu}{2,3}(\s+[\p{Lu}\d-]{2,10}){0,2}$/u', $p) === 1 && (preg_match('/\d/', $p) === 1 || mb_strlen($p) <= 3)
            || preg_match('/^[\d\s-]{3,12}$/', $p) === 1;
    }
}
