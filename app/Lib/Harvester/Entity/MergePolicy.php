<?php
namespace App\Lib\Harvester\Entity;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\DatasetRow;

/**
 * Merges a candidate's fields into a stored row, field by field:
 * - an empty field takes the incoming value (the field is reported as filled);
 * - an equal value (after normalising for the field's type) adds a confirming source;
 * - a conflicting value: the stored value stays unless the incoming one is now confirmed by
 *   more sources (distinct hosts). Every value stays in `fieldSources`.
 * - a website: the entity's own domain replaces a code host's repository given as its website,
 *   and a repository never replaces an own domain (siteOverRepo()); of two repositories, one
 *   whose owner is named after the entity replaces one that is not (a fork for its original);
 * - a value read with flags (provenance `flags`: field => flags, e.g. possible_premium_relay)
 *   keeps them on its `fieldSources` entry. A flagged value fills an empty field but never
 *   replaces a value seen without flags, and a value seen only flagged gives way to one seen
 *   without them (a relay number loses to a direct one, whatever their support);
 * - a value read only from pages in another language than the search's (their `lang`: Read\PageLanguage)
 *   gives way to one read in the search's language, whatever their support;
 * - a place that holds the stored one and says more ("Wildersgade 10B, 1408 København, Denmark" for "Wildersgade 10B",
 *   "Vesterbrogade 184, 1800 Frederiksberg" for "Frederiksberg") replaces it: the fuller row's address (fullerPlace());
 * - a number, a choice or a yes/no the sources give two values of (3 Michelin stars on one guide, 2 on another: one entity
 *   read twice, Entity\EntityResolver::sameNameInPlace) keeps the value most sources give, as any conflicting value does,
 *   and every source of the column is flagged DISAGREE: the cell says the sources disagree (disagreements()).
 *
 * A practice's row merged into its practitioner's (EntityResolver: the one practitioner on the
 * practice's line) keeps the practitioner's name as the row's name, never the practice's: the
 * practice's name stays in the name's field sources, and goes to a practice column when the
 * schema has one (MatchVocabulary::isPracticeField) and it is empty (personOverPractice()).
 *
 * The row keeps its id, cycle, dedup key and review marks (`reviewState`, `reviewReason`).
 * A row saved before field sources existed gets them from its first `source`.
 *
 * Each value's field source is where that value came from (the parked evidence_gate): the page it
 * was read on (`field_urls`), or a provider's record (`record`: its kind; `field_records` for a
 * value the gate cited to another source of the row), the record's text kept once with the
 * listing in `sources` (`record_text`).
 */
final class MergePolicy
{
    /** @var array<string,string> field name => type */
    private readonly array $types;
    /** @var array<string,true> the website fields (Normalizer::websiteFieldNames) */
    private readonly array $websites;
    private readonly ?string $identityField;
    private readonly ?string $practiceField;
    /** @var array<string, true> the place fields (Normalizer::localityFieldNames) */
    private readonly array $places;
    /**
     * @var array<string, string> the fields of a number, a choice or a yes/no, name => type: neither the name, a contact, a
     *      place, free text, a date nor a price, nor about the record (EntityKeys' `others`)
     */
    private readonly array $valueFields;

    /** The flag every source of a column carries when the sources give it two values (disagreements()). */
    public const DISAGREE = 'sources_disagree';

    /**
     * @param list<string> $languages the search's languages (Read\PageLanguage::ofSearch): a value read only on pages in
     *        another one gives way to one read in them (prefers()); [] when the search names none
     */
    public function __construct(array $schema, private readonly Normalizer $normalizer, private readonly array $languages = [])
    {
        $types = [];
        $practice = null;
        $this->identityField = Normalizer::identityFieldName($schema);
        $this->places = array_fill_keys(Normalizer::localityFieldNames($schema), true);
        $values = [];
        foreach ($schema as $f) {
            [$name, $type, $role] = Normalizer::describe($f);
            if ($name !== '') {
                $types[$name] = $type;
                if ($practice === null && in_array($type, ['', 'string', 'text'], true) && MatchVocabulary::isPracticeField($name)) { $practice = $name; }
                if ($name !== $this->identityField && !isset($this->places[$name]) && $role !== 'meta'
                    && !in_array($type, ['', 'string', 'text', 'phone', 'email', 'url', 'address', 'date', 'price', 'currency'], true)) {
                    $values[$name] = $type;
                }
            }
        }
        $this->types = $types;
        $this->valueFields = $values;
        $this->websites = array_fill_keys(Normalizer::websiteFieldNames($schema), true);
        $this->practiceField = $practice !== $this->identityField ? $practice : null;
    }

    /**
     * A place value that holds the stored one and says more: every place word of $stored is one of $incoming's
     * (IdentityTokens::place, countries and cities in any language one), and $incoming has more ("Wildersgade 10B, 1408
     * København, Denmark" for "Wildersgade 10B"). A value that lists several places (PlaceList) never replaces one.
     */
    private function fullerPlace(string $name, mixed $stored, mixed $incoming): bool
    {
        if (!isset($this->places[$name]) || !is_string($stored) || !is_string($incoming) || PlaceList::severalPlaces($incoming)) {
            return false;
        }
        $s = IdentityTokens::place($stored);
        $i = IdentityTokens::place($incoming);
        return $s !== [] && count(array_unique($i)) > count(array_unique($s)) && IdentityTokens::coverage($i, $s) !== null;
    }

    /**
     * The field sources with every source of a number, choice or yes/no column flagged DISAGREE when its sources (those no
     * keyless flag doubts: EntityKeys::KEYLESS_FLAGS) give two values, compared as EntityKeys compares them (a number as a
     * number: "3" is "3.0"; a yes or a no). The row's value is the one most sources give (prefers()); the cell says the sources
     * disagree, every value stays in its sources.
     *
     * @param array<string, list<array>> $fieldSources
     * @return array<string, list<array>>
     */
    private function disagreements(array $fieldSources): array
    {
        foreach ($this->valueFields as $name => $type) {
            $entries = $fieldSources[$name] ?? [];
            if (count($entries) < 2) { continue; }
            $seen = [];
            foreach ($entries as $e) {
                if (!is_array($e) || self::isEmpty($e['value'] ?? null) || !is_scalar($e['value']) || array_intersect(EntityKeys::KEYLESS_FLAGS, (array) ($e['flags'] ?? [])) !== []) { continue; }
                $v = in_array($type, ['boolean', 'bool'], true)
                    ? (is_bool($e['value']) ? $e['value'] : \App\Lib\Harvester\Read\InlineKeys::booleanValue((string) $e['value']))
                    : EntityKeys::otherValue((string) $e['value']);
                if ($v !== null) { $seen[var_export($v, true)] = true; }
            }
            if (count($seen) < 2) { continue; }
            foreach ($entries as $i => $e) {
                if (is_array($e) && !in_array(self::DISAGREE, (array) ($e['flags'] ?? []), true)) {
                    $fieldSources[$name][$i]['flags'] = [...(array) ($e['flags'] ?? []), self::DISAGREE];
                }
            }
        }
        return $fieldSources;
    }

    /**
     * A practitioner's name over a practice's: when the name field's sources hold a titled name
     * ("Dr. Karim Benali") and a name with no title that is not compatible with it (a practice's,
     * "Lagoon Studio"), the row's name is the titled one, and the practice's name fills an empty
     * practice column. Names compatible with each other (one person written two ways) are left
     * as they are.
     *
     * @param array<string, mixed> $values
     * @param array<string, list<array>> $fieldSources
     * @param list<string> $filled
     */
    private function personOverPractice(array &$values, array $fieldSources, array &$filled): void
    {
        $id = $this->identityField;
        if ($id === null) { return; }
        $person = null;
        $practice = null;
        $names = [$values[$id] ?? null, ...array_map(static fn($e) => is_array($e) ? ($e['value'] ?? null) : null, (array) ($fieldSources[$id] ?? []))];
        $names = array_values(array_unique(array_map('strval', array_filter($names, static fn($v): bool => is_scalar($v) && trim((string) $v) !== ''))));
        foreach ($names as $v) {
            if (IdentityTokens::titled($v)) { $person = $v; break; }
        }
        if ($person === null) { return; }
        $p = new EntityKeys([], IdentityTokens::sequence($person), []);
        foreach ($names as $v) {
            if (!IdentityTokens::titled($v) && !$p->identityCompatible(new EntityKeys([], IdentityTokens::sequence($v), []))) { $practice = $v; break; }
        }
        if ($practice === null) { return; }
        $current = $values[$id] ?? null;
        if (is_scalar($current) && !IdentityTokens::titled((string) $current)) {
            $values[$id] = $person;
        }
        $pf = $this->practiceField;
        if ($pf !== null && self::isEmpty($values[$pf] ?? null)) {
            $values[$pf] = $practice;
            $filled[] = $pf;
        }
    }

    /**
     * @param array{host?:string, url?:string, at?:string, flags?: array<string, list<string>>} $provenance where the candidate was seen,
     *        and the flags its values were read with (field => flags)
     * @param list<string>|null $filled set to the fields that were empty and are now filled
     */
    /** True when every source of the stored value flagged it incomplete (Read\ListCompleteness). */
    private static function onlyIncomplete(array $entries, mixed $stored, string $key, string $type, Normalizer $normalizer): bool
    {
        $same = array_filter($entries, static fn($e): bool => is_array($e) && $normalizer->comparable($type, $e['value'] ?? '') === $key);
        if ($same === []) { return false; }
        foreach ($same as $e) {
            if (!in_array(\App\Lib\Harvester\Read\ListCompleteness::FLAG, (array) ($e['flags'] ?? []), true)) { return false; }
        }
        return true;
    }

    public function merge(DatasetRow $row, array $fields, array $provenance, ?array &$filled = null): DatasetRow
    {
        $seen = self::seen($provenance);
        $flagsOf = is_array($provenance['flags'] ?? null) ? $provenance['flags'] : [];
        $rawOf = is_array($provenance['raw'] ?? null) ? $provenance['raw'] : [];
        $urlOf = is_array($provenance['field_urls'] ?? null) ? $provenance['field_urls'] : [];
        // A value the evidence gate cited to another of the row's sources: whether that one is a provider's record (its kind) or a page ('').
        $recordOf = is_array($provenance['field_records'] ?? null) ? $provenance['field_records'] : [];
        [$fieldSources, $sources] = self::existingSources($row);
        $values = $row->fields;
        $filled = [];
        $notesOwn = [];

        foreach ($fields as $name => $incoming) {
            $name = (string) $name;
            if (self::isEmpty($incoming)) {
                continue;
            }
            $type = $this->types[$name] ?? 'string';
            $key = $this->normalizer->comparable($type, $incoming);
            $entries = $fieldSources[$name] ?? [];
            // The page this value was read from, when it is not the listing (an enrichment's read).
            $at = $seen;
            // A data API record's identity keys are its sighting's (EntityIndex), not each value's.
            if (is_array($at['record'] ?? null)) { unset($at['record']['keys']); }
            if (is_string($urlOf[$name] ?? null) && $urlOf[$name] !== '' && $urlOf[$name] !== $seen['url']) {
                $at = ['url' => $urlOf[$name], 'host' => strtolower((string) (parse_url($urlOf[$name], PHP_URL_HOST) ?: $seen['host']))] + $seen;
                unset($at['record'], $at['expires_at']);   // read on another page than the listing's record
            }
            if (array_key_exists($name, $recordOf)) {
                // A record's expiry (data_api_terms) is its own values': a value cited elsewhere does not carry it.
                if ((string) $recordOf[$name] !== \App\Lib\Engine\Evidence\EvidenceGate::recordKind($at)) { unset($at['expires_at']); }
                if ((string) $recordOf[$name] !== '') { $at['record'] = (string) $recordOf[$name]; } else { unset($at['record']); }
            }
            $already = false;
            foreach ($entries as $i => $e) {
                if (($e['url'] ?? '') === $at['url'] && $this->normalizer->comparable($type, $e['value'] ?? '') === $key) {
                    $already = true;
                    // The record read again gives the value again (data_api_terms): it is kept until its new expiry.
                    if (is_string($at['expires_at'] ?? null) && strcmp($at['expires_at'], (string) ($e['expires_at'] ?? '')) > 0) {
                        $entries[$i]['expires_at'] = $at['expires_at'];
                    }
                    break;
                }
            }
            if (!$already) {
                $flags = array_values(array_unique(array_map('strval', (array) ($flagsOf[$name] ?? []))));
                $raw = is_scalar($rawOf[$name] ?? null) && (string) $rawOf[$name] !== (string) (is_scalar($incoming) ? $incoming : '') ? ['raw' => (string) $rawOf[$name]] : [];
                $entries[] = ['value' => $incoming] + array_diff_key($at, ['detail_url' => true, 'address' => true]) + ($flags !== [] ? ['flags' => $flags] : []) + $raw;
            }
            $fieldSources[$name] = $entries;

            $stored = $values[$name] ?? null;
            $site = self::isEmpty($stored) ? null : $this->siteOverRepo($name, $stored, $incoming, (array) ($flagsOf[$name] ?? []), $this->nameOf($values));
            if (self::isEmpty($stored)) {
                $values[$name] = $incoming;
                $filled[] = $name;
            } elseif ($site !== null) {
                if ($site) { $values[$name] = $incoming; }
            } elseif (!in_array(\App\Lib\Harvester\Read\ListCompleteness::FLAG, (array) ($flagsOf[$name] ?? []), true)
                && self::onlyIncomplete($fieldSources[$name] ?? [], $stored, $this->normalizer->comparable($type, $stored), $type, $this->normalizer)) {
                // A list a listing showed cut short gives way to the whole list read on the entity's own page.
                $values[$name] = $incoming;
                $filled[] = $name;
            } elseif ($this->ownSiteWins($name, $type, $stored, $key, $at, $values, $entries)) {
                // The entity's own site says otherwise than the listings did (primary_sources, parked): its value stands, the
                // listings' stays in the field's sources, and the row notes what it replaced (said in the Log).
                $notesOwn[$name] = ['was' => is_scalar($stored) ? (string) $stored : '', 'url' => (string) ($at['url'] ?? '')];
                $values[$name] = $incoming;
            } elseif ($this->lowerPrice($type, $stored, $incoming, $entries, $key, $values, $fields)) {
                // One offer seen at several prices (variants of one item, one seller): the lowest stands.
                $values[$name] = $incoming;
            } elseif ($this->fullerPlace($name, $stored, $incoming)) {
                $values[$name] = $incoming;
            } elseif ($this->normalizer->comparable($type, $stored) !== $key && !$this->isPrice($type, $stored, $incoming) && $this->prefers($entries, $type, $key, $this->normalizer->comparable($type, $stored))) {
                $values[$name] = $incoming;
            }
        }
        $fieldSources = $this->disagreements($fieldSources);

        // A gap fill, a detail read or a reveal read the entity's own pages: their values are recorded, but
        // they are no listing the entity was seen on.
        if (!in_array($seen['via'] ?? '', ['fill', 'detail', 'reveal'], true)) {
            $sources = array_values($sources);
            $at = array_search($seen['url'], array_column($sources, 'url'), true);
            if ($at === false) {
                // A provider's record keeps its text with its source, so its values stay checkable (evidence_gate).
                $sources[] = $seen + (is_string($provenance['record_text'] ?? null) && $provenance['record_text'] !== '' ? ['record_text' => $provenance['record_text']] : []);
            } elseif (isset($seen['detail_url']) && empty($sources[$at]['detail_url'])) {
                // Seen again on that listing, now with the entity's own page there.
                $sources[$at]['detail_url'] = $seen['detail_url'];
            }
            // A data API's record read again (data_api_terms): its new text and expiry, as it now says.
            if ($at !== false && is_string($seen['expires_at'] ?? null) && strcmp($seen['expires_at'], (string) ($sources[$at]['expires_at'] ?? '')) > 0) {
                $sources[$at]['expires_at'] = $seen['expires_at'];
                unset($sources[$at]['expired']);
                if (is_string($provenance['record_text'] ?? null) && $provenance['record_text'] !== '') { $sources[$at]['record_text'] = $provenance['record_text']; }
            }
        }

        $this->personOverPractice($values, $fieldSources, $filled);
        return $row->with([
            'fields' => $values,
            'fieldSources' => $fieldSources,
            'sources' => $sources,
            'updatedAt' => $seen['at'],
        ] + ($notesOwn !== [] ? ['notes' => ['own_site' => $notesOwn + (array) ($row->notes['own_site'] ?? [])] + $row->notes] : []));
    }

    /**
     * The value read on the entity's own site replaces one read only elsewhere (primary_sources, parked): a listing or an
     * aggregator writes an entity's dates, place or contact from someone else's page; its own site is the authority. Only a
     * value the own site gave (the page's host is the row's website's), against a stored value no own-site page gave; never
     * the identity or a website.
     *
     * @param array<string, mixed> $at where the incoming value was read
     * @param array<string, mixed> $values the row's values
     * @param list<array<string, mixed>> $entries the field's sources, the incoming one included
     */
    private function ownSiteWins(string $name, string $type, mixed $stored, string $key, array $at, array $values, array $entries): bool
    {
        if (!\App\Lib\Harvester\Parked::on(self::PRIMARY_SWITCH) || $name === $this->identityField || isset($this->websites[$name])) { return false; }
        if ($this->normalizer->comparable($type, $stored) === $key) { return false; }
        $own = $this->ownHost($values);
        $host = strtolower((string) (parse_url((string) ($at['url'] ?? ''), PHP_URL_HOST) ?: ''));
        if ($own === '' || self::bareHost($host) !== $own) { return false; }
        $storedKey = $this->normalizer->comparable($type, $stored);
        foreach ($entries as $e) {
            // A stored value its own site gave too stands: the own site gave both, nothing to prefer.
            if (is_array($e) && $this->normalizer->comparable($type, $e['value'] ?? '') === $storedKey
                && self::bareHost(strtolower((string) (parse_url((string) ($e['url'] ?? ''), PHP_URL_HOST) ?: ''))) === $own) { return false; }
        }
        return true;
    }

    /** The parked change that makes an entity's own site the authority for its values (app/Config/parked.json). */
    public const PRIMARY_SWITCH = 'primary_sources';

    /** The host of the row's website (its own site), bare; '' when it has none. @param array<string, mixed> $values */
    private function ownHost(array $values): string
    {
        foreach (array_keys($this->websites) as $w) {
            $v = is_scalar($values[$w] ?? null) ? trim((string) $values[$w]) : '';
            if ($v === '') { continue; }
            $h = strtolower((string) parse_url(preg_match('#^https?://#i', $v) === 1 ? $v : 'http://' . $v, PHP_URL_HOST));
            if ($h !== '') { return self::bareHost($h); }
        }
        return '';
    }

    private static function bareHost(string $host): string
    {
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /**
     * Fold a whole stored row into $keep, the way merge() folds a listing: every value $other was
     * seen with joins $keep's field sources (none is ever discarded), an empty field takes
     * $other's value, a conflicting one changes only when the other value is now backed by more
     * hosts, and $other's listings join $keep's sources. $keep keeps its id, cycle, dedup key and
     * marks; its notes are the caller's.
     *
     * @param list<string>|null $filled set to the fields that were empty and are now filled
     */
    public function absorb(DatasetRow $keep, DatasetRow $other, ?array &$filled = null): DatasetRow
    {
        [$fieldSources, $sources] = self::existingSources($keep);
        [$otherFieldSources, $otherSources] = self::existingSources($other);
        $values = $keep->fields;
        $filled = [];

        foreach ($otherFieldSources as $name => $incoming) {
            $name = (string) $name;
            $type = $this->types[$name] ?? 'string';
            $entries = $fieldSources[$name] ?? [];
            foreach ((array) $incoming as $e) {
                if (!is_array($e) || self::isEmpty($e['value'] ?? null)) { continue; }
                $key = $this->normalizer->comparable($type, $e['value']);
                foreach ($entries as $have) {
                    if (($have['url'] ?? '') === ($e['url'] ?? '') && $this->normalizer->comparable($type, $have['value'] ?? '') === $key) { continue 2; }
                }
                $entries[] = $e;
            }
            $fieldSources[$name] = $entries;
        }
        foreach ($other->fields as $name => $v) {
            $name = (string) $name;
            if (self::isEmpty($v)) { continue; }
            $type = $this->types[$name] ?? 'string';
            $stored = $values[$name] ?? null;
            if (self::isEmpty($stored)) {
                $values[$name] = $v;
                $filled[] = $name;
                continue;
            }
            $entries = $fieldSources[$name] ?? [];
            $key = $this->normalizer->comparable($type, $v);
            $site = $this->siteOverRepo($name, $stored, $v, $this->flagsOf((array) ($otherFieldSources[$name] ?? []), $v, $type), $this->nameOf($values));
            if ($site !== null) {
                if ($site) { $values[$name] = $v; }
            } elseif ($this->lowerPrice($type, $stored, $v, $entries, $key, $values, $other->fields)) {
                $values[$name] = $v;
            } elseif ($this->fullerPlace($name, $stored, $v)) {
                $values[$name] = $v;
            } elseif ($this->normalizer->comparable($type, $stored) !== $key && !$this->isPrice($type, $stored, $v) && $this->prefers($entries, $type, $key, $this->normalizer->comparable($type, $stored))) {
                $values[$name] = $v;
            }
        }
        $fieldSources = $this->disagreements($fieldSources);

        $sources = array_values($sources);
        foreach ($otherSources as $s) {
            $at = array_search($s['url'] ?? '', array_column($sources, 'url'), true);
            if ($at === false) {
                $sources[] = $s;
            } elseif (!empty($s['detail_url']) && empty($sources[$at]['detail_url'])) {
                $sources[$at]['detail_url'] = $s['detail_url'];
            }
        }

        $this->personOverPractice($values, $fieldSources, $filled);
        $at = max((string) ($keep->updatedAt ?? ''), (string) ($other->updatedAt ?? '')) ?: gmdate('Y-m-d\TH:i:s\Z', Clock::now());
        return $keep->with([
            'fields' => $values,
            'fieldSources' => $fieldSources,
            'sources' => $sources,
            'qualityScore' => max($keep->qualityScore, $other->qualityScore),
            'updatedAt' => $at,
        ]);
    }

    /**
     * The order of an entity's own site and a code host's repository in a website field: true
     * when $incoming replaces $stored (an own domain, not seen only flagged, over a repository; a
     * repository whose owner is named after the entity over one whose owner is not: the original
     * over a fork), false when $stored stays whatever backs $incoming (an own domain over a
     * repository), null when neither is a repository or both are alike (the usual rules decide).
     *
     * @param list<string> $incomingFlags the flags $incoming was read with (all its sources had)
     */
    private function siteOverRepo(string $field, mixed $stored, mixed $incoming, array $incomingFlags, string $entityName): ?bool
    {
        if (!isset($this->websites[$field]) || !is_scalar($stored) || !is_scalar($incoming)) {
            return null;
        }
        $storedRepo = \App\Lib\Harvester\Attribution\OwnWebsite::onCodeHost((string) $stored);
        $incomingRepo = \App\Lib\Harvester\Attribution\OwnWebsite::onCodeHost((string) $incoming);
        if ($storedRepo && !$incomingRepo) {
            return array_intersect(EntityKeys::KEYLESS_FLAGS, $incomingFlags) === [];
        }
        if (!$storedRepo && $incomingRepo) {
            return false;
        }
        if ($storedRepo && $incomingRepo && $entityName !== '') {
            $ownerNamed = static function (mixed $url) use ($entityName): bool {
                $r = \App\Lib\Harvester\Attribution\OwnWebsite::repository((string) $url);
                return $r !== null && \App\Lib\Harvester\Attribution\OwnWebsite::repositoryNamedAfter(['root' => $r['root'], 'owner' => $r['owner'], 'repo' => ''], $entityName);
            };
            [$a, $b] = [$ownerNamed($stored), $ownerNamed($incoming)];
            if ($a !== $b) {
                return $b;
            }
        }
        return null;
    }

    /**
     * The flags a value was seen with, when every source of it carries some (a value one source
     * saw plainly has none).
     *
     * @param list<array> $entries a field's sources
     * @return list<string>
     */
    private function flagsOf(array $entries, mixed $value, string $type): array
    {
        $key = $this->normalizer->comparable($type, $value);
        $flags = [];
        foreach ($entries as $e) {
            if (!is_array($e) || $this->normalizer->comparable($type, $e['value'] ?? '') !== $key) { continue; }
            if (empty($e['flags'])) { return []; }
            $flags = [...$flags, ...array_map('strval', (array) $e['flags'])];
        }
        return array_values(array_unique($flags));
    }

    /** The entity's name among the row's values ('' when none). @param array<string,mixed> $values */
    private function nameOf(array $values): string
    {
        $v = $this->identityField !== null ? ($values[$this->identityField] ?? null) : null;
        return is_scalar($v) ? (string) $v : '';
    }

    /** Both values are amounts of a price column. */
    private function isPrice(string $type, mixed $stored, mixed $incoming): bool
    {
        return $type === 'price' && is_scalar($stored) && is_scalar($incoming)
            && \App\Lib\Harvester\Validators\RuleValidator::number((string) $stored) !== null && \App\Lib\Harvester\Validators\RuleValidator::number((string) $incoming) !== null;
    }

    /**
     * True when an incoming price is to replace the stored one: both are amounts, in one currency
     * (the rows' currency columns agree or neither names one), the incoming one is lower, and it is
     * not seen only with doubting flags while the stored one is not. An offer seen at several prices
     * keeps the lowest; every price stays in its sources.
     *
     * @param array<string, mixed> $values the row's values @param array<string, mixed> $incomingFields the other side's
     */
    private function lowerPrice(string $type, mixed $stored, mixed $incoming, array $entries, string $key, array $values, array $incomingFields): bool
    {
        if (!$this->isPrice($type, $stored, $incoming)) { return false; }
        foreach ($this->types as $f => $t) {
            if ($t !== 'currency' && strtolower($f) !== 'currency') { continue; }
            $a = is_scalar($values[$f] ?? null) ? mb_strtolower(trim((string) $values[$f])) : '';
            $b = is_scalar($incomingFields[$f] ?? null) ? mb_strtolower(trim((string) $incomingFields[$f])) : '';
            if ($a !== '' && $b !== '' && $a !== $b) { return false; }
        }
        $new = \App\Lib\Harvester\Validators\RuleValidator::number((string) $incoming);
        $old = \App\Lib\Harvester\Validators\RuleValidator::number((string) $stored);
        if ($new >= $old) { return false; }
        $storedKey = $this->normalizer->comparable($type, $stored);
        return !$this->flaggedOnly($entries, $type, $key) || $this->flaggedOnly($entries, $type, $storedKey);
    }

    /**
     * True when the value keyed $key is to replace the stored one ($stored): a value seen only
     * with flags never replaces one seen without them, and gives way to one; else the value backed
     * by more sources wins.
     */
    private function prefers(array $entries, string $type, string $key, string $stored): bool
    {
        $flagged = $this->flaggedOnly($entries, $type, $key);
        $storedFlagged = $this->flaggedOnly($entries, $type, $stored);
        if ($flagged !== $storedFlagged) {
            return $storedFlagged;
        }
        // A value read only from pages in another language than the search's gives way to one read in it.
        $other = $this->otherLanguageOnly($entries, $type, $key);
        $storedOther = $this->otherLanguageOnly($entries, $type, $stored);
        if ($other !== $storedOther) {
            return $storedOther;
        }
        return $this->support($entries, $type, $key) > $this->support($entries, $type, $stored);
    }

    /**
     * True when every source of the value keyed $key was a page in another language than the
     * search's: its `lang` (the reader noted it, Read\PageLanguage), or, for a value stored before
     * such notes, a page whose address names a language that is none of the search's ("/es/blog/...").
     * None: false.
     */
    private function otherLanguageOnly(array $entries, string $type, string $key): bool
    {
        $any = false;
        foreach ($entries as $e) {
            if (is_array($e) && $this->normalizer->comparable($type, $e['value'] ?? '') === $key) {
                $lang = is_string($e['lang'] ?? null) && $e['lang'] !== '' ? $e['lang']
                    : ($this->languages !== [] ? \App\Lib\Harvester\Read\PageLanguage::ofAddress((string) ($e['url'] ?? '')) : null);
                if ($lang === null || in_array($lang, $this->languages, true)) {
                    return false;
                }
                $any = true;
            }
        }
        return $any;
    }

    /** True when every source of the value keyed $key carries flags that doubt it (none: false; DISAGREE doubts no one value). */
    private function flaggedOnly(array $entries, string $type, string $key): bool
    {
        $any = false;
        foreach ($entries as $e) {
            if (is_array($e) && $this->normalizer->comparable($type, $e['value'] ?? '') === $key) {
                if (array_diff((array) ($e['flags'] ?? []), [self::DISAGREE]) === []) {
                    return false;
                }
                $any = true;
            }
        }
        return $any;
    }

    /** How many distinct hosts (else urls) back a value; a source that saw it only with a keyless flag (a possible relay, unverified, shared) backs nothing. */
    private function support(array $entries, string $type, string $key): int
    {
        $by = [];
        foreach ($entries as $e) {
            if ($this->normalizer->comparable($type, $e['value'] ?? '') === $key && array_intersect(EntityKeys::KEYLESS_FLAGS, (array) ($e['flags'] ?? [])) === []) {
                $host = (string) ($e['host'] ?? '');
                $by[$host !== '' ? $host : (string) ($e['url'] ?? '')] = true;
            }
        }
        return count($by);
    }

    /**
     * The row's field and listing sources; a row saved before they existed gets them from its
     * first `source`.
     *
     * @return array{0: array<string, list<array{value:mixed, host:string, url:string, at:string}>>, 1: list<array{host:string, url:string, at:string}>}
     */
    private static function existingSources(DatasetRow $row): array
    {
        $fieldSources = $row->fieldSources;
        $sources = $row->sources;
        $first = self::seen($row->source + ['at' => (string) ($row->source['at'] ?? $row->updatedAt ?? '')]);
        if ($fieldSources === []) {
            foreach ($row->fields as $name => $v) {
                if (!self::isEmpty($v)) {
                    $fieldSources[(string) $name] = [['value' => $v] + $first];
                }
            }
        }
        if ($sources === [] && ($first['host'] !== '' || $first['url'] !== '')) {
            $sources = [$first];
        }
        return [$fieldSources, $sources];
    }

    /**
     * Where a value was seen. `via` (how it was read, e.g. fill), `read_via` (learned-recipe: a
     * layout's learned recipe read the page, no LLM call), `detail_url` (the entity's
     * own page on that listing), `address` (the address that listing gave: locality
     * evidence, never a field value), `lang` (the page is in another language than the
     * search's: Read\PageLanguage) and `record` (the values came from a provider's record, a
     * Maps place or a Jobs posting, not a page: its kind; evidence_gate) are kept when given.
     *
     * @return array{host:string, url:string, at:string, via?:string, read_via?:string, detail_url?:string, address?:string, lang?:string, record?:string}
     */
    private static function seen(array $p): array
    {
        $url = (string) ($p['url'] ?? '');
        $host = strtolower((string) ($p['host'] ?? ''));
        if ($host === '' && $url !== '') {
            $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        }
        $at = (string) ($p['at'] ?? '');
        $out = ['host' => $host, 'url' => $url, 'at' => $at !== '' ? $at : gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
        // expires_at: a data API record's values' expiry (data_api_terms; Engine\DataApi\ValueExpiry), only ever set with it on.
        foreach (['via', 'read_via', 'detail_url', 'address', 'lang', 'record', 'expires_at'] as $k) {
            if (is_string($p[$k] ?? null) && $p[$k] !== '') {
                $out[$k] = $p[$k];
            }
        }
        // A data API's record (its api, id, version, keys) names its values' source on a merge too, as on an insert, so their
        // expiry knows its API's terms (the parked data_api_terms; off, a merge's values name no record, as before).
        if (is_array($p['record'] ?? null) && is_string($p['record']['api'] ?? null) && \App\Lib\Engine\DataApi\ApiTerms::on()) {
            $out['record'] = array_intersect_key($p['record'], ['api' => true, 'id' => true, 'version' => true, 'keys' => true]);
        }
        return $out;
    }

    private static function isEmpty(mixed $v): bool
    {
        return $v === null || $v === [] || (is_string($v) && trim($v) === '');
    }
}
