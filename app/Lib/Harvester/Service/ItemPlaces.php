<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Entity\{CityNames, Countries, LocationRelevance, SchemaFields};
use App\Lib\Harvester\Read\DerivedValues;

/**
 * The qualifiers of the item a request names that are places (Entity\ItemQualifiers: a value that is wholly countries or
 * regions, Countries::resolve: "Europe", "Germany"), checked as places at the pass end's item cut (RelevanceCuts::applyItem),
 * never by their words. A drafter may name the item of a class request by a place ("tech conferences in Europe": {region:
 * Europe}); its column then holds whatever a page calls the region: a city (Oslo), a part of a country (Flanders), or a
 * listing's category ("Developer & Engineering"). Compared by words, those nine right conferences of the 2026-11-24
 * re-canary were cut as "a different item".
 *
 * A row's place qualifier is:
 * - when the column's value is itself wholly places: in the place when they all are inside it (a country of the region,
 *   the region itself), another item when none is and the value is the row's own (as for any qualifier), else unknown;
 * - otherwise (a city, a part of a country, a category, nothing): the row's own evidence of its place decides
 *   (LocationRelevance with the qualifier's place: its country column, phones, address, site, pages): in, out (another
 *   item), or unknown (flagged for its own page, never cut). A value that is no place never cuts by itself.
 * When the search has a location check of its own at least as strict (LocationRelevance::forSearch: its location, the
 * places its request names as where to look), that check decides the row's place, with its own reason ("outside
 * Europe"): the item cut only cuts a value that names another place.
 *
 * A qualifier whose value is a city (Entity\CityNames::cityOf: a city of app/Config/city_names.json, or one the search's
 * own location names, "Lisbon" of "Lisbon, Portugal"), in a column of places or named by the search's location, is a
 * place too. A drafter names the item of "Coworking spaces in Lisbon" {location: Lisbon}; compared by words, the Maps rows
 * whose location column held a coordinate (52.543846 for Berlin) were cut as "a different item" (production, 2026-11-24:
 * 44 Lisbon rows, 32 Berlin rows). A row's city qualifier is:
 * - in the city when its address or a column of places (city, location, area...), or the address its source gave (a maps
 *   place's), names one of the city's names ("Lisboa" for Lisbon);
 * - in another city when none does and its own address or column of places names another listed city past the street
 *   (an address's first part is its street: "Rua de Lisboa 12, Porto" is in Porto): cut with the location's reason
 *   ("outside Lisbon");
 * - else unknown: flagged for its own page, never cut. A number (a coordinate) says nothing of a city.
 *
 * A qualifier finer than a city (a district, a medina, a quarter: Entity\CityNames::districtOf, "Marrakech Medina") is a
 * place too, checked on the places a row names, never by its words: in it when they name it or a quarter inside it
 * (app/Config/city_districts.json: "Médina", "Riad Zitoun Jdid"); outside it (cut, "outside Marrakech Medina") only when they
 * name another part of the city listed there ("Palmeraie") or another listed city; a row that names the city alone
 * ("Marrakech, Morocco") is unknown, flagged, never cut. Compared by words, 19 Marrakech hotels a guide places "Marrakech,
 * Morocco" were cut as "a different item" (production, 2026-11-24, a31d18150ee41c00), most in the medina by their address.
 */
final class ItemPlaces
{
    /**
     * @param array<string, list<string>> $places qualifier column => its place's countries (ISO2)
     * @param array<string, ?LocationRelevance> $checks qualifier column => its place's check; null when the search's own covers it
     * @param \Closure(DatasetRow, string, string): bool $sourced whether a value of a field is the row's own (no doubting flag)
     */
    private function __construct(
        private readonly array $places,
        private readonly array $checks,
        private readonly Countries $countries,
        private readonly \Closure $sourced,
        /** @var array<string, array{value: string, names: list<string>}> qualifier column => its city as asked and its names, folded */
        private readonly array $cities = [],
        /** @var array<string, string> the schema's columns of places => 'address' or 'place' (DerivedValues::placeColumn) */
        private readonly array $placeColumns = [],
        private readonly ?CityNames $cityNames = null,
        /** Whether a row's evidence decides what its named places do not (false: ItemPlaces::named, unknown instead). */
        private readonly bool $evidence = true,
        /** @var array<string, array{value: string, city: list<string>, names: list<string>, inside: list<string>, others: list<string>}> qualifier column => its part of a city (CityNames::districtOf) */
        private readonly array $districts = [],
    ) {}

    /**
     * The item's place qualifiers for $ds's rows $rows (for the numbers several rows share) and its saved pages.
     *
     * @param array{name: string, qualifiers: array<string,string>} $item
     * @param list<DatasetRow> $rows
     * @param ?callable(string): ?string $page
     * @param ?\Closure(DatasetRow, string, string): bool $sourced
     */
    public static function of(array $item, Dataset $ds, array $rows, ?callable $page, ?\Closure $sourced = null, ?Countries $countries = null, ?CityNames $cityNames = null): self
    {
        return self::build($item, $ds->schema, $ds->sources, $ds->objective, $rows, $page, $sourced, $countries, $cityNames, true);
    }

    /**
     * The item's place qualifiers decided only by the places a row names (its place column's value, its addresses), never by
     * its other evidence (its phones, its site's domain, saved pages): a pass's own check of the rows it reads (ItemMatch::
     * forPass), with no other row to tell a site's shared number from the entity's. What only that evidence would decide is
     * unknown here.
     *
     * @param array{name: string, qualifiers: array<string,string>} $item
     * @param array<int, mixed> $schema
     * @param array<string, mixed> $sources
     */
    public static function named(array $item, array $schema, array $sources, ?\Closure $sourced = null, ?Countries $countries = null, ?CityNames $cityNames = null): self
    {
        return self::build($item, $schema, $sources, '', [], null, $sourced, $countries, $cityNames, false);
    }

    /**
     * @param array{name: string, qualifiers: array<string,string>} $item
     * @param array<int, mixed> $schema
     * @param array<string, mixed> $sources
     * @param list<DatasetRow> $rows
     * @param ?callable(string): ?string $page
     * @param bool $evidence a row's evidence decides what its named places do not (LocationRelevance); false: unknown
     */
    private static function build(array $item, array $schema, array $sources, string $objective, array $rows, ?callable $page, ?\Closure $sourced,
        ?Countries $countries, ?CityNames $cityNames, bool $evidence): self
    {
        $countries ??= Countries::standard();
        $cityNames ??= CityNames::standard();
        $places = [];
        $cities = [];
        $districts = [];
        $placeColumns = [];
        foreach (SchemaFields::types($schema) as $f => $type) {
            $kind = DerivedValues::placeColumn((string) $f, (string) $type);
            if ($kind !== '') { $placeColumns[(string) $f] = $kind; }
        }
        $serp = $sources['serp_location'] ?? null;
        foreach ($item['qualifiers'] as $col => $wanted) {
            $codes = $countries->resolve($wanted);
            if ($codes !== null && $codes !== []) { $places[(string) $col] = $codes; continue; }
            // A city: in a column of places, or one the search's own location names (whatever its column is called).
            $names = $cityNames->cityOf((string) $wanted, $serp);
            if ($names !== null && (isset($placeColumns[(string) $col]) || self::serpNames($serp, $names))) {
                $cities[(string) $col] = ['value' => trim((string) $wanted), 'names' => $names];
                continue;
            }
            // A part of a city, finer than it ("Marrakech Medina"): in a column of places, or of a city the search's location names.
            $part = $cityNames->districtOf((string) $wanted, $serp);
            if ($part !== null && (isset($placeColumns[(string) $col]) || self::serpNames($serp, $part['city']))) {
                $districts[(string) $col] = ['value' => trim((string) $wanted)] + $part;
            }
        }
        $checks = [];
        if ($evidence) {
            $own = $places === [] ? null : LocationRelevance::forSearch(LocationRelevance::rowsPlace($sources, $countries), $objective, $schema, $rows, $page, $countries);
            foreach ($places as $col => $codes) {
                // The search's own location check is at least as strict (all its countries are in the place): it decides the place.
                $checks[$col] = $own !== null && $own->targets() !== [] && array_diff($own->targets(), $codes) === []
                    ? null : LocationRelevance::forSearch($item['qualifiers'][$col], '', $schema, $rows, $page, $countries);
            }
        }
        return new self($places, $checks, $countries, $sourced ?? static fn(DatasetRow $r, string $f, string $v): bool => true,
            $cities, $placeColumns, $cityNames, $evidence, $districts);
    }

    /** Whether the search's location ($serp) names one of a city's names. @param list<string> $names */
    private static function serpNames(mixed $serp, array $names): bool
    {
        foreach ((array) $serp as $loc) {
            if (!is_scalar($loc)) { continue; }
            foreach ($names as $n) { if (CityNames::names(CityNames::fold((string) $loc), $n)) { return true; } }
        }
        return false;
    }

    /** Whether the item's qualifier $col is a place (a country, a region, a city, a part of a city). */
    public function isPlace(string $col): bool
    {
        return isset($this->places[$col]) || isset($this->cities[$col]) || isset($this->districts[$col]);
    }

    /**
     * Row $row's place qualifier $col: differs false (in the place, or the search's own location check decides it), true
     * (another place: the row is another item), null (unknown: flagged for its own page); the value it shows, and the
     * country the row's evidence places it in when that decided it.
     *
     * A city qualifier (cityCheck) says the reason of its cut too: the location's ("outside Lisbon").
     *
     * @return array{differs: ?bool, value: string, place: ?string, reason?: string}
     */
    public function check(DatasetRow $row, string $col): array
    {
        if (isset($this->cities[$col])) { return $this->cityCheck($row, $col); }
        if (isset($this->districts[$col])) { return $this->districtCheck($row, $col); }
        $codes = $this->places[$col] ?? [];
        $v = is_scalar($row->fields[$col] ?? null) ? trim((string) $row->fields[$col]) : '';
        $named = $v !== '' ? $this->countries->resolve($v) : null;
        if ($named !== null && $named !== []) {
            if (array_diff($named, $codes) === []) { return ['differs' => false, 'value' => $v, 'place' => null]; }
            // Two letters alone ("IL", "GA", "MA": a job board's state as often as a country's code) name no place for sure:
            // never another place by themselves (the row's other evidence may still tell).
            if (array_intersect($named, $codes) === [] && preg_match('/^[A-Za-z]{2}$/', $v) !== 1) {
                return ['differs' => ($this->sourced)($row, $col, $v) ? true : null, 'value' => $v, 'place' => null];
            }
        }
        if (!$this->evidence) { return ['differs' => null, 'value' => $v, 'place' => null]; }   // only its evidence could tell
        $check = $this->checks[$col] ?? null;
        if ($check === null) { return ['differs' => false, 'value' => $v, 'place' => null]; }   // the search's own location check's
        $c = $check->classify($row);
        return match ($c['class']) {
            LocationRelevance::IN => ['differs' => false, 'value' => $v, 'place' => null],
            LocationRelevance::OUT => ['differs' => true, 'value' => $v, 'place' => $c['country']],
            default => ['differs' => null, 'value' => $v, 'place' => null],
        };
    }

    /**
     * Row $row's city qualifier $col (see the class comment): in when its places name the city, another city when its own
     * places name only another listed city past their street, else unknown. A number names no place.
     *
     * @return array{differs: ?bool, value: string, place: ?string, reason?: string}
     */
    private function cityCheck(DatasetRow $row, string $col): array
    {
        $city = $this->cities[$col];
        $v = is_scalar($row->fields[$col] ?? null) ? trim((string) $row->fields[$col]) : '';
        $other = null;
        foreach ($this->placeTexts($row, $col) as [$text, $own, $street]) {
            // Past its street: an address's first part names its street ("Rua de Lisboa 12"), never where it is. An address
            // of one part is read whole for the city (a street named after it places nothing elsewhere: never a cut).
            $parts = array_map('trim', explode(',', $text));
            $past = $street && count($parts) > 1 ? implode(', ', array_slice($parts, 1)) : $text;
            $folded = CityNames::fold($past);
            foreach ($city['names'] as $n) {
                if (CityNames::names($folded, $n)) { return ['differs' => false, 'value' => $v, 'place' => null]; }
            }
            if ($other !== null || !$own || $this->cityNames === null || ($street && count($parts) < 2)) { continue; }
            $found = array_values(array_diff($this->cityNames->citiesIn($past), $city['names']));
            if ($found !== []) { $other = ['value' => $text, 'place' => $found[0]]; }
        }
        if ($other !== null) {
            return ['differs' => true, 'value' => $other['value'], 'place' => $other['place'], 'reason' => 'outside ' . $city['value']];
        }
        return ['differs' => null, 'value' => $v, 'place' => null];
    }

    /**
     * Row $row's qualifier $col that is a part of a city ("Marrakech Medina", see the class comment): in when its places name
     * the part or a quarter inside it ("Médina", "Riad Zitoun Jdid"); outside it when none does and its own places name
     * another part of the city listed (app/Config/city_districts.json: "Palmeraie") or another listed city past their street;
     * else unknown (the city alone, "Marrakech, Morocco": flagged for its own page, never cut).
     *
     * @return array{differs: ?bool, value: string, place: ?string, reason?: string}
     */
    private function districtCheck(DatasetRow $row, string $col): array
    {
        $part = $this->districts[$col];
        $v = is_scalar($row->fields[$col] ?? null) ? trim((string) $row->fields[$col]) : '';
        $other = null;
        foreach ($this->placeTexts($row, $col) as [$text, $own, $street]) {
            // A text that names another listed city past its street, and not this one, is elsewhere: a quarter's name in it
            // ("Rue de la Kasbah, Tanger") is that city's.
            $parts = array_map('trim', explode(',', $text));
            $past = $street && count($parts) > 1 ? implode(', ', array_slice($parts, 1)) : $text;
            $cities = $this->cityNames?->citiesIn($past) ?? [];
            $elsewhere = array_values(array_diff($cities, $part['city']));
            if ($elsewhere !== [] && array_intersect($cities, $part['city']) === [] && !($street && count($parts) < 2)) {
                if ($other === null && $own) { $other = ['value' => $text, 'place' => $elsewhere[0]]; }
                continue;
            }
            $folded = CityNames::fold($text);
            foreach ([...$part['names'], ...$part['inside']] as $n) {
                if (CityNames::names($folded, $n)) { return ['differs' => false, 'value' => $v, 'place' => null]; }
            }
            if ($other !== null || !$own) { continue; }
            foreach ($part['others'] as $n) {
                if (CityNames::names($folded, $n)) { $other = ['value' => $text, 'place' => $n]; break; }
            }
        }
        if ($other !== null) {
            return ['differs' => true, 'value' => $other['value'], 'place' => $other['place'], 'reason' => 'outside ' . $part['value']];
        }
        return ['differs' => null, 'value' => $v, 'place' => null];
    }

    /**
     * The texts of $row that say where it is, each with whether it is the row's own (no doubting flag) and whether it is a
     * street address (its first part its street): the qualifier's column and the schema's columns of places, each value they
     * were seen with (a number is no place), and the addresses its sources gave (a maps place's).
     *
     * @return list<array{0: string, 1: bool, 2: bool}>
     */
    private function placeTexts(DatasetRow $row, string $col): array
    {
        $out = [];
        foreach ($this->placeColumns + [$col => 'place'] as $f => $kind) {
            $values = [$row->fields[$f] ?? null];
            foreach ((array) ($row->fieldSources[$f] ?? []) as $e) { if (is_array($e)) { $values[] = $e['value'] ?? null; } }
            foreach ($values as $value) {
                if (!is_string($value) || trim($value) === '' || is_numeric(trim($value))) { continue; }
                $out[] = [trim($value), ($this->sourced)($row, (string) $f, trim($value)), $kind === 'address'];
            }
        }
        $addresses = [$row->source['address'] ?? null];
        foreach ($row->sources as $seen) { if (is_array($seen)) { $addresses[] = $seen['address'] ?? null; } }
        foreach ($addresses as $a) {
            if (is_string($a) && trim($a) !== '') { $out[] = [trim($a), true, true]; }
        }
        return $out;
    }
}
