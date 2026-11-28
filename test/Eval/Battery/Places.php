<?php
namespace App\Test\Eval\Battery;

use App\Lib\Harvester\Entity\{CityNames, Countries, IdentityTokens};

/**
 * Whether a row's place (its address and place columns, read together) is the place a case requires: a country, a region (its
 * countries), a city, or a part of a city (a district, a quarter, a ward), each in any language the lexicons know.
 *
 * The lexicons are the app's (app/Config/countries.json, city_names.json, city_districts.json) and the battery's own additions
 * (battery.json place_names: names the app's lists lack, such as Espanya or 東京); a case may add the words that place a row
 * inside or outside its district, and the postcodes that do. A place named right after a street word ("Carrer de València",
 * "Rue d'Espagne") is a street, not a place.
 *
 * A verdict is in, out (with what the row names instead) or unknown (the row names too little: the city alone for a district,
 * a city with no country for a region). Unknown is never counted as outside.
 */
final class Places
{
    /** @var list<string> the countries the place is in (ISO2) */
    private array $countries = [];
    /** @var list<string> the city's names, folded */
    private array $cityNames = [];
    /** @var list<string> */
    private array $inside = [];
    /** @var list<string> */
    private array $outside = [];
    /** @var array<string, list<string>> extra country names: ISO2 => folded names */
    private array $extraCountries = [];
    /** @var list<list<string>> extra cities, each its folded names */
    private array $extraCities = [];

    /**
     * @param array<string, mixed> $spec the case's place: country, region, city, district, inside, outside, postcodes, postcode_pattern
     * @param array<string, mixed> $names battery.json place_names: countries (ISO2 => names), cities (lists of names)
     */
    public function __construct(private readonly array $spec, array $names = [])
    {
        foreach ((array) ($names['countries'] ?? []) as $code => $list) {
            $this->extraCountries[strtoupper((string) $code)] = array_values(array_map(static fn($n): string => Text::fold((string) $n), (array) $list));
        }
        foreach ((array) ($names['cities'] ?? []) as $list) {
            $this->extraCities[] = array_values(array_map(static fn($n): string => Text::fold((string) $n), (array) $list));
        }
        if (isset($spec['country'])) {
            $this->countries = [strtoupper((string) $spec['country'])];
        } elseif (isset($spec['region'])) {
            $this->countries = Countries::standard()->resolve((string) $spec['region']) ?? [];
        }
        if (isset($spec['city'])) {
            $city = (string) $spec['city'];
            $names = CityNames::standard()->cityOf($city) ?? [Text::fold($city)];
            foreach ($this->extraCities as $group) {
                if (array_intersect($group, $names) !== [] || in_array(Text::fold($city), $group, true)) { $names = array_merge($names, $group); }
            }
            $this->cityNames = array_values(array_unique(array_map(static fn(string $n): string => Text::fold($n), $names)));
            if (isset($spec['district'])) {
                $d = CityNames::standard()->districtOf($city . ' ' . (string) $spec['district']);
                $this->inside = array_map(static fn(string $n): string => Text::fold($n), [...(array) ($d['names'] ?? []), ...(array) ($d['inside'] ?? [])]);
                $this->outside = array_map(static fn(string $n): string => Text::fold($n), (array) ($d['others'] ?? []));
            }
        }
        $this->inside = array_values(array_unique([...$this->inside, ...array_map(static fn($n): string => Text::fold((string) $n), (array) ($spec['inside'] ?? []))]));
        $this->outside = array_values(array_unique([...$this->outside, ...array_map(static fn($n): string => Text::fold((string) $n), (array) ($spec['outside'] ?? []))]));
    }

    /** The case asks for a place at all. */
    public function asked(): bool
    {
        return $this->countries !== [] || $this->cityNames !== [];
    }

    /** The place's own words (its city's names, its district's, its country's), folded: never what tells two names apart. @return array<string, true> */
    public function ownWords(): array
    {
        $out = [];
        foreach ($this->cityNames as $n) {
            foreach (explode(' ', $n) as $w) { if ($w !== '') { $out[$w] = true; } }
        }
        // A district's or a quarter's one-word name ("medina", "shibuya"); the words of a longer one ("Sidi Ben Slimane") may be a name's own.
        foreach ($this->inside as $n) { if ($n !== '' && !str_contains($n, ' ')) { $out[$n] = true; } }
        foreach ($this->countries === [] || count($this->countries) > 3 ? [] : $this->countries as $code) {
            foreach ($this->extraCountries[$code] ?? [] as $n) { foreach (explode(' ', $n) as $w) { $out[$w] = true; } }
        }
        return $out;
    }

    /**
     * The verdict on one row's place text.
     *
     * @return array{verdict: 'in'|'out'|'unknown', why: string}
     */
    public function verdict(string $text): array
    {
        $t = Text::fold($text);
        if ($t === '') { return ['verdict' => 'unknown', 'why' => 'no place given']; }
        $named = $this->countriesIn($text, $t);
        if ($this->countries !== [] && $named !== [] && array_intersect($named, $this->countries) === []) {
            return ['verdict' => 'out', 'why' => 'in ' . implode(', ', $named) . ($this->spec['region'] ?? null ? ', not in ' . $this->spec['region'] : ', not ' . implode(', ', $this->countries))];
        }
        $district = isset($this->spec['district']);
        if ($district) {
            $pc = $this->postcode($text);
            if ($pc !== null) { return $pc; }
            foreach ($this->inside as $w) { if (Text::names($t, $w)) { return ['verdict' => 'in', 'why' => "names $w"]; } }
            foreach ($this->outside as $w) { if (Text::names($t, $w)) { return ['verdict' => 'out', 'why' => "names $w, outside the " . $this->spec['district']]; } }
        }
        if ($this->cityNames !== []) {
            $here = false;
            foreach ($this->cityNames as $n) { if (Text::names($t, $n)) { $here = true; break; } }
            if (!$here) {
                $others = $this->otherCities($text, $t);
                if ($others !== []) { return ['verdict' => 'out', 'why' => 'in ' . implode(', ', $others) . ', not ' . $this->spec['city']]; }
            }
            if ($district) { return ['verdict' => 'unknown', 'why' => $here ? 'the city alone, not its part' : 'no part of the city named']; }
            return $here ? ['verdict' => 'in', 'why' => 'names ' . $this->spec['city']] : ['verdict' => 'unknown', 'why' => 'no city named'];
        }
        if ($this->countries !== []) {
            return $named !== [] ? ['verdict' => 'in', 'why' => 'in ' . implode(', ', $named)] : ['verdict' => 'unknown', 'why' => 'no country named'];
        }
        return ['verdict' => 'unknown', 'why' => 'no place asked'];
    }

    /** A postcode the case reads its district by: in when it is one of the district's, out when it is another of the pattern's. */
    private function postcode(string $text): ?array
    {
        $pattern = (string) ($this->spec['postcode_pattern'] ?? '');
        if ($pattern === '' || preg_match_all('/' . str_replace('/', '\/', $pattern) . '/u', $text, $m) < 1) { return null; }
        $own = array_map('strval', (array) ($this->spec['postcodes'] ?? []));
        $found = array_values(array_unique($m[0]));
        if (array_intersect($found, $own) !== []) { return ['verdict' => 'in', 'why' => 'postcode ' . implode(', ', array_intersect($found, $own))]; }
        return ['verdict' => 'out', 'why' => 'postcode ' . implode(', ', $found) . ', not ' . implode(', ', $own)];
    }

    /** The countries a place text names (the app's names and the battery's), a name after a street word left out. @return list<string> */
    private function countriesIn(string $text, string $folded): array
    {
        $tokens = IdentityTokens::sequence($text);
        $out = [];
        foreach (Countries::standard()->inText($text) as $m) {
            if ($m['ambiguous'] || self::afterStreetWord($tokens, explode(' ', $m['name']))) { continue; }
            $out[] = $m['code'];
        }
        foreach ($this->extraCountries as $code => $names) {
            foreach ($names as $n) {
                if (Text::names($folded, $n) && !self::afterStreetWord(explode(' ', $folded), explode(' ', $n))) { $out[] = $code; break; }
            }
        }
        return array_values(array_unique($out));
    }

    /** The other listed cities a place text names (not the case's city), a name after a street word left out. @return list<string> */
    private function otherCities(string $text, string $folded): array
    {
        $words = explode(' ', $folded);
        $out = [];
        foreach (CityNames::standard()->citiesIn($text) as $first) {
            $f = Text::fold($first);
            if (in_array($f, $this->cityNames, true)) { continue; }
            $names = CityNames::standard()->cityOf($first) ?? [$f];
            $real = false;
            foreach ($names as $n) {
                $n = Text::fold($n);
                if (Text::names($folded, $n) && !self::afterStreetWord($words, explode(' ', $n))) { $real = true; break; }
            }
            if ($real) { $out[] = mb_convert_case($first, MB_CASE_TITLE); }
        }
        foreach ($this->extraCities as $group) {
            if (array_intersect($group, $this->cityNames) !== []) { continue; }
            foreach ($group as $n) {
                if (Text::names($folded, $n) && !self::afterStreetWord($words, explode(' ', $n))) { $out[] = $group[0]; break; }
            }
        }
        return array_values(array_unique($out));
    }

    /** Whether every time $phrase appears in $tokens, a street word comes right before it (small words skipped). @param list<string> $tokens @param list<string> $phrase */
    private static function afterStreetWord(array $tokens, array $phrase): bool
    {
        $n = count($phrase);
        $seen = false;
        for ($i = 0; $i + $n <= count($tokens); $i++) {
            if (array_slice($tokens, $i, $n) !== $phrase) { continue; }
            $seen = true;
            $j = $i - 1;
            while ($j >= 0 && in_array($tokens[$j], Text::STOPWORDS, true)) { $j--; }
            if ($j < 0 || !in_array(Text::fold($tokens[$j]), Text::STREET_WORDS, true)) { return false; }
        }
        return $seen;
    }
}
