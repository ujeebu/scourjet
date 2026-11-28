<?php
namespace App\Lib\Harvester\Entity;

/**
 * A place that is a group of countries, and the languages of countries (app/Config/country_languages.json, its countries
 * built from ICU's territory data by bin/build-country-languages.php; its groups and words edited by hand). No country is
 * named in code.
 *
 * A place is a group when it stands for two countries or more (members()): a region or union countries.json holds ("European
 * Union", "Europe", "EU"), a list of countries ("France, Germany"), a group of the data's own ("the Nordics", "DACH"), each
 * also with the words around a group's name dropped ("EU countries", "across the Nordics"). A place that names one country,
 * a city, or nothing known is no group: null. A place may also be no place at all ("worldwide": noPlace()).
 *
 * A group's languages are its countries' main languages (official or de facto official) ranked by the people who write
 * them (a country's population times the language's share there), the most first (languages()). A group's country for a
 * language is the member where most people write it (countryFor()); a language's home is that country among all
 * countries (homeOf()).
 */
final class CountryGroups
{
    /**
     * The parked change that reads a group's place in its countries' languages and searches it in its countries (app/Config/
     * parked.json): the setup's languages, the source plan's prompt and check, the SERP's place, the dates read.
     */
    public const SWITCH = 'multi_country_reading';

    /** Most languages a group's sources are read in, the request's own among them (Service\ConfigDatasetSynthesizer). */
    public const MAX_LANGUAGES = 8;

    /** Least share of a group's people who write a language for it to be one of the group's (languages()). */
    public const MIN_SHARE = 0.01;

    private static ?self $standard = null;

    /** @var array<string, array{population: int, languages: array<string, float>}> ISO2 => its population and main languages */
    private array $countries = [];
    /** @var array<string, list<string>> folded group name => its members (ISO2) */
    private array $groups = [];
    /** @var array<string, true> folded words dropped before a group's name */
    private array $before = [];
    /** @var list<list<string>> folded phrases dropped after a group's name, as token lists, the longest first */
    private array $after = [];
    /** @var array<string, true> folded phrases of a place that is no place */
    private array $noPlace = [];

    /** @param array<string, mixed> $data the decoded country_languages.json */
    public function __construct(array $data, private readonly Countries $vocabulary)
    {
        foreach ((array) ($data['countries'] ?? []) as $code => $c) {
            $langs = [];
            foreach ((array) ($c['languages'] ?? []) as $l => $share) {
                if (is_string($l) && $l !== '' && is_numeric($share)) { $langs[strtolower($l)] = (float) $share; }
            }
            arsort($langs);
            $this->countries[strtoupper((string) $code)] = ['population' => (int) ($c['population'] ?? 0), 'languages' => $langs];
        }
        foreach ((array) ($data['groups'] ?? []) as $g) {
            $members = array_values(array_unique(array_map(static fn($m): string => strtoupper((string) $m), (array) ($g['countries'] ?? []))));
            foreach ((array) ($g['names'] ?? []) as $n) {
                $f = self::fold((string) $n);
                if ($f !== '' && $members !== []) { $this->groups[$f] = $members; }
            }
        }
        foreach ((array) ($data['group_words']['before'] ?? []) as $w) {
            foreach (IdentityTokens::sequence((string) $w) as $t) { $this->before[$t] = true; }
        }
        foreach ((array) ($data['group_words']['after'] ?? []) as $w) {
            $t = IdentityTokens::sequence((string) $w);
            if ($t !== []) { $this->after[] = $t; }
        }
        usort($this->after, static fn(array $a, array $b): int => count($b) <=> count($a));
        foreach ((array) ($data['no_place'] ?? []) as $w) {
            $f = self::fold((string) $w);
            if ($f !== '') { $this->noPlace[$f] = true; }
        }
    }

    /** The groups and languages in app/Config/country_languages.json, with the country vocabulary of countries.json (read once). */
    public static function standard(): self
    {
        if (self::$standard === null) {
            $data = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/country_languages.json'), true);
            self::$standard = new self(is_array($data) ? $data : [], Countries::standard());
        }
        return self::$standard;
    }

    /**
     * The countries a place stands for when it is a group of two or more, the most populous first; null when it is one
     * country, a city, nothing known, or no place at all. A list of places is one place: their countries together (a part
     * that names nothing known makes the whole unknown, as Countries::resolve).
     *
     * @return ?list<string> ISO2 codes
     */
    public function members(mixed $place): ?array
    {
        $out = [];
        foreach ((array) $place as $item) {
            if (!is_scalar($item) || trim((string) $item) === '') { continue; }
            $codes = $this->itemCodes((string) $item);
            if ($codes === null) { return null; }
            array_push($out, ...$codes);
        }
        $out = array_values(array_unique($out));
        return count($out) >= 2 ? $this->byPopulation($out) : null;
    }

    /** True when the place is no place at all ("worldwide", "global"): every part of it is. */
    public function noPlace(mixed $place): bool
    {
        $seen = false;
        foreach ((array) $place as $item) {
            if (!is_scalar($item) || trim((string) $item) === '') { continue; }
            if (!isset($this->noPlace[self::fold((string) $item)])) { return false; }
            $seen = true;
        }
        return $seen;
    }

    /** A country's main languages (primary codes), the most written first, those at least $minShare of its people write. @return list<string> */
    public function languagesOf(string $code, float $minShare = 0.0): array
    {
        $langs = array_filter($this->countries[strtoupper(trim($code))]['languages'] ?? [], static fn(float $s): bool => $s >= $minShare);
        return array_map('strval', array_keys($langs));
    }

    /** A country's population (0 when the data has none). */
    public function population(string $code): int
    {
        return $this->countries[strtoupper(trim($code))]['population'] ?? 0;
    }

    /**
     * The main languages of a group's countries, ranked by the people who write them there, the most first, at most $max.
     *
     * @param list<string> $codes ISO2
     * @return list<string> primary language codes
     */
    public function languages(array $codes, int $max = self::MAX_LANGUAGES): array
    {
        $speakers = $this->speakers($codes);
        $people = 0;
        foreach (array_unique(array_map(static fn($c): string => strtoupper((string) $c), $codes)) as $code) { $people += $this->population($code); }
        // A language a small share of the group's people write (a regional one) is not one its sources are read in.
        $speakers = array_filter($speakers, static fn(float $n): bool => $people > 0 && $n >= self::MIN_SHARE * $people);
        arsort($speakers);
        return array_slice(array_map('strval', array_keys($speakers)), 0, max(0, $max));
    }

    /** The member where the most people write $language as a main language; null when none does. @param list<string> $codes */
    public function countryFor(array $codes, string $language): ?string
    {
        $language = self::primary($language);
        $best = null;
        $most = 0.0;
        foreach ($codes as $code) {
            $code = strtoupper((string) $code);
            $n = $this->population($code) * ($this->countries[$code]['languages'][$language] ?? 0.0);
            if ($n > $most) { [$best, $most] = [$code, $n]; }
        }
        return $best;
    }

    /** The country where the most people write $language as a main language, among all countries; null when none. */
    public function homeOf(string $language): ?string
    {
        return $this->countryFor(array_keys($this->countries), $language);
    }

    /** @param list<string> $codes @return list<string> the codes, the most populous first (then by code) */
    public function byPopulation(array $codes): array
    {
        $codes = array_values(array_unique(array_map(static fn($c): string => strtoupper((string) $c), $codes)));
        usort($codes, fn(string $a, string $b): int => [$this->population($b), $a] <=> [$this->population($a), $b]);
        return $codes;
    }

    /**
     * The languages a search's sources are written in, when its place is a group of countries: the request's own first,
     * then the group's languages, the most written first, at most $max in all; null when its place is no group.
     *
     * @param array<string, mixed> $sources a search's sources (serp_location or location, request_language, languages)
     * @return ?list<string>
     */
    public function sourceLanguages(array $sources, int $max = self::MAX_LANGUAGES): ?array
    {
        $members = $this->members($sources['serp_location'] ?? $sources['location'] ?? null);
        if ($members === null) { return null; }
        $own = [];
        foreach ([$sources['request_language'] ?? null, ...(array) ($sources['languages'] ?? [])] as $l) {
            if (is_scalar($l) && ($p = self::primary((string) $l)) !== '') { $own[] = $p; }
        }
        $first = $own === [] ? [] : [$own[0]];
        return array_slice(array_values(array_unique([...$first, ...$this->languages($members, $max)])), 0, $max);
    }

    /** @param list<string> $codes @return array<string, float> primary language => the people who write it in the group */
    private function speakers(array $codes): array
    {
        $out = [];
        foreach (array_unique(array_map(static fn($c): string => strtoupper((string) $c), $codes)) as $code) {
            $pop = $this->population($code);
            foreach ($this->countries[$code]['languages'] ?? [] as $l => $share) {
                $out[(string) $l] = ($out[(string) $l] ?? 0.0) + $pop * $share;
            }
        }
        return $out;
    }

    /** @return ?list<string> the countries one place item names: as countries.json reads it, else with a group's words dropped, else a group of the data's own */
    private function itemCodes(string $item): ?array
    {
        $codes = $this->vocabulary->resolve([$item]);
        if ($codes !== null && $codes !== []) { return $codes; }
        $tokens = IdentityTokens::sequence($item);
        $own = $this->groups[implode(' ', $tokens)] ?? null;
        if ($own !== null) { return $own; }
        $bare = $this->bare($tokens);
        if ($bare === [] || $bare === $tokens) { return null; }
        $name = implode(' ', $bare);
        $codes = $this->vocabulary->resolve([$name]);
        return $codes !== null && $codes !== [] ? $codes : ($this->groups[$name] ?? null);
    }

    /** @param list<string> $tokens @return list<string> the tokens without the words before and after a group's name */
    private function bare(array $tokens): array
    {
        while ($tokens !== [] && isset($this->before[$tokens[0]])) { array_shift($tokens); }
        foreach ($this->after as $phrase) {
            $n = count($phrase);
            if (count($tokens) > $n && array_slice($tokens, -$n) === $phrase) { $tokens = array_slice($tokens, 0, -$n); break; }
        }
        return $tokens;
    }

    private static function fold(string $text): string
    {
        return implode(' ', IdentityTokens::sequence($text));
    }

    private static function primary(string $code): string
    {
        $p = strtolower(trim((string) preg_split('/[-_]/', trim($code))[0]));
        return preg_match('/^[a-z]{2,3}$/', $p) === 1 ? $p : '';
    }
}
