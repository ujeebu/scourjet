<?php
namespace App\Lib\Harvester\Attribution;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{Countries, EntityKeys, EntityResolver, EveryRow, FillStore, IdentityTokens, LocationRelevance, Normalizer, SchemaFields};
use App\Lib\Harvester\Validators\PhoneValidator;

/**
 * The pass's end cleans the stored rows' phones (sweep(), CampaignOrchestrator): every row but one the person kept loses
 * - a phone that is no valid number in any country the row can be read in (withoutInvalid()): a stored value from before
 *   the reads refused such numbers, or one a merge kept; its notes say what and why (not_a_phone);
 * - a phone one search gives to shared_phone_min_entities distinct entities or more (app/Config/attribution.json): no
 *   entity's own, a listing's or a publisher's own number given to each entry. Its notes say so (notes.attribution,
 *   REASON), and each host that gave it holds it as its own contact (SiteContacts, the host knowledge's site_contacts,
 *   kept until it expires), so later reads of the host skip it too.
 * A dataset stored before is cleaned by its next pass; the views and the export show the stored rows as they are.
 *
 * How the distinct entities are counted (entities()):
 * - One phone is one number in E.164 form (Normalizer::phone in the search's countries): "+33 1 53 05 56 11" and
 *   "01 53 05 56 11" in a search in France are one phone. Every phone column is read.
 * - Every row that holds it counts, cut and kept ones too, and so does a row whose notes say an earlier pass took it out
 *   as shared (the search remembers its own verdict: a row that arrives later does not get the number back).
 * - Rows are one entity, in connected groups (the count does not depend on the rows' order), when their names share a
 *   word of 3 characters or more or one covers the other (EntityKeys), a word the dataset's other rows carry often
 *   left out (the generic tokens of harvester.yml's entity section, counted over the rows that do not hold the phone,
 *   so a chain's brand word still joins its branches); when they have a website's registrable domain, an own page or
 *   another identity column (a company) in common; or when they stand at one street address (the same address words,
 *   a number among them: a practice and the people who work at it). Rows with no name are no entity.
 * - Only sightings a listing or a publisher gave count and go: a value the entity's own site shows (its website's host,
 *   or a host named after it), and a practice's contact the practice's own site shows its practitioners
 *   (Attribution::PRACTICE), stay the entity's.
 */
final class SharedPhones
{
    /** The reason in a row's notes (notes.attribution) and the pass's source diagnostics (not_kept). */
    public const REASON = 'given_to_many_entities';

    /** @var list<string> the phone columns */
    private readonly array $phoneFields;
    /** @var array<string,string> the contact columns (Attribution::contactTypes) */
    private readonly array $types;
    private readonly string $identityField;
    private readonly Normalizer $normalizer;
    private readonly int $min;
    /** @var list<string> the website-like columns */
    private readonly array $websiteFields;
    /** @var list<string> the place columns (Normalizer::localityFieldNames) */
    private readonly array $placeFields;
    private readonly float $genericShare;
    private readonly int $genericMinRows;
    /** @var array<string,true> the search's words for what a row is, each folded and in the singular */
    private readonly array $terms;
    /** @var array<string,true> the words of the search's place */
    private readonly array $searchPlace;
    /** @var list<string> the place columns that hold street addresses (place_columns.json address_words, type address) */
    private readonly array $streetFields;
    /** @var array<string, EntityKeys> row id => its name's keys */
    private array $names = [];
    /** How many identity comparisons one phone's count may make: past it, the number is left as it is. */
    private const PAIR_BUDGET = 60000;
    /** @var array<string, list<string>> row id => the strong evidence of its identity (evidence()) */
    private array $identities = [];
    /** @var ?array<string,string> field => type */
    private ?array $fieldTypes = null;

    /** @var array<string, array{0: ?string, 1: bool}> region list and value => its E.164 form (null: none), and whether it is a valid number */
    private static array $keys = [];
    /** @var array<string, ?string> value and countries => why a stored value is no valid number (null: it is one) */
    private static array $invalid = [];

    /**
     * @param mixed $serpLocation the search's place (sources.serp_location): its countries read national numbers
     * @param array{share?: float, min_rows?: int} $genericTokens when a name word is the dataset's (HarvesterConfig::entityGenericTokens)
     */
    public function __construct(private readonly array $schema, mixed $serpLocation = null, ?int $min = null, array $genericTokens = [], array $entityTerms = [])
    {
        // The search's own words for what a row is (sources.entity_terms, entity_type) tell no entity apart.
        $terms = [];
        foreach ($entityTerms as $t) {
            foreach (IdentityTokens::sequence(is_scalar($t) ? (string) $t : '') as $w) { $terms[$w] = true; $terms[Attribution::singular($w)] = true; }
        }
        $this->terms = $terms;
        $searchPlace = [];
        foreach ((array) $serpLocation as $l) {
            foreach (IdentityTokens::place(is_scalar($l) ? (string) $l : '') as $w) { $searchPlace[$w] = true; }
        }
        $this->searchPlace = $searchPlace;
        $phones = [];
        $regions = Normalizer::regionsFrom($serpLocation);
        foreach ($schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            $spec = strtolower(trim((string) ($f instanceof \App\Lib\Harvester\Field ? $f->validator : (((array) $f)['validator'] ?? ''))));
            if ($name === '' || ($type !== 'phone' && !str_starts_with($spec, 'phone'))) { continue; }
            $phones[] = $name;
            if (preg_match('/^phone:([a-z]{2})$/', $spec, $m) === 1) { $regions[] = strtoupper($m[1]); }
        }
        $this->phoneFields = $phones;
        $this->types = Attribution::contactTypes($schema);
        $this->identityField = Normalizer::identityFieldName($schema) ?? '';
        $this->normalizer = new Normalizer(array_values(array_unique($regions)));
        $this->min = $min ?? PageLayout::vocabulary()['shared_phone_min_entities'];
        $this->websiteFields = array_values(array_map('strval', Normalizer::websiteFieldNames($schema)));
        $this->placeFields = array_values(array_map('strval', Normalizer::localityFieldNames($schema)));
        // A place column that holds street addresses (its type, or a name of app/Config/place_columns.json's address_words:
        // Read\DerivedValues::placeColumn); any other one's value is a street address only when it reads as one.
        $streets = [];
        foreach ($schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if (in_array($name, $this->placeFields, true) && \App\Lib\Harvester\Read\DerivedValues::placeColumn($name, $type) === 'address') { $streets[] = $name; }
        }
        $this->streetFields = $streets;
        $this->genericShare = (float) ($genericTokens['share'] ?? EntityResolver::GENERIC_SHARE);
        $this->genericMinRows = (int) ($genericTokens['min_rows'] ?? EntityResolver::GENERIC_MIN_ROWS);
    }

    /**
     * The pass's end on $store's rows: each row but a kept one cleaned (cleaned()), in one update under the row's lock
     * that reads it again (a row kept or changed since is left for the next pass). The hosts that gave a phone taken out
     * are noted once, after every row ($contacts).
     *
     * @param array{share?: float, min_rows?: int} $genericTokens
     * @param list<string> $entityTerms the search's words for what a row is (sources.entity_terms, entity_type)
     * @return array{rows: list<string>, invalid: int, taken: array<string, array{rows: array<string,true>, hosts: array<string,true>, entities: int}>}
     */
    public static function sweep(FillStore $store, mixed $serpLocation, ?SiteContacts $contacts = null, array $genericTokens = [], array $entityTerms = []): array
    {
        $out = ['rows' => [], 'invalid' => 0, 'taken' => []];
        $schema = $store->schema();
        $self = new self($schema, $serpLocation, null, $genericTokens, $entityTerms);
        if ($self->phoneFields === []) { return $out; }
        $rows = $store instanceof EveryRow ? $store->everyRow() : $store->allRows();
        $by = [];
        foreach ($self->changes($rows) as $c) { $by[$c['row']][] = $c; }
        $applied = [];
        foreach ($rows as $r) {
            if ($r->reviewState === 'kept') { continue; }
            $changes = $by[$r->id] ?? [];
            if ($self->cleaned($r, $changes) === null) { continue; }
            $rev = $r->rev;
            $saved = $store->update($r->id, static fn(DatasetRow $fresh): ?DatasetRow => $fresh->reviewState === 'kept' || $fresh->rev !== $rev ? null : $self->cleaned($fresh, $changes));
            if ($saved === null) { continue; }
            $out['rows'][] = $r->id;
            $out['invalid'] += count((array) ($saved->notes['not_a_phone'] ?? [])) - count((array) ($r->notes['not_a_phone'] ?? []));
            foreach ($changes as $c) {
                $applied[] = $c;
                $out['taken'][$c['phone']]['rows'][$c['row']] = true;
                if ($c['host'] !== '') { $out['taken'][$c['phone']]['hosts'][$c['host']] = true; }
                $out['taken'][$c['phone']]['entities'] = max((int) ($out['taken'][$c['phone']]['entities'] ?? 0), (int) $c['entities']);
            }
        }
        if ($contacts !== null && $applied !== []) { self::noteHosts($contacts, $applied); }
        return $out;
    }

    /**
     * What to take out of $rows: every sighting of a phone given to min or more distinct entities (entities()), on a row
     * the person did not keep.
     *
     * @param list<DatasetRow> $rows every stored row of the dataset, cut ones included
     * @return list<array{row:string, field:string, value:string, host:string, url:string, action:string, reason:string, phone:string, entities:int}>
     *         host and url are '' for a shown value no sighting records (a row stored before its sources were kept)
     */
    public function changes(array $rows): array
    {
        if ($this->phoneFields === []) { return []; }
        $byId = [];
        $groups = [];      // phone => row id => list of sightings (with their flags)
        $remembered = [];  // phone => row id => true: an earlier pass took it out of the row as shared
        foreach ($rows as $r) {
            $byId[$r->id] = $r;
            foreach ((array) ($r->notes['attribution'] ?? []) as $n) {
                if (is_array($n) && ($n['reason'] ?? null) === self::REASON && is_scalar($n['value'] ?? null) && ($k = $this->key((string) $n['value'])) !== null) {
                    $remembered[$k][$r->id] = true;
                }
            }
            foreach ($this->phoneFields as $f) {
                $entries = (array) ($r->fieldSources[$f] ?? []);
                $sighted = [];
                foreach ($entries as $e) {
                    if (!is_array($e) || !is_scalar($e['value'] ?? null) || ($key = $this->key((string) $e['value'])) === null) { continue; }
                    $sighted[$key] = true;
                    $groups[$key][$r->id][] = ['field' => (string) $f, 'value' => (string) $e['value'], 'host' => self::hostOf($e), 'url' => (string) ($e['url'] ?? ''),
                        'practice' => in_array(Attribution::PRACTICE, (array) ($e['flags'] ?? []), true)];
                }
                $shown = $r->fields[$f] ?? null;
                if (is_scalar($shown) && ($key = $this->key((string) $shown)) !== null && !isset($sighted[$key])) {
                    $groups[$key][$r->id][] = ['field' => (string) $f, 'value' => (string) $shown, 'host' => '', 'url' => '', 'practice' => false];
                }
            }
        }
        // Only a number held by enough rows is read further: a row whose own site shows it, or a practice's own page, holds
        // it as its own (that row neither counts nor loses it).
        $own = [];
        foreach ($groups as $phone => $sightings) {
            if (count($sightings) < $this->min && !isset($remembered[$phone])) { unset($groups[$phone]); continue; }
            foreach ($sightings as $id => $list) {
                $r = $byId[(string) $id];
                $name = is_scalar($r->fields[$this->identityField] ?? null) ? (string) $r->fields[$this->identityField] : '';
                foreach ($list as $i => $s) {
                    if ($s['practice'] || ($s['host'] !== '' && Attribution::ownSiteOf($r->fields, $this->types, $s['host'], $name, $s['url']))) {
                        $own[(string) $id][$phone] = true;
                    }
                    unset($groups[$phone][$id][$i]['practice']);
                }
            }
        }
        $out = [];
        $tokens = null;
        foreach ($groups as $phone => $sightings) {
            $holders = array_values(array_filter(array_map('strval', array_keys($sightings)), static fn(string $id): bool => !isset($own[$id][$phone])));
            if ($holders === []) { continue; }
            if (isset($remembered[$phone])) {
                // An earlier pass of the search found it given to min distinct entities or more: its verdict stands.
                $n = count(array_unique([...$holders, ...array_map('strval', array_keys($remembered[$phone]))]));
            } else {
                if (count($holders) < $this->min) { continue; }
                $tokens ??= self::tokenCounts($rows, $this->identityField);
                $owners = array_values(array_filter(array_map('strval', array_keys($sightings)), static fn(string $id): bool => isset($own[$id][$phone])));
                if (!$this->distinctEntities(array_map(static fn(string $id): DatasetRow => $byId[$id], $holders),
                    array_map(static fn(string $id): DatasetRow => $byId[$id], $owners), $tokens, count($rows))) { continue; }
                $n = $this->min;
            }
            foreach ($holders as $id) {
                if ($byId[$id]->reviewState === 'kept') { continue; }
                foreach ($sightings[$id] as $s) {
                    $out[] = ['row' => $id] + $s + ['action' => 'drop', 'reason' => self::REASON, 'phone' => (string) $phone, 'entities' => $n];
                }
            }
        }
        return $out;
    }

    /**
     * $row cleaned: $changes (changes() for it) made, then its phones that are no valid number taken out
     * (withoutInvalid()); null when nothing changes or the person kept the row.
     *
     * @param list<array<string,mixed>> $changes
     */
    public function cleaned(DatasetRow $row, array $changes): ?DatasetRow
    {
        if ($row->reviewState === 'kept' || $this->phoneFields === []) { return null; }
        $out = $changes !== [] ? (self::apply($row, $changes, $this->fieldTypes ??= SchemaFields::types($this->schema)) ?? $row) : $row;
        $out = $this->withoutInvalid($out);
        return $out === $row ? null : $out;
    }

    /**
     * $row with $changes made, or null when nothing changes: each sighting removed (the row's notes keep what was removed
     * and why), and the shown value with it unless another source gave it too.
     *
     * @param list<array<string,mixed>> $changes
     * @param array<string,string> $types field => type
     */
    public static function apply(DatasetRow $row, array $changes, array $types): ?DatasetRow
    {
        $mine = array_values(array_filter($changes, static fn(array $c): bool => ($c['row'] ?? null) === $row->id));
        if ($mine === []) { return null; }
        $sighted = array_values(array_filter($mine, static fn(array $c): bool => $c['host'] !== '' || $c['url'] !== ''));
        // Each column changed holds a phone (a column checked as one whatever its type): its values compare as phones.
        foreach ($mine as $c) { $types[(string) $c['field']] = 'phone'; }
        $out = $sighted !== [] ? (SharedValues::apply($row, $sighted, $types) ?? $row) : $row;
        $fields = $out->fields;
        $notes = $out->notes;
        $bare = false;
        foreach ($mine as $c) {
            if ($c['host'] !== '' || $c['url'] !== '') { continue; }
            $f = (string) $c['field'];
            if (is_scalar($fields[$f] ?? null) && (string) $fields[$f] === (string) $c['value']) {
                unset($fields[$f]);
                $notes['attribution'][] = ['field' => $f, 'value' => (string) $c['value'], 'host' => '', 'reason' => self::REASON];
                $bare = true;
            }
        }
        if ($bare) { $out = $out->with(['fields' => $fields, 'notes' => $notes]); }
        return $out === $row ? null : $out;
    }

    /**
     * Each host that gave a phone changes() takes out holds it as its own contact (this pass, and later searches through
     * the host knowledge: at most its last 5 pages written), and counts what it gave as not kept.
     *
     * @param list<array<string,mixed>> $changes
     */
    public static function noteHosts(SiteContacts $contacts, array $changes): void
    {
        $pages = [];
        foreach ($changes as $c) {
            $host = (string) ($c['host'] ?? '');
            if ($host === '') { continue; }
            $contacts->noteDropped($host, self::REASON);
            $k = $host . "\0" . (string) ($c['phone'] ?? $c['value']);
            $url = (string) ($c['url'] ?? '');
            if (count($pages[$k] ?? []) >= 5 || isset($pages[$k][$url])) { continue; }
            $pages[$k][$url] = true;
            $contacts->noteGivenToMany($host, 'phone', (string) $c['value'], $url, (int) ($c['entities'] ?? 0));
        }
    }

    /**
     * $row without the phones it holds that are no valid number (Validators\PhoneValidator): one written with its
     * country code, of that code; a national one, of every country the row can be read in (rowCountries()); a national
     * one with no country to read it in stays. Its invalid sightings go with it; the shown value is then the best valid
     * one left (most hosts), else none. The row's notes say what was taken out and why (not_a_phone).
     */
    private function withoutInvalid(DatasetRow $row): DatasetRow
    {
        $fields = $row->fields;
        $fs = $row->fieldSources;
        $notes = $row->notes;
        $countries = null;
        $changed = false;
        foreach ($this->phoneFields as $f) {
            $shown = $fields[$f] ?? null;
            $entries = (array) ($fs[$f] ?? []);
            if ((!is_scalar($shown) || trim((string) $shown) === '') && $entries === []) { continue; }
            $kept = [];
            foreach ($entries as $e) {
                $v = is_array($e) && is_scalar($e['value'] ?? null) ? (string) $e['value'] : '';
                if ($v !== '' && !$this->info($v)[1] && ($why = self::invalid($v, $countries ??= $this->rowCountries($row))) !== null) {
                    $notes['not_a_phone'][] = ['field' => (string) $f, 'value' => $v, 'why' => $why, 'url' => (string) ($e['url'] ?? '')];
                    $changed = true;
                    continue;
                }
                $kept[] = $e;
            }
            if (count($kept) !== count($entries)) {
                if ($kept === []) { unset($fs[$f]); } else { $fs[$f] = $kept; }
            }
            if (is_scalar($shown) && trim((string) $shown) !== '' && !$this->info((string) $shown)[1] && ($why = self::invalid((string) $shown, $countries ??= $this->rowCountries($row))) !== null) {
                if (!in_array((string) $shown, array_column(array_filter((array) ($notes['not_a_phone'] ?? []), 'is_array'), 'value'), true)) {
                    $notes['not_a_phone'][] = ['field' => (string) $f, 'value' => (string) $shown, 'why' => $why];
                }
                $next = self::bestValid($kept);
                if ($next === null) { unset($fields[$f]); } else { $fields[$f] = $next; }
                $changed = true;
            }
        }
        return $changed ? $row->with(['fields' => $fields, 'fieldSources' => $fs, 'notes' => $notes]) : $row;
    }

    /** The value backed by the most hosts among $entries (none flagged as distrusted first), or null. */
    private static function bestValid(array $entries): ?string
    {
        $score = [];
        foreach ($entries as $e) {
            if (!is_array($e) || !is_scalar($e['value'] ?? null) || trim((string) $e['value']) === '') { continue; }
            $v = (string) $e['value'];
            $score[$v][0] = max($score[$v][0] ?? 0, array_intersect(EntityKeys::DISTRUST_FLAGS, (array) ($e['flags'] ?? [])) === [] ? 1 : 0);
            $score[$v][1][self::hostOf($e)] = true;
        }
        if ($score === []) { return null; }
        uksort($score, static fn($a, $b): int => [$score[$b][0], count($score[$b][1])] <=> [$score[$a][0], count($score[$a][1])]);
        return (string) array_key_first($score);
    }

    /**
     * The countries a stored row's national phone can be read in, as its reads read it: the search's (its place, its
     * phone columns' own), each page's host's country-code domain (its sources, its values' pages, its website), the
     * countries its pages' own addresses name (page_countries, a source's address).
     *
     * @return list<string>
     */
    private function rowCountries(DatasetRow $r): array
    {
        $out = $this->normalizer->regions();
        $hosts = [(string) ($r->source['host'] ?? ''), (string) (parse_url((string) ($r->source['url'] ?? ''), PHP_URL_HOST) ?: '')];
        $texts = [is_string($r->source['address'] ?? null) ? $r->source['address'] : ''];
        foreach ($r->sources as $s) {
            if (!is_array($s)) { continue; }
            $hosts[] = (string) ($s['host'] ?? '');
            $hosts[] = (string) (parse_url((string) ($s['url'] ?? ''), PHP_URL_HOST) ?: '');
            $texts[] = is_string($s['address'] ?? null) ? $s['address'] : '';
        }
        foreach ($r->fieldSources as $entries) {
            foreach ((array) $entries as $e) {
                if (!is_array($e)) { continue; }
                $hosts[] = (string) ($e['host'] ?? '');
                $hosts[] = (string) (parse_url((string) ($e['url'] ?? ''), PHP_URL_HOST) ?: '');
            }
        }
        foreach ($this->websiteFields as $f) {
            if (is_scalar($r->fields[$f] ?? null)) { $hosts[] = (string) (parse_url((preg_match('#^[a-z]+://#i', (string) $r->fields[$f]) === 1 ? '' : 'http://') . $r->fields[$f], PHP_URL_HOST) ?: ''); }
        }
        $countries = Countries::standard();
        foreach (array_unique(array_filter($hosts)) as $h) {
            if (($cc = $countries->ofHost($h)) !== null) { $out[] = $cc; }
        }
        foreach ((array) ($r->source['page_countries'] ?? []) as $cc) { $out[] = strtoupper((string) $cc); }
        foreach (array_unique(array_filter($texts)) as $t) {
            foreach ($countries->inText($t) as $m) { $out[] = (string) $m['code']; }
        }
        $out = array_values(array_unique(array_filter($out, static fn(string $c): bool => preg_match('/^[A-Z]{2}$/', $c) === 1)));
        sort($out);
        return $out;
    }

    /**
     * Why a stored phone is no valid number; null for one that is, or a national one no country can be read for.
     *
     * @param list<string> $countries the countries a national number is read in
     */
    private static function invalid(string $value, array $countries): ?string
    {
        $raw = trim(LocationRelevance::numbersIn(\App\Lib\Harvester\Language\LocaleNumbers::ascii(trim($value)))[0] ?? '');
        $compact = preg_replace('/[\s.()\-\/]+/', '', $raw) ?? $raw;
        $international = str_starts_with($compact, '+') || str_starts_with($compact, '00');
        if (!$international && $countries === []) { return null; }
        $memo = $raw . "\0" . ($international ? '' : implode(',', $countries));
        if (count(self::$invalid) > 8192) { self::$invalid = []; }
        if (!array_key_exists($memo, self::$invalid)) {
            $r = (new PhoneValidator(null, [], $international ? [] : $countries))->validate($value);
            self::$invalid[$memo] = $r->valid ? null : (string) $r->reason;
        }
        return self::$invalid[$memo];
    }

    /** A value's phone in E.164 form, or null (no number, or one with no country to read it in). */
    private function key(string $value): ?string
    {
        return $this->info($value)[0];
    }

    /**
     * A value's phone in E.164 form (null: no number, or one with no country to read it in) and whether it is a valid
     * number of its code or of one of the search's countries, read once (Normalizer::phone's way: its code, else each of
     * the search's countries in turn, a valid reading first).
     *
     * @return array{0: ?string, 1: bool}
     */
    private function info(string $value): array
    {
        $raw = trim(LocationRelevance::numbersIn(\App\Lib\Harvester\Language\LocaleNumbers::ascii(trim($value)))[0] ?? '');
        if ($raw === '') { return [null, false]; }
        $memo = implode(',', $this->normalizer->regions()) . "\0" . $raw;
        if (count(self::$keys) > 16384) { self::$keys = []; }
        if (!array_key_exists($memo, self::$keys)) {
            $util = \libphonenumber\PhoneNumberUtil::getInstance();
            $compact = preg_replace('/[\s.()\-\/]+/', '', $raw) ?? $raw;
            $international = str_starts_with($compact, '+') || str_starts_with($compact, '00');
            $possible = null;
            $found = [null, false];
            foreach ($international ? ['ZZ'] : ($this->normalizer->regions() !== [] ? $this->normalizer->regions() : ['ZZ']) as $region) {
                try {
                    $n = $util->parse($international ? '+' . ltrim(str_starts_with($compact, '00') ? substr($compact, 2) : $compact, '+') : $raw, $region);
                } catch (\libphonenumber\NumberParseException) {
                    continue;
                }
                if ($util->isValidNumber($n)) { $found = [$util->format($n, \libphonenumber\PhoneNumberFormat::E164), true]; break; }
                if ($possible === null && $util->isPossibleNumber($n)) { $possible = $util->format($n, \libphonenumber\PhoneNumberFormat::E164); }
            }
            self::$keys[$memo] = $found[0] !== null ? $found : [$possible, false];
        }
        return self::$keys[$memo];
    }

    /**
     * Whether min of the number's holders are distinct entities, in two steps:
     * - strong evidence joins rows into one entity, in connected groups: a street address, a website's registrable
     *   domain or an own page in common; the rows whose own site shows the number
     *   ($owners: never counted, never changed) join with each other and link the holders they share evidence with;
     * - then min groups of the holders must be pairwise different by name: no name of one shares a word of 3 characters
     *   or more with, or covers, a name of the other (EntityKeys), a word the dataset's other rows carry often (more than
     *   the generic share of them, and more than its minimum of rows: counted over $tokens less the holders) or one of the
     *   search's words for what a row is left out; and no row of one shares another identity column that agrees with a
     *   row of the other (a company written another way: EntityKeys::otherIdentitiesDiffer, a placeholder
     *   naming nothing). A name made only of common words joins no one by its name and makes no group count.
     * A chain of names that each share a word with the next counts when its far ends differ; a practice linked to each
     * of its practitioners by other evidence is one group. The answer does not depend on the rows' order; the search
     * stops at the first such set. Past PAIR_BUDGET name comparisons the answer is no: the number is left as it is.
     *
     * @param list<DatasetRow> $holders @param list<DatasetRow> $owners
     * @param array<string,int> $tokens name word => how many of the dataset's $total rows carry it
     */
    private function distinctEntities(array $holders, array $owners, array $tokens, int $total): bool
    {
        $inGroup = self::tokenCounts($holders, $this->identityField);
        $others = max(0, $total - count($holders));
        $share = $this->genericShare;
        $minRows = $this->genericMinRows;
        $terms = $this->terms;
        $generic = static function (string $t) use ($tokens, $inGroup, $others, $share, $minRows, $terms): bool {
            if (isset($terms[$t]) || isset($terms[Attribution::singular($t)])) { return true; }
            $n = ($tokens[$t] ?? 0) - ($inGroup[$t] ?? 0);
            return $n > $minRows && $n > $others * $share;
        };
        // Step 1: groups by strong evidence (an index of each piece: linear in the rows).
        $nodes = [];
        foreach ($holders as $r) { $nodes[$r->id] = ['row' => $r, 'holder' => true]; }
        foreach ($owners as $r) { $nodes[$r->id] ??= ['row' => $r, 'holder' => false]; }
        $parent = [];
        foreach (array_keys($nodes) as $id) { $parent[(string) $id] = (string) $id; }
        $find = static function (string $i) use (&$parent): string {
            while ($parent[$i] !== $i) { $parent[$i] = $parent[$parent[$i]]; $i = $parent[$i]; }
            return $i;
        };
        $seen = [];
        foreach ($nodes as $id => $n) {
            $id = (string) $id;
            $keys = $this->evidence($n['row']);
            if (!$n['holder']) { $keys[] = 'own'; }
            foreach ($keys as $k) {
                if (isset($seen[$k])) { $parent[$find($id)] = $find($seen[$k]); } else { $seen[$k] = $id; }
            }
        }
        $groups = [];
        foreach ($nodes as $id => $n) { $groups[$find((string) $id)][] = $n; }
        // Step 2: the groups that hold the number, by their names (a name of common words only names none of them).
        $named = [];
        foreach ($groups as $members) {
            if (array_filter($members, static fn(array $n): bool => $n['holder']) === []) { continue; }
            // A row's name (its core: its common words left out) and its other identity columns (a company, an employer:
            // EntityKeys, a placeholder naming nothing) tell groups apart; a group counts by a name of its own.
            $keys = [];
            $counts = false;
            foreach ($members as $n) {
                $k = $this->nameOf($n['row']);
                if ($k->identity === []) { continue; }
                $hasName = $k->core($generic) !== [];
                if ($hasName || $k->otherIdentities !== []) { $keys[] = [$k, $hasName]; }
                $counts = $counts || $hasName;
            }
            if ($counts) { $named[] = $keys; }
        }
        if (count($named) < $this->min) { return false; }
        $budget = self::PAIR_BUDGET;
        $memo = [];
        $different = static function (int $a, int $b) use ($named, $generic, &$memo, &$budget): bool {
            $k = $a < $b ? "$a,$b" : "$b,$a";
            if (!isset($memo[$k])) {
                $memo[$k] = true;
                foreach ($named[$a] as [$x, $xn]) {
                    foreach ($named[$b] as [$y, $yn]) {
                        $budget--;
                        if (($xn && $yn && ($x->sharedWords($y, $generic) !== [] || $x->identityCompatible($y, $generic)))
                            || (array_intersect_key($x->otherIdentities, $y->otherIdentities) !== [] && !$x->otherIdentitiesDiffer($y))) {
                            $memo[$k] = false;
                            break 2;
                        }
                    }
                }
            }
            return $memo[$k];
        };
        $min = $this->min;
        $count = count($named);
        $grow = static function (array $chosen, int $from) use (&$grow, $count, $min, $different, &$budget): bool {
            if (count($chosen) >= $min) { return true; }
            for ($i = $from; $i < $count; $i++) {
                if ($budget <= 0 || count($chosen) + ($count - $i) < $min) { return false; }
                foreach ($chosen as $x) {
                    if (!$different($x, $i)) { continue 2; }
                }
                if ($grow([...$chosen, $i], $i + 1)) { return true; }
            }
            return false;
        };
        return $grow([], 0);
    }

    /** @param list<DatasetRow> $rows @return array<string,int> name word (3 characters or more) => rows carrying it */
    private static function tokenCounts(array $rows, string $identityField): array
    {
        $out = [];
        foreach ($rows as $r) {
            $name = is_scalar($r->fields[$identityField] ?? null) ? (string) $r->fields[$identityField] : '';
            foreach (IdentityTokens::significant(IdentityTokens::sequence($name)) as $t) { $out[$t] = ($out[$t] ?? 0) + 1; }
        }
        return $out;
    }

    /** The row's name, as its identity's keys (EntityKeys), read once. */
    private function nameOf(DatasetRow $r): EntityKeys
    {
        return $this->names[$r->id] ??= EntityKeys::of($r->fields, $this->schema, $this->normalizer, [], $r->fieldSources);
    }

    /**
     * The row's strong evidence of who it is, as keys two rows share when they are one entity: its website's registrable
     * domain, its own page on a listing host and its street address. Read once. (Its other identity columns are compared
     * with its name, EntityKeys' way.)
     *
     * @return list<string>
     */
    private function evidence(DatasetRow $r): array
    {
        if (isset($this->identities[$r->id])) { return $this->identities[$r->id]; }
        $out = [];
        foreach ($this->websiteFields as $f) {
            $host = is_scalar($r->fields[$f] ?? null) ? $this->normalizer->website((string) $r->fields[$f]) : null;
            if ($host !== null && $host !== '') { $out['d:' . EntityKeys::registrableDomain($host)] = true; }
        }
        foreach ([(string) ($r->source['detail_url'] ?? ''), ...array_map(static fn($s): string => is_array($s) ? (string) ($s['detail_url'] ?? '') : '', $r->sources)] as $l) {
            if ($l !== '') { $out['l:' . self::hostOf(['url' => $l]) . rtrim(strtolower(rawurldecode((string) parse_url($l, PHP_URL_PATH))), '/')] = true; }
        }
        // Where the row stands: its street address (its address columns, a place column whose value reads as one, each
        // source's address: a maps place's), without the words of its own town, region, country and postcode, which
        // many entities share: the search's place, and its place columns that name no street.
        $area = $this->searchPlace;
        $street = [];
        foreach ($this->placeFields as $f) {
            $v = is_scalar($r->fields[$f] ?? null) ? trim((string) $r->fields[$f]) : '';
            if ($v === '') { continue; }
            if (in_array($f, $this->streetFields, true) || self::streetKey($v, $this->searchPlace) !== '') { $street[] = $v; continue; }
            foreach (IdentityTokens::place($v) as $w) { $area[$w] = true; }
        }
        $texts = $street !== [] ? [implode(', ', $street)] : [];
        if (is_string($r->source['address'] ?? null)) { $texts[] = $r->source['address']; }
        foreach ($r->sources as $s) { if (is_array($s) && is_string($s['address'] ?? null)) { $texts[] = $s['address']; } }
        foreach (array_unique($texts) as $t) {
            if (($k = self::streetKey($t, $area)) !== '') { $out['p:' . $k] = true; }
        }
        return $this->identities[$r->id] = array_keys($out);
    }

    /**
     * A street address's words as one key (each once, sorted), its town, region, country ($area, the countries it names)
     * and postcode (a number of 5 digits or more, or of 4 next to a place word) left out: '' unless a house number (1 to 4
     * digits, a letter or two after it) stands with two other words (a town and a postcode are no address).
     *
     * @param array<string,true> $area
     */
    private static function streetKey(string $text, array $area): string
    {
        $words = IdentityTokens::place($text);
        foreach (Countries::standard()->inText($text) as $m) { foreach (explode(' ', (string) $m['name']) as $w) { $area[$w] = true; } }
        $kept = [];
        foreach ($words as $i => $w) {
            if ($w === '' || isset($area[$w]) || preg_match('/^\d{5,}$/', $w) === 1) { continue; }
            if (preg_match('/^\d{4}$/', $w) === 1 && (isset($area[$words[$i - 1] ?? '']) || isset($area[$words[$i + 1] ?? '']))) { continue; }
            $kept[$w] = true;
        }
        $kept = array_keys($kept);
        $house = array_filter($kept, static fn(string $w): bool => preg_match('/^\d{1,4}[a-z]{0,3}$/', $w) === 1);
        $named = array_filter($kept, static fn(string $w): bool => preg_match('/\d/', $w) !== 1);
        if ($house === [] || count($named) < 2) { return ''; }
        sort($kept, SORT_STRING);
        return implode(' ', $kept);
    }

    private static function hostOf(mixed $e): string
    {
        if (!is_array($e)) { return ''; }
        $h = strtolower(trim((string) ($e['host'] ?? '')));
        if ($h === '') { $h = strtolower((string) (parse_url((string) ($e['url'] ?? ''), PHP_URL_HOST) ?: '')); }
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}
