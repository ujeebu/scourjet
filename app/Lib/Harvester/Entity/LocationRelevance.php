<?php
namespace App\Lib\Harvester\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\NonSourceHosts;
use App\Lib\Harvester\Read\PageLocation;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;

/**
 * Whether a row is in the search's location: `in` (its evidence agrees), `out` (strong evidence
 * of another country) or `unknown` (too little either way). Country level. The location is the
 * search's `serp_location` joined with the places its prompt names, demonyms included (never in
 * a negated scope: Countries::placesIn); a `serp_location` that does not fully resolve to
 * countries ("Austin, TX") means no check at all, and without one the prompt sets a location
 * only with location wording ("operating in Portugal").
 *
 * The row's own evidence (the entity's):
 * - its phones, every value seen, each number of a multi-number value on its own: a number valid
 *   in the search's country places the row there whatever else it shows; a valid number written
 *   with another country's code is decisive evidence of that country, unless several rows share
 *   it (a site's own number) or it places nothing (toll-free, shared-cost, premium and other
 *   non-geographic numbers); the search's code on a number not valid there says nothing; a
 *   national number not valid in the search's country is weak evidence it is elsewhere;
 * - its own site's and email's domain: a country-code domain of another country (strong, never
 *   enough alone);
 * - its address (an address field, a maps address): decisive only when its last part, street
 *   words aside, is wholly a country's name and the part before it is no street ("1 Main St,
 *   Mexico" is a town); a country field whose whole value is a country: decisive; another
 *   locality field whose whole value is a country: strong; one written "City, Country" ("Arequipa,
 *   Peru"): its last part's country, decisive (a country's name in its city part is the city's);
 * - its detail page: the country of the page's own entity's structured address, its breadcrumbs
 *   (decisive), its title (weak);
 * - its name: only ever confirms the search's country.
 * Where it was listed (weaker): each listing's domain and the countries its url path and page
 * (title, breadcrumbs) name.
 *
 * Decision: any of the entity's own evidence for the search's country: in. Out when the entity's
 * own evidence for another country scores 2 (decisive 2, strong 1, weak 1) and no listing names
 * the search's country, counting the listings' evidence for elsewhere too; a listing that names
 * the search's country is outweighed only by two different kinds of the entity's own evidence.
 * With no entity evidence, two kinds of listing evidence for elsewhere (or one with a weak entity
 * sign) and none for here: out. Otherwise in when a listing names the search's country, else
 * unknown. An ambiguous country name only ever confirms the search's country.
 */
final class LocationRelevance
{
    public const IN = 'in';
    public const OUT = 'out';
    public const UNKNOWN = 'unknown';

    /** Rows sharing one phone number from which it is the site's number, not the entity's. */
    public const SHARED_PHONE_ROWS = 3;

    /** Fewest digits a national number needs before its not being valid says anything. */
    private const MIN_NATIONAL_DIGITS = 8;

    /** A field named like this names a country. */
    /** @var ?list<string> place_columns.json country_words */
    private static ?array $countryWords = null;

    /**
     * Whether a column holds a country, by its name in any of the main languages (place_columns.json country_words: "Country",
     * "Pays", "Land", "País"): a word of letters a-z is a whole word of the name ("Land", not "Island"), any other as written;
     * "country" anywhere ("countryName", "HQ country").
     */
    public static function countryColumn(string $name): bool
    {
        $name = mb_strtolower($name);
        if (str_contains($name, 'countr')) { return true; }
        self::$countryWords ??= array_values(array_filter(array_map('strval', (array) (json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/place_columns.json'), true)['country_words'] ?? []))));
        foreach (self::$countryWords as $w) {
            $hit = preg_match('/^[a-z]+$/', $w) === 1 ? preg_match('/(?<![\p{L}\p{N}])' . $w . '(?![\p{L}\p{N}])/u', $name) === 1 : str_contains($name, mb_strtolower($w));
            if ($hit) { return true; }
        }
        return false;
    }

    /** Number types that place no one (libphonenumber PhoneNumberType names). */
    private const NON_GEOGRAPHIC = ['TOLL_FREE', 'SHARED_COST', 'PREMIUM_RATE', 'UAN', 'VOICEMAIL', 'PAGER', 'PERSONAL_NUMBER', 'VOIP'];

    /** @var array<string, array> page url => PageLocation::of, per instance */
    private array $pages = [];

    /**
     * @param list<string> $targets ISO2 codes
     * @param array<string, true> $sharedPhones E.164 numbers several rows share
     * @param ?callable(string):?string $page a saved page's HTML by url (never fetched), or null
     */
    private function __construct(
        private readonly array $targets,
        private readonly string $label,
        private readonly array $schema,
        private readonly Countries $countries,
        private readonly array $sharedPhones,
        private $page = null,
    ) {}

    /**
     * The check for a search, or null when the search names no location.
     *
     * @param list<DatasetRow> $rows the dataset's rows (for the numbers several rows share)
     * @param ?callable(string):?string $page a saved page's HTML by url, or null for none
     */
    /**
     * The place the search's rows must be in, given to forSearch: the request reading's row_places when it states them
     * (sources.understanding, Assignment::$rowPlaces), else the search location. The search location is where the searches run
     * from, which for an event is where it happens (the French exhibitors of a show in Las Vegas are French, not American); the
     * reading says where the rows themselves are. A reading that sets no place for the rows gives [] (no place from the search;
     * the prompt's own location wording still sets one); one whose places are not all countries or regions, or a reading made
     * before the field, leaves the search location as it was.
     *
     * @param array<string, mixed> $sources the search's sources
     */
    public static function rowsPlace(array $sources, ?Countries $countries = null): mixed
    {
        $serp = $sources['serp_location'] ?? null;
        $said = is_array($sources['understanding'] ?? null) ? ($sources['understanding']['row_places'] ?? null) : null;
        if ($said === \App\Lib\Harvester\Understanding\Assignment::ROWS_ANYWHERE) { return []; }
        if (!is_array($said)) { return $serp; }
        $places = array_values(array_filter(array_map(static fn($p): string => is_scalar($p) ? trim((string) $p) : '', $said), 'strlen'));
        if ($places === []) { return []; }
        return ($countries ?? Countries::standard())->resolve($places) !== null ? $places : $serp;
    }

    public static function forSearch(mixed $serpLocation, string $objective, array $schema, array $rows, ?callable $page = null, ?Countries $countries = null): ?self
    {
        $countries ??= Countries::standard();
        $serp = $countries->resolve($serpLocation);
        if ($serp === null) { return null; }   // a location that is not (only) countries: never guessed
        // The places the prompt names with location wording ("operating in") set the location
        // when the search gives none. Once there is one, every place the prompt names (a demonym
        // too: "Spanish and French bakeries") is never cut: it widens the location. A place in
        // a negated scope ("excluding those in France", "trained in France") does neither.
        $places = $countries->placesIn($objective);
        $targets = array_values(array_unique(array_merge($serp, $places['located'])));
        if ($targets === []) { return null; }
        $targets = array_values(array_unique(array_merge($targets, $places['named'])));
        $prompt = $places['named'];
        // The label names every target: the search location's countries (a region by its name),
        // then the prompt's (a whole region plainly when there are too many to list).
        $parts = [];
        foreach ((array) $serpLocation as $v) {
            $v = is_scalar($v) ? trim((string) $v) : '';
            if ($v === '') { continue; }
            $one = $countries->resolve($v) ?? [];
            $parts[] = count($one) === 1 ? self::countryName($one[0]) : $v;
        }
        $extra = array_values(array_diff($prompt, $serp));
        if ($extra !== []) {
            array_push($parts, ...(count($extra) <= 3 ? array_map(self::countryName(...), $extra) : ['the requested area']));
        }
        $label = implode(' or ', array_values(array_unique($parts)));

        $counts = [];
        $util = class_exists(PhoneNumberUtil::class) ? PhoneNumberUtil::getInstance() : null;
        foreach ($rows as $row) {
            $seen = [];
            foreach (self::phoneValues($row, $schema) as $raw) {
                $key = self::international($raw, $util);
                if ($key !== null) { $seen[$key] = true; }
            }
            foreach ($seen as $key => $_) { $counts[$key] = ($counts[$key] ?? 0) + 1; }
        }
        $shared = array_map(static fn(): bool => true, array_filter($counts, static fn(int $n): bool => $n >= self::SHARED_PHONE_ROWS));
        return new self($targets, $label, $schema, $countries, $shared, $page);
    }

    /** @return list<string> the search's countries (ISO2) */
    public function targets(): array { return $this->targets; }

    /** The search's location as the user named it (or its countries' names). */
    public function label(): string { return $this->label; }

    /**
     * @return array{class: string, evidence: list<string>, country: ?string}
     *     evidence: short lines saying what placed the row; country: the other country for `out`
     */
    public function classify(DatasetRow $row): array
    {
        $e = ['in' => [], 'decisive' => [], 'strong' => [], 'weak' => [], 'listing_in' => [], 'listing_out' => []];
        $this->phones($row, $e);
        $this->domains($row, $e);
        $this->places($row, $e);
        $this->sightings($row, $e);

        $evidence = [];
        foreach ($e as $kind => $lines) {
            foreach ($lines as $l) { $evidence[] = $l['line']; }
        }
        $evidence = array_values(array_unique($evidence));
        if ($e['in'] !== []) {
            return ['class' => self::IN, 'evidence' => $evidence, 'country' => null];
        }
        $kinds = static fn(array $lines): int => count(array_unique(array_column($lines, 'kind')));
        $d = $kinds($e['decisive']);
        $s = $kinds($e['strong']);
        $w = $kinds($e['weak']);
        $li = $kinds($e['listing_in']);
        $lo = $kinds($e['listing_out']);
        $entity = 2 * $d + $s + $w;
        $outKinds = $kinds(array_merge($e['decisive'], $e['strong'], $e['weak']));
        $out = ($d + $s >= 1 && ($li === 0 ? $entity + $lo >= 2 : $outKinds >= 2))
            || ($d + $s === 0 && $li === 0 && ($lo >= 2 || ($lo >= 1 && $w >= 1)));
        if ($out) {
            $votes = array_count_values(array_filter(array_column(array_merge($e['decisive'], $e['strong'], $e['listing_out'], $e['weak']), 'country')));
            arsort($votes);
            return ['class' => self::OUT, 'evidence' => $evidence, 'country' => $votes !== [] ? (string) array_key_first($votes) : null];
        }
        return ['class' => $li > 0 ? self::IN : self::UNKNOWN, 'evidence' => $evidence, 'country' => null];
    }

    // ── The entity's evidence ────────────────────────────────────────────────

    private function phones(DatasetRow $row, array &$e): void
    {
        if (!class_exists(PhoneNumberUtil::class)) { return; }
        $util = PhoneNumberUtil::getInstance();
        foreach (self::phoneValues($row, $this->schema) as $raw) {
            $intl = self::international($raw, $util);
            if ($intl !== null) {
                [$region, $geographic] = self::regionOf($intl, $util);
                if ($region === null) { continue; }   // not valid anywhere: says nothing, the search's code included
                if (in_array($region, $this->targets, true)) {
                    $e['in'][] = ['kind' => 'phone', 'line' => "phone $raw is a number of $region"];
                } elseif ($geographic && !isset($this->sharedPhones[$intl])) {
                    $e['decisive'][] = ['kind' => 'phone', 'country' => $region, 'line' => "phone $raw is a number of $region"];
                }
                continue;
            }
            $digits = preg_replace('/\D+/', '', $raw) ?? '';
            if (strlen($digits) < self::MIN_NATIONAL_DIGITS) { continue; }
            $valid = false;
            foreach ($this->targets as $region) {
                try {
                    $n = $util->parse($raw, $region);
                    if ($util->isValidNumber($n) && $util->getRegionCodeForNumber($n) === $region) { $valid = true; break; }
                } catch (NumberParseException) {}
            }
            if ($valid) {
                $e['in'][] = ['kind' => 'phone', 'line' => "phone $raw is a number of " . implode('/', $this->targets)];
            } else {
                $e['weak'][] = ['kind' => 'phone', 'country' => null, 'line' => "phone $raw is no number of " . implode('/', $this->targets)];
            }
        }
    }

    /** The entity's own site and email domains (a domain it was listed on is the listing's). */
    private function domains(DatasetRow $row, array &$e): void
    {
        $listed = [];
        foreach (self::sightingsOf($row) as $s) {
            $h = self::bareHost((string) ($s['host'] ?? '') ?: (string) parse_url((string) ($s['url'] ?? ''), PHP_URL_HOST));
            if ($h !== '') { $listed[$h] = true; }
        }
        $hosts = [];
        foreach (Normalizer::websiteFieldNames($this->schema) as $name) {
            foreach (self::values($row, $name) as $v) {
                $h = self::bareHost((string) (parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $v) === 1 ? $v : 'http://' . $v, PHP_URL_HOST) ?: ''));
                if ($h !== '' && !isset($listed[$h])) { $hosts[$h] = 'site'; }
            }
        }
        foreach ($this->schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if ($type !== 'email') { continue; }
            foreach (self::values($row, $name) as $v) {
                $at = strrpos($v, '@');
                if ($at !== false) { $hosts[self::bareHost(substr($v, $at + 1))] ??= 'email'; }
            }
        }
        foreach ($hosts as $h => $what) {
            $c = $this->countries->ofHost($h);
            if ($c === null) { continue; }
            if (in_array($c, $this->targets, true)) {
                $e['in'][] = ['kind' => 'domain', 'line' => "its $what $h is a domain of $c"];
            } else {
                $e['strong'][] = ['kind' => 'domain', 'country' => $c, 'line' => "its $what $h is a domain of $c"];
            }
        }
    }

    /** Its address, locality fields, name, and its detail pages. */
    private function places(DatasetRow $row, array &$e): void
    {
        $addresses = [];
        foreach (self::sightingsOf($row) as $s) {
            if (is_string($s['address'] ?? null) && trim($s['address']) !== '') { $addresses[] = $s['address']; }
        }
        $localities = [];
        foreach ($this->schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if ($name === '') { continue; }
            $isAddress = $type === 'address' || stripos($name, 'address') !== false;
            $isPlace = in_array($name, Normalizer::localityFieldNames($this->schema), true) || self::countryColumn($name);
            foreach ($isAddress || $isPlace ? self::values($row, $name) : [] as $v) {
                if ($isAddress) { $addresses[] = $v; } else { $localities[] = [$v, self::countryColumn($name)]; }
            }
        }
        foreach ($addresses as $a) { $this->address($a, 'address', 'decisive', $e); }
        foreach ($localities as [$l, $isCountry]) {
            // A place written "City, Country" ("Arequipa, Peru", "Hulhumale Island, Maldives": a conference's own city on its
            // card) is in the country its last part wholly names; a country's name inside the city's part is the city's
            // ("Island" is Iceland's German name).
            $parts = array_values(array_filter(array_map('trim', explode(',', $l)), 'strlen'));
            $last = !$isCountry && count($parts) >= 2 ? $this->countries->named((string) end($parts)) : null;
            if ($last !== null) {
                $e[in_array($last, $this->targets, true) ? 'in' : 'decisive'][] = ['kind' => 'locality', 'country' => $last, 'line' => "its locality \"$l\" is in $last"];
                continue;
            }
            foreach ($this->countries->inText($l) as $m) {
                if (in_array($m['code'], $this->targets, true)) { $e['in'][] = ['kind' => 'locality', 'line' => "its locality \"$l\" names {$m['code']}"]; }
            }
            // Only a value that is wholly a country's name places the row ("Panama City" is a city).
            $c = $this->countries->named($l);
            if ($c !== null && !in_array($c, $this->targets, true)) {
                $e[$isCountry ? 'decisive' : 'strong'][] = ['kind' => 'locality', 'country' => $c, 'line' => "its locality \"$l\" is $c"];
            }
        }

        $idField = Normalizer::identityFieldName($this->schema);
        foreach ($idField !== null ? self::values($row, $idField) : [] as $v) {
            foreach ($this->countries->inText($v) as $m) {
                if (in_array($m['code'], $this->targets, true)) {
                    $e['in'][] = ['kind' => 'name', 'line' => "its name \"$v\" names {$m['code']}"];
                }
            }
        }

        foreach (self::sightingsOf($row) as $s) {
            $url = (string) ($s['detail_url'] ?? '');
            $p = $url !== '' ? $this->pageAt($url, $idField !== null ? self::values($row, $idField)[0] ?? null : null) : null;
            if ($p === null) { continue; }
            foreach ($p['countries'] as $c) {
                foreach ($this->countries->codesOf($c) ?: array_column($this->countries->inText($c), 'code') as $code) {
                    if (in_array($code, $this->targets, true)) {
                        $e['in'][] = ['kind' => 'page', 'line' => "its page's address is in $code"];
                    } else {
                        $e['decisive'][] = ['kind' => 'page', 'country' => $code, 'line' => "its page's address is in $code"];
                    }
                }
            }
            foreach ($p['addresses'] as $a) { $this->address($a, 'page', 'decisive', $e); }
            foreach ($p['breadcrumbs'] as $b) { $this->named($b, 'page', "its page's breadcrumbs \"$b\"", 'decisive', 'in', $e); }
            if ($p['title'] !== '') { $this->named($p['title'], 'title', "its page's title \"{$p['title']}\"", 'weak', 'in', $e); }
        }
    }

    /**
     * An address: the search's country named anywhere in it is evidence it is there; another
     * country only when the address's last part (the two last when the last is a postal code),
     * street words and numbers aside, is wholly that country's name and the part before it is no
     * street ("Porto, Avenida de Espana" and "1 Main St, Mexico" place nothing).
     */
    private function address(string $address, string $kind, string $strength, array &$e): void
    {
        foreach ($this->countries->inText($address) as $m) {
            if (in_array($m['code'], $this->targets, true)) {
                $e['in'][] = ['kind' => $kind, 'line' => "address \"$address\" names {$m['code']}"];
            }
        }
        $parts = array_values(array_filter(array_map('trim', preg_split('/[,\n\x{060C}]+/u', $address) ?: [])));
        if (count($parts) < 2) { return; }   // a lone street or city: a country in it is a name, not where it is
        $at = preg_match('/\p{L}/u', (string) end($parts)) === 1 ? count($parts) - 1 : count($parts) - 2;
        if ($at < 1) { return; }
        $words = array_filter(IdentityTokens::sequence($parts[$at]), static fn(string $t): bool => !ctype_digit($t) && !MatchVocabulary::isStreetWord($t));
        $code = $this->countries->named(implode(' ', $words));
        $before = IdentityTokens::sequence($parts[$at - 1]);
        $street = array_filter($before, static fn(string $t): bool => MatchVocabulary::isStreetWord($t)) !== [];
        if ($code !== null && !$street && count($words) === count(array_filter(IdentityTokens::sequence($parts[$at]), static fn(string $t): bool => !ctype_digit($t)))
            && !in_array($code, $this->targets, true)) {
            $e[$strength][] = ['kind' => $kind, 'country' => $code, 'line' => "address \"$address\" is in $code"];
        }
    }

    /** Countries named in a text: the search's country as $in evidence, another as $out evidence. */
    private function named(string $text, string $kind, string $what, string $out, string $in, array &$e): void
    {
        foreach ($this->countries->inText($text) as $m) {
            if (in_array($m['code'], $this->targets, true)) {
                $e[$in][] = ['kind' => $kind, 'line' => "$what names {$m['code']}"];
            } elseif (!$m['ambiguous']) {
                $e[$out][] = ['kind' => $kind, 'country' => $m['code'], 'line' => "$what names {$m['code']}"];
            }
        }
    }

    // ── Where it was listed ──────────────────────────────────────────────────

    private function sightings(DatasetRow $row, array &$e): void
    {
        foreach (self::sightingsOf($row) as $s) {
            $url = (string) ($s['url'] ?? '');
            $host = self::bareHost((string) ($s['host'] ?? '') ?: (string) parse_url($url, PHP_URL_HOST));
            if ($host === '' || NonSourceHosts::contains($host)) { continue; }
            $c = $this->countries->ofHost($host);
            if ($c !== null) {
                $key = in_array($c, $this->targets, true) ? 'listing_in' : 'listing_out';
                $e[$key][] = ['kind' => 'host', 'country' => $c, 'line' => "listed on $host, a domain of $c"];
            }
            $path = rawurldecode((string) (parse_url($url, PHP_URL_PATH) ?? ''));
            if ($path !== '') { $this->named(str_replace('/', ' / ', $path), 'path', "listing path $path", 'listing_out', 'listing_in', $e); }
            $p = $url !== '' ? $this->pageAt($url) : null;
            if ($p === null) { continue; }
            foreach ($p['breadcrumbs'] as $b) { $this->named($b, 'listing page', "listing breadcrumbs \"$b\"", 'listing_out', 'listing_in', $e); }
            if ($p['title'] !== '') { $this->named($p['title'], 'listing page', "listing title \"{$p['title']}\"", 'listing_out', 'listing_in', $e); }
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** @return ?array{title: string, breadcrumbs: list<string>, addresses: list<string>, countries: list<string>} */
    /** @param ?string $name the row's name (a detail page: to tell its own entity among several) */
    private function pageAt(string $url, ?string $name = null): ?array
    {
        if ($this->page === null) { return null; }
        $key = $url . "\0" . (string) $name;
        if (!array_key_exists($key, $this->pages)) {
            $html = ($this->page)($url);
            $this->pages[$key] = is_string($html) && $html !== '' ? PageLocation::of($html, $name) : null;
        }
        return $this->pages[$key];
    }

    /**
     * Every phone number the row was seen with, a value holding several split into each; with them the numbers a read
     * refused as no valid number (Validators\PhoneValidator: its listing's provenance, a fill's notes, not_a_phone): no
     * value of the row, still what its page showed.
     *
     * @return list<string>
     */
    private static function phoneValues(DatasetRow $row, array $schema): array
    {
        $out = [];
        foreach ($schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if ($type !== 'phone') { continue; }
            $refused = [((array) ($row->source['not_a_phone'][$name] ?? []))['value'] ?? null];
            foreach ((array) ($row->notes['not_a_phone'] ?? []) as $n) {
                if (is_array($n) && ($n['field'] ?? null) === $name) { $refused[] = $n['value'] ?? null; }
            }
            foreach ([...self::values($row, $name), ...array_filter($refused, static fn($v): bool => is_scalar($v) && trim((string) $v) !== '')] as $v) {
                array_push($out, ...self::numbersIn(trim((string) $v)));
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * The numbers in one phone value: split at `/ , ; |`, and at a dash between two parts that
     * each hold a whole number (8 digits or more).
     *
     * @return list<string>
     */
    public static function numbersIn(string $value): array
    {
        $out = [];
        foreach (preg_split('/\s*[\/,;|]\s*/', $value) ?: [] as $part) {
            $halves = preg_split('/\s+[-\x{2013}\x{2014}]\s+/u', $part) ?: [$part];
            $whole = count($halves) > 1 && array_filter($halves, static fn(string $h): bool => strlen(preg_replace('/\D+/', '', $h) ?? '') < 8) === [];
            foreach ($whole ? $halves : [$part] as $p) {
                $p = trim($p);
                if ($p !== '' && preg_match('/\d/', $p) === 1) { $out[] = $p; }
            }
        }
        return $out;
    }

    /** @return list<string> the field's value and every value it was seen with, as text */
    private static function values(DatasetRow $row, string $field): array
    {
        $out = [];
        foreach ([$row->fields[$field] ?? null, ...array_map(static fn($s) => is_array($s) ? ($s['value'] ?? null) : null, (array) ($row->fieldSources[$field] ?? []))] as $v) {
            foreach (is_array($v) ? $v : [$v] as $one) {
                if (is_scalar($one) && trim((string) $one) !== '') { $out[] = trim((string) $one); }
            }
        }
        return array_values(array_unique($out));
    }

    /** E.164 for a number written with its country code (`+` or `00`), else null. */
    private static function international(string $raw, ?PhoneNumberUtil $util): ?string
    {
        $t = trim($raw);
        if (!str_starts_with($t, '+') && !str_starts_with(preg_replace('/[\s.()-]+/', '', $t) ?? '', '00')) { return null; }
        $digits = preg_replace('/\D+/', '', $t) ?? '';
        if (str_starts_with($digits, '00')) { $digits = substr($digits, 2); }
        if (strlen($digits) < 7) { return null; }
        if ($util === null) { return '+' . $digits; }
        try {
            $n = $util->parse('+' . $digits, 'ZZ');
        } catch (NumberParseException) {
            return null;
        }
        return '+' . $n->getCountryCode() . $n->getNationalNumber();
    }

    /** @return array{0: ?string, 1: bool} [the country of a valid number (null: not valid), whether it places someone there] */
    private static function regionOf(string $e164, PhoneNumberUtil $util): array
    {
        try {
            $n = $util->parse($e164, 'ZZ');
        } catch (NumberParseException) {
            return [null, false];
        }
        if (!$util->isValidNumber($n)) { return [null, false]; }
        $region = $util->getRegionCodeForNumber($n);
        $type = $util->getNumberType($n);
        $name = is_object($type) && property_exists($type, 'name') ? (string) $type->name : (string) array_search($type, (new \ReflectionClass(\libphonenumber\PhoneNumberType::class))->getConstants(), true);
        return [is_string($region) && $region !== '' && $region !== 'ZZ' && $region !== '001' ? $region : null, !in_array($name, self::NON_GEOGRAPHIC, true)];
    }

    /** @return list<array> the row's first source and every listing it was seen on */
    private static function sightingsOf(DatasetRow $row): array
    {
        $out = [];
        foreach (array_merge([$row->source], $row->sources) as $s) {
            if (!is_array($s)) { continue; }
            $out[json_encode([$s['url'] ?? '', $s['detail_url'] ?? '', $s['address'] ?? ''])] = $s;
        }
        return array_values($out);
    }

    private static function bareHost(string $h): string
    {
        $h = strtolower(trim($h));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    private static function countryName(string $code): string
    {
        $name = class_exists(\Locale::class) ? (string) \Locale::getDisplayRegion('-' . $code, 'en') : '';
        return $name !== '' && $name !== $code ? $name : strtoupper($code);
    }
}
