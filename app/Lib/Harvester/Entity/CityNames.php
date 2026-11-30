<?php
namespace App\Lib\Harvester\Entity;

/**
 * The cities an item's place qualifier may name (app/Config/city_names.json): each city with the other names pages and maps
 * write it by (Lisbon, Lisboa; Munich, München), folded (IdentityTokens::fold: lowercase, no accents). Data only: a city
 * not listed is never guessed.
 *
 * A qualifier value is a city (cityOf) when it is one city of the list, or when the search's own location names it ("Lisbon"
 * of "Lisbon, Portugal"): its names are then the value and, listed, the city's other names. Text names a city when a name
 * is one of its folded runs of words, whole ("berlin" in "10405 berlin bezirk pankow", never in "berliner strasse").
 */
final class CityNames
{
    /** @var ?self the list as shipped, read once */
    private static ?self $standard = null;

    /**
     * @param array<string, list<string>> $cities a city's first name, folded => its names, folded (the first one included)
     * @param array<string, list<array{names: list<string>, inside: list<string>}>> $districts a city's first name, folded =>
     *        its parts (app/Config/city_districts.json), each its names and the quarters inside it, folded
     */
    private function __construct(private readonly array $cities, private readonly array $districts = []) {}

    public static function standard(): self
    {
        if (self::$standard === null) {
            $data = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/city_names.json'), true);
            $parts = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/city_districts.json'), true);
            self::$standard = self::of(is_array($data['cities'] ?? null) ? $data['cities'] : [], is_array($parts['districts'] ?? null) ? $parts['districts'] : []);
        }
        return self::$standard;
    }

    /**
     * @param list<list<string>> $cities each city's names, its first the one it is known by
     * @param array<string, list<array{names?: list<string>, inside?: list<string>}>> $districts a city's name => its parts
     */
    public static function of(array $cities, array $districts = []): self
    {
        $out = [];
        foreach ($cities as $names) {
            $folded = array_values(array_unique(array_filter(array_map(static fn($n): string => self::fold((string) $n), (array) $names), 'strlen')));
            if ($folded !== []) { $out[$folded[0]] = $folded; }
        }
        $fold = static fn(array $names): array => array_values(array_unique(array_filter(array_map(static fn($n): string => self::fold((string) $n), $names), 'strlen')));
        $parts = [];
        foreach ($districts as $city => $list) {
            $first = null;
            foreach ($out as $f => $names) { if (in_array(self::fold((string) $city), $names, true)) { $first = $f; break; } }
            if ($first === null) { continue; }
            foreach ((array) $list as $d) {
                $names = $fold((array) ($d['names'] ?? []));
                if ($names !== []) { $parts[$first][] = ['names' => $names, 'inside' => $fold((array) ($d['inside'] ?? []))]; }
            }
        }
        return new self($out, $parts);
    }

    /**
     * The part of a city a qualifier value names, finer than the city ("Marrakech Medina", "Berlin Kreuzberg"; "Medina" alone
     * when the search's location, $serpLocation, names a city that lists it): the value names a listed city and more words
     * that are no country, or the search's city lists the value as one of its parts (app/Config/city_districts.json). Its
     * names and the quarters inside it, folded, and the names of the city's other listed parts; null for anything else (the
     * city alone, a country, a value with a digit).
     *
     * @return ?array{city: list<string>, names: list<string>, inside: list<string>, others: list<string>}
     */
    public function districtOf(string $value, mixed $serpLocation = null): ?array
    {
        $v = self::fold($value);
        if ($v === '' || preg_match('/\d/', $v) === 1 || count(explode(' ', $v)) > 6) { return null; }
        $city = null;
        $rest = $v;
        foreach ($this->cities as $first => $names) {
            foreach ($names as $n) {
                if (!self::names($v, $n)) { continue; }
                $city = $first;
                $rest = trim((string) preg_replace('/\s+/u', ' ', str_replace(' ' . $n . ' ', ' ', ' ' . $v . ' ')));
                break 2;
            }
        }
        $named = $city !== null;
        if ($city === null) {
            foreach ((array) $serpLocation as $loc) {
                $in = is_scalar($loc) ? $this->citiesIn((string) $loc) : [];
                if ($in !== []) { $city = $in[0]; break; }
            }
        }
        // The words that join a part's name to its city's ("the medina of Marrakech", "Marrakech's medina") name nothing.
        $rest = trim((string) preg_replace('/^(?:(?:the|of|in|de|du|des|la|le|el|al|s)\s+)+|(?:\s+(?:the|of|in|de|du|des|la|le|el|al|s))+$/u', '', $rest));
        if ($city === null || $rest === '' || Countries::standard()->resolve($rest) !== null) { return null; }
        $parts = $this->districts[$city] ?? [];
        $others = static fn(array $except): array => array_values(array_unique(array_merge(...array_map(
            static fn(array $d): array => [...$d['names'], ...$d['inside']], array_values(array_filter($parts, static fn(array $d): bool => $d !== $except))) ?: [[]])));
        foreach ($parts as $d) {
            if (in_array($rest, $d['names'], true) || in_array($rest, $d['inside'], true)) {
                return ['city' => $this->cities[$city], 'names' => $d['names'], 'inside' => $d['inside'], 'others' => $others($d)];
            }
        }
        // A listed part named with other words around it ("inside the Marrakech medina": "inside the medina") is that part, the
        // longest of its names the words write: never a part of its own whose others would hold the very part it names.
        $best = null;
        $longest = 0;
        foreach ($parts as $d) {
            foreach ([...$d['names'], ...$d['inside']] as $n) {
                if (mb_strlen($n) > $longest && self::names($rest, $n)) { [$best, $longest] = [$d, mb_strlen($n)]; }
            }
        }
        if ($best !== null) {
            return ['city' => $this->cities[$city], 'names' => $best['names'], 'inside' => $best['inside'], 'others' => $others($best)];
        }
        // A part not listed: the words the value gives it, only when the value names its city too.
        return $named ? ['city' => $this->cities[$city], 'names' => [$rest], 'inside' => [], 'others' => $others([])] : null;
    }

    /**
     * The names of the city a qualifier value names, folded, its value first; null when the value is no city this list or the
     * search's location ($serpLocation) vouches for: a value with a digit, more than four words, or named by neither. A value
     * that names its region after the city ("Denver, Colorado") names the city before the comma too: an address that says
     * "Denver, CO" is in it.
     *
     * @return ?list<string>
     */
    public function cityOf(string $value, mixed $serpLocation = null): ?array
    {
        $v = self::fold($value);
        if ($v === '' || preg_match('/\d/', $v) === 1 || count(explode(' ', $v)) > 4) { return null; }
        $head = str_contains($value, ',') ? self::fold(explode(',', $value, 2)[0]) : $v;
        $listed = $this->namesOf($v) ?? ($head !== $v && $head !== '' ? $this->namesOf($head) : null);
        if ($listed !== null) { return array_values(array_unique([$v, $head, ...$listed])); }
        foreach ((array) $serpLocation as $loc) {
            if (is_scalar($loc) && self::names(self::fold((string) $loc), $v)) { return array_values(array_unique([$v, $head])); }
        }
        return null;
    }

    /** The first name of each listed city $text names, folded. @return list<string> */
    public function citiesIn(string $text): array
    {
        $t = self::fold($text);
        if ($t === '') { return []; }
        $out = [];
        foreach ($this->cities as $first => $names) {
            foreach ($names as $n) {
                if (self::names($t, $n)) { $out[] = $first; break; }
            }
        }
        return $out;
    }

    /** Every listed city's names, folded, each with the city's first name: "lisboa" => "lisbon". @return array<string, string> */
    public function nameForms(): array
    {
        $out = [];
        foreach ($this->cities as $first => $names) {
            foreach ($names as $n) { $out[$n] ??= (string) $first; }
        }
        return $out;
    }

    /** Whether folded text $text holds folded name $name as a whole run of its words. */
    public static function names(string $text, string $name): bool
    {
        return $name !== '' && str_contains(' ' . $text . ' ', ' ' . $name . ' ');
    }

    /** $text folded as names are compared: IdentityTokens::fold, its words single-spaced. */
    public static function fold(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', IdentityTokens::fold($text)));
    }

    /** @return ?list<string> the names of the listed city one of whose names is $folded */
    private function namesOf(string $folded): ?array
    {
        foreach ($this->cities as $names) {
            if (in_array($folded, $names, true)) { return $names; }
        }
        return null;
    }
}
