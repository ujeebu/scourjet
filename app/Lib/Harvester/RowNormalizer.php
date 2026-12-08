<?php
namespace App\Lib\Harvester;

use App\Lib\Harvester\Attribution\OwnWebsite;
use App\Lib\Harvester\Entity\{Countries, NameMarks, Normalizer};
use App\Lib\Harvester\Read\EntityLink;
use App\Lib\Harvester\Validators\{EntityCount, MaskedValue, PriceBasis};
use App\Lib\Harvester\Validators\RelativeDate;
use App\Lib\Harvester\Validators\RequestRanges;
use App\Lib\Harvester\Validators\RuleBreaker;
use App\Lib\Harvester\Validators\RuleValidator;
use App\Lib\Harvester\Validators\ValidationResult;
use App\Lib\Harvester\Validators\Validator;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Lib\Harvester\Validators\ValueCleaner;

final class RowNormalizer
{
    private const WEIGHTS = ['high' => 3, 'med' => 2, 'low' => 1];

    /** Field types with a validator of their own (normalized before a field's rules are checked). */
    private const TYPED = ['phone', 'url', 'email'];

    public function __construct(
        private readonly JobConfig $config,
        private readonly ValidatorRegistry $validators,
    ) {}

    /** @var array<string, array<string,mixed>>|null the rules that come from the request (RequestRanges), per field */
    private ?array $ranges = null;

    /** @return array<string, array<string,mixed>> */
    private function ranges(): array
    {
        return $this->ranges ??= RequestRanges::of($this->config->objective(), $this->config->schema(), (array) ($this->config->sources()['constraints'] ?? []));
    }

    /**
     * Whether a row counts toward the search's row limit: a confirmed row the pass end keeps. A
     * row whose known value falls outside a range the request names (cut when its page confirms
     * the value, flagged unconfirmed when not) or that the row judge found off the request's
     * subject (Judge\SubjectCheck, cut at the pass end) does not, nor does a thin row (its name
     * and links only) before its wanted columns were tried, nor (parked: condition_columns) a row
     * that leaves a condition the request requires unanswered or answers it against, nor a row the
     * pass end cuts as another item than the one the request names (otherItem).
     */
    public function countsTowardLimit(Row $row): bool
    {
        if ((($row->provenance['subject'] ?? [])['class'] ?? null) === 'off') { return false; }
        if ($this->otherItem(self::asStored($row))) { return false; }
        $types = [];
        foreach ($this->config->schema() as $f) { $types[$f->name] = $f->type; }
        // A row in hand was read now: a date it writes relative to that ("4 days ago") is read from now (RelativeDate).
        if (RequestRanges::outside($row->data, $this->ranges(), $types, RelativeDate::readNow($row->data)) !== null) { return false; }
        // A condition the request requires of every row (parked: condition_columns) unanswered, or answered against it:
        // the row does not count yet; its own page is read for it (Validators\RequestConditions).
        $conditions = \App\Lib\Harvester\Validators\RequestConditions::of($this->config->schema());
        if ($conditions !== [] && (\App\Lib\Harvester\Validators\RequestConditions::unknown($row->data, (array) ($row->provenance['flags'] ?? []), $conditions) !== []
            || \App\Lib\Harvester\Validators\RequestConditions::unmet($row->data, $conditions) !== [])) { return false; }
        // Engine v2 with judged samples: a row whose value for a requested range is unknown counts once a read settles it.
        if ($this->unknownWaits && $this->rangeUnknown($row->data, RelativeDate::readNow($row->data))) { return false; }
        // A row with only its name and links counts once its wanted columns were tried on its own page (Service\KeptRows).
        return !\App\Lib\Harvester\Service\KeptRows::thin($row->data, $this->config->schema());
    }

    /** Engine v2 with judged samples (waitForUnknownRanges): a row whose value for a requested range is unknown does not count yet. */
    private bool $unknownWaits = false;

    /**
     * Engine v2 with judged samples (the parked source_samples): a step reads only its sample's detail pages before the
     * sample is judged, so its other rows' values for a requested range stay unknown for a while; such a row counts toward
     * the row target once a fill or a detail read settles it inside (a row still unknown at the pass end stays in the table
     * marked not confirmed, its own page read for it). Off (the default), a row whose value is unknown counts as before.
     */
    public function waitForUnknownRanges(bool $on): void
    {
        $this->unknownWaits = $on;
    }

    /**
     * Engine v2 (Campaign\PassTally::recheckSaved): whether a stored row's values, as a fill or a detail read saved them,
     * count toward the row target: none falls outside a range the request names, no condition it requires (parked:
     * condition_columns) is left open or answered against it on the row's pages (RequestConditions::standing), it is the
     * item the request names (otherItem: a detail read that shows its address in another city uncounts it), and, with
     * unknown ranges waiting, none of its requested ranges' values is unknown. The subject verdict and the thin rule are the
     * tally's.
     */
    public function storedCounts(\App\Lib\Harvester\Domain\DatasetRow $row): bool
    {
        if (RequestRanges::outside($row->fields, $this->ranges(), $this->types(), RelativeDate::readTimes($row)) !== null) { return false; }
        if ($this->otherItem($row)) { return false; }
        $conditions = \App\Lib\Harvester\Validators\RequestConditions::of($this->config->schema());
        if ($conditions !== []) {
            foreach (\App\Lib\Harvester\Validators\RequestConditions::standing($row, $conditions, $this->config->schema()) as $standing) {
                if ($standing['state'] !== \App\Lib\Harvester\Validators\RequestConditions::MET) { return false; }
            }
        }
        return !($this->unknownWaits && $this->rangeUnknown($row->fields, RelativeDate::readTimes($row)));
    }

    /**
     * Engine v2: whether a stored row fails the request's own checks on what it shows (Engine\Run\StepValue: such a row is
     * worth nothing to its source): a value outside a range the request names, or a condition it requires that the row's
     * own pages answer against it. A value still unknown fails nothing.
     */
    public function failsRequest(\App\Lib\Harvester\Domain\DatasetRow $row): bool
    {
        if (RequestRanges::outside($row->fields, $this->ranges(), $this->types(), RelativeDate::readTimes($row)) !== null) { return true; }
        $conditions = \App\Lib\Harvester\Validators\RequestConditions::of($this->config->schema());
        if ($conditions === []) { return false; }
        return in_array(\App\Lib\Harvester\Validators\RequestConditions::UNMET,
            array_column(\App\Lib\Harvester\Validators\RequestConditions::standing($row, $conditions, $this->config->schema()), 'state'), true);
    }

    /**
     * Whether a row in hand fails one of the request's checks on its own values: the row judge found it off the request's
     * subject, the pass end would cut it as another item, a value falls outside a range the request names, or a condition it
     * requires is answered against it (failsRequest). A value still unknown, or a thin row, fails nothing: it waits.
     */
    public function failsChecks(Row $row): bool
    {
        if ((($row->provenance['subject'] ?? [])['class'] ?? null) === 'off') { return true; }
        $stored = self::asStored($row);
        return $this->otherItem($stored) || $this->failsRequest($stored);
    }

    /** @var \App\Lib\Harvester\Service\ItemMatch|false|null the request's item verdict, false when it names none (null: not read yet) */
    private \App\Lib\Harvester\Service\ItemMatch|false|null $itemMatch = null;

    /**
     * Whether the pass end cuts the row as another item than the one the request names (Service\ItemMatch, the item cut's
     * own verdict, as a pass reads it: no saved page, no other row): another condition, a recurring price, another model
     * named by its link, a qualifier confirmed as another item's, a place qualifier whose place the row names elsewhere
     * ("outside Lisbon"). Such a row counts toward no row limit, so the pass reads on to replace it. A row the request
     * names no item for, or whose qualifiers are unknown, is no other item.
     */
    private function otherItem(\App\Lib\Harvester\Domain\DatasetRow $row): bool
    {
        if ($this->itemMatch === null) {
            $this->itemMatch = \App\Lib\Harvester\Service\ItemMatch::forPass($this->config->sources(), $this->config->schema(), $this->config->objective()) ?? false;
        }
        return $this->itemMatch !== false && $this->itemMatch->verdict($row)['other'] !== null;
    }

    /**
     * A row as read, in the form the pass end reads a stored one: each value seen once on its page, now, with the flags
     * the reading gave it (a value flagged as not the entity's own is no confirmed qualifier), its provenance as its source.
     */
    private static function asStored(Row $row): \App\Lib\Harvester\Domain\DatasetRow
    {
        $seen = [];
        $now = gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now());
        foreach ($row->data as $f => $v) {
            if ($v === null || $v === '' || is_array($v)) { continue; }
            $seen[(string) $f] = [['value' => $v, 'flags' => array_values((array) ($row->provenance['flags'][$f] ?? [])), 'at' => $now]];
        }
        return new \App\Lib\Harvester\Domain\DatasetRow('', '', 0, $row->data, $row->provenance, [], 0, 'pending', null, '', $seen, [$row->provenance]);
    }

    /** @var ?array<string, string> field => type */
    private ?array $types = null;

    /** @return array<string, string> */
    private function types(): array
    {
        if ($this->types === null) {
            $this->types = [];
            foreach ($this->config->schema() as $f) { $this->types[$f->name] = $f->type; }
        }
        return $this->types;
    }

    /**
     * A requested range's value the row does not give (RequestRanges::unknown, its name's own year counting).
     * @param array<string,mixed> $fields @param array<string,int> $readAt field => when its value was read
     */
    private function rangeUnknown(array $fields, array $readAt = []): bool
    {
        $ranges = $this->ranges();
        if ($ranges === []) { return false; }
        $identity = '';
        foreach ($this->config->schema() as $f) {
            if ($f->role === 'identity') { $identity = is_scalar($fields[$f->name] ?? null) ? (string) $fields[$f->name] : ''; break; }
        }
        return RequestRanges::unknown($fields, $ranges, $identity, $readAt) !== [];
    }

    private ?RuleBreaker $breaker = null;

    /** The pass's circuit breaker of the field rules (Validators\RuleBreaker): a rule it switched off checks no value. */
    public function breaker(): RuleBreaker
    {
        return $this->breaker ??= new RuleBreaker();
    }

    /**
     * The fields of one extracted entry whose rules alone reject its value (its type's own
     * validator accepts it), each value counted by the breaker. The entry is not normalized.
     *
     * @param array<string,mixed> $raw @param array<string,mixed> $provenance
     * @return list<string>
     */
    public function ruleRejections(array $raw, array $provenance = []): array
    {
        [$region, $elsewhere] = $this->places($provenance);
        $out = [];
        foreach ($this->config->schema() as $field) {
            $value = $raw[$field->name] ?? null;
            $checks = RequestRanges::checks($field->rules, $this->ranges()[$field->name] ?? []);
            if ($value === null || $value === '' || $checks === [] || $this->breaker()->isOff($field->name)) { continue; }
            $rejected = false;
            if (!$this->ruleValidator($field, $region, $elsewhere, $checks)->validate($value, $raw)->valid) {
                $typed = $this->validators->resolve($field->validator, $region !== '' ? $region : null, $elsewhere);
                $rejected = $typed === null || $typed->validate($value, $raw)->valid;
            }
            $this->breaker()->seen($field->name, $checks, $rejected);
            if ($rejected) { $out[] = $field->name; }
        }
        return $out;
    }

    /**
     * The search's country (ISO2) for local phone forms, and the countries the page places itself
     * in (its own address's countries and its host's country-code domain).
     *
     * @return array{0: string, 1: list<string>}
     */
    private function places(array $provenance): array
    {
        $regions = Normalizer::regionsFrom($this->config->sources()['serp_location'] ?? null);
        $region = count($regions) === 1 ? $regions[0] : '';
        $elsewhere = array_values(array_map('strval', (array) ($provenance['page_countries'] ?? [])));
        $hostCountry = Countries::standard()->ofHost((string) (parse_url((string) ($provenance['url'] ?? ''), PHP_URL_HOST) ?: ''));
        if ($hostCountry !== null) { $elsewhere[] = $hostCountry; }
        return [$region, $elsewhere];
    }

    /** @param array<string,mixed> $raw @param array<string,mixed> $provenance */
    public function normalize(array $raw, array $provenance = []): Row
    {
        // The search's languages read its numbers and dates ("1.250", "25 mai 2027": Language\ValueLocale).
        \App\Lib\Harvester\Language\ValueLocale::forSearch($this->config->sources());
        $data = [];
        $missing = [];
        $reqTotal = 0;   $reqPresent = 0;   // weighted completeness over REQUIRED fields
        $anyTotal = 0;   $anyPresent = 0;   // fallback when no required fields exist

        // The search's country (ISO2) for local phone forms: a country name or code, as the
        // entity normalizer reads it; none when the location names no single country.
        $regions = Normalizer::regionsFrom($this->config->sources()['serp_location'] ?? null);
        $region = count($regions) === 1 ? $regions[0] : '';
        // What the page itself says about where it is: its own address's countries (the
        // discoverer's page_countries) and its host's country-code domain. A phone never takes the
        // search's country when these name another one (Validators\PhoneValidator).
        $elsewhere = array_values(array_map('strval', (array) ($provenance['page_countries'] ?? [])));
        $hostCountry = Countries::standard()->ofHost((string) (parse_url((string) ($provenance['url'] ?? ''), PHP_URL_HOST) ?: ''));
        if ($hostCountry !== null) { $elsewhere[] = $hostCountry; }

        // Promote a captured external detail link into an empty url/website field. The extractor
        // records each entity's own-page link in provenance.detail_url; when it points to a
        // DIFFERENT host than the source listing, that link IS the entity's site — so use it to
        // satisfy a url/website field rather than dropping the row for "missing required website".
        // Same-host links are directory profiles (not the entity's own site), so we skip them.
        // No network cost — the link is already in hand. Generalizes to any objective with a
        // url/website field sourced from articles/roundups that link out to each entity.
        $detail = trim((string) ($provenance['detail_url'] ?? ''));
        if ($detail !== '' && preg_match('#^https?://#i', $detail)) {
            $srcHost = strtolower((string) (parse_url((string) ($provenance['url'] ?? ''), PHP_URL_HOST) ?: ''));
            $dstHost = strtolower((string) (parse_url($detail, PHP_URL_HOST) ?: ''));
            if ($dstHost !== '' && $dstHost !== $srcHost) {
                // Only into a website: a link to the entry's own page (a product, a paper, a channel) is
                // taken only from what shows the page is the entry's own (Read\EntityLink), never from
                // the link the reader gave next to it (a video's page for its channel, a show's site).
                $websites = Normalizer::websiteFieldNames($this->config->schema());
                foreach ($this->config->schema() as $f) {
                    $looksUrl = in_array($f->name, $websites, true) || ($f->type !== 'url' && in_array(strtolower($f->name), ['website', 'site', 'homepage'], true));
                    if ($looksUrl && (string) ($raw[$f->name] ?? '') === '') {
                        $raw[$f->name] = $detail;
                        break;
                    }
                }
            }
        }

        // A website field holds the entity's own site: a directory or booking profile, a social
        // link (kept in a social column when the schema has one), a maps or share link is not
        // (Attribution\OwnWebsite). What was taken out is noted in the provenance.
        [$raw, $notOwn] = OwnWebsite::apply($raw, $this->config->schema());
        if ($notOwn !== []) { $provenance['not_own_site'] = $notOwn; }
        // A link to the entry's own page (Read\EntityLink) is a page of the entry: a site's home page
        // (a show's own site, a platform's front page) is none.
        $link = EntityLink::field($this->config->schema());
        if ($link !== null && is_string($raw[$link] ?? null) && trim($raw[$link]) !== '' && OwnWebsite::isHomePage($raw[$link]) && Strictness::on('own_website')) {
            $provenance['not_own_page'][$link] = ['value' => trim($raw[$link]), 'reason' => 'home_page'];
            unset($raw[$link]);
        }

        // Each value as its column's type holds it (Validators\ValueCleaner): a url without its tracking
        // parameters, the entity's own-page link without a trailing sub-page, a number column's number.
        // The page's text stays in the field source (raw); a number column's value that holds no number is no value.
        $written = [];
        $identity = Normalizer::identityFieldName($this->config->schema());
        foreach ($this->config->schema() as $field) {
            $value = $raw[$field->name] ?? null;
            if (!is_scalar($value) || trim((string) $value) === '') { continue; }
            $text = trim((string) $value);
            // The name without its page's markup and notes ("**Noma**", "Kadeau _- ny_": Entity\NameMarks), the page's text kept
            // in its field source. Cleaned first: a bold name is no masked one.
            if ($field->name === $identity && in_array(strtolower($field->type), ['', 'string', 'text'], true)
                && ($name = NameMarks::strip($text)) !== $text && $name !== '') {
                $raw[$field->name] = $name;
                $written[$field->name] = $text;
                $text = $name;
            }
            $clean = $text;
            // A value the page shows in place of the real one (a teaser's "2125200xxxx0", a name cut to "CABINET DENTAIRE RA...",
            // "login to view": Validators\MaskedValue) is never kept as a value. The identity stays for the row to be cut by
            // (PassRowWriter: "the page hides this value"); any other is taken out, noted in the provenance.
            if (Strictness::on('masked_value') && ($why = MaskedValue::why($text, $field->type, $field->name === $identity)) !== null) {
                $provenance['masked'][$field->name] = ['value' => $text, 'why' => $why];
                if ($field->name === $identity) {
                    $provenance['masked_identity'] = true;
                    continue;
                }
                unset($raw[$field->name]);
                continue;
            }
            // A phone that is no valid number (a directory's number cut short, a fragment of a registration number:
            // Validators\PhoneValidator) is never kept, whatever the column's rules say; what was read and why stay in
            // the provenance, as a masked value's do. Never repaired.
            if (($phone = $this->phoneCheck($field, $region, $elsewhere, $regions)) !== null && !($r = $phone->validate($text, $raw))->valid) {
                $provenance['not_a_phone'][$field->name] = ['value' => $text, 'why' => (string) $r->reason];
                unset($raw[$field->name]);
                continue;
            }
            // A price written with a recurrence ("£44.50/mth": an instalment, a contract's monthly price) is no
            // value of a plain price column unless the request or the column asks for that basis: flagged as a
            // different price basis, never stored as the item's price (Validators\PriceBasis).
            if (strtolower($field->type) === 'price' && ($period = PriceBasis::recurring($text)) !== null
                && !PriceBasis::asks($this->config->objective(), $field->name)) {
                $provenance['price_basis'][$field->name] = ['value' => $text, 'basis' => $period];
                unset($raw[$field->name]);
                continue;
            }
            // A count of other entities ("9+ stores": an aggregator's summary) is no name of a seller or an entry.
            if (in_array(strtolower($field->type), ['string', 'text'], true) && EntityCount::is($text) && !EntityCount::countColumn($field->name)) {
                $provenance['count_not_name'][$field->name] = $text;
                unset($raw[$field->name]);
                continue;
            }
            if (strtolower($field->type) === 'url') {
                $clean = ValueCleaner::url($text);
                if ($field->name === $link) { $clean = ValueCleaner::profileRoot($clean); }
            } elseif (ValueCleaner::isNumberType($field->type) || strtolower($field->type) === 'price') {
                // A full number at its scale ("$120K" is 120000), a range's own end for a min/max column.
                $clean = ValueCleaner::amount($text, $field->name);
                // A number the search's languages read two ways ("1.250" in a search in French and English) is
                // read as its first language writes it and flagged unverified: never a silent guess.
                if ($clean !== null && preg_match('/-?\d[\d.,\x{00A0}\x{202F} ]*\d|\d/u', \App\Lib\Harvester\Language\LocaleNumbers::ascii($text), $nm) === 1
                    && \App\Lib\Harvester\Language\LocaleNumbers::ambiguous(trim($nm[0]))) {
                    $provenance['flags'][$field->name][] = \App\Lib\Harvester\Read\Traceability::FLAG;
                    $provenance['ambiguous_number'][$field->name] = $text;
                }
                if ($clean === null) {
                    if (strtolower($field->type) === 'price') { continue; }   // a price's own check says why
                    $provenance['not_a_number'][$field->name] = $text;
                    unset($raw[$field->name]);
                    continue;
                }
                // Given for part of a period the column does not name (per hour, a month): kept as written, flagged incomplete.
                if (ValueCleaner::partPeriod($text, $field->name)) {
                    $provenance['flags'][$field->name][] = \App\Lib\Harvester\Read\ListCompleteness::FLAG;
                }
            }
            if ($clean !== $text) {
                $raw[$field->name] = $clean;
                $written[$field->name] = $text;
            }
        }

        // The currency a price's text names fills the schema's currency column when it is empty (the page shows it there).
        $currencyCol = ValueCleaner::currencyColumn($this->config->schema());
        if ($currencyCol !== null && (string) ($raw[$currencyCol] ?? '') === '') {
            foreach ($this->config->schema() as $field) {
                if (strtolower($field->type) !== 'price' || !isset($written[$field->name]) && !is_scalar($raw[$field->name] ?? null)) { continue; }
                $code = ValueCleaner::currency((string) ($written[$field->name] ?? $raw[$field->name]));
                if ($code !== null) { $raw[$currencyCol] = $code; break; }
            }
        }

        foreach ($this->config->schema() as $field) {
            $w = self::WEIGHTS[$field->priority] ?? 1;
            $anyTotal += $w;
            if ($field->required) {
                $reqTotal += $w;
            }

            $value = $raw[$field->name] ?? null;
            $present = false;

            if ($value !== null && $value !== '') {
                // A range the request names filters the row (RequestRanges), it never empties the value.
                $checks = RequestRanges::checks($field->rules, $this->ranges()[$field->name] ?? []);
                if ($this->breaker()->isOff($field->name)) { $checks = []; }   // a rule that rejected almost every value is off
                $validator = $checks !== []
                    ? $this->ruleValidator($field, $region, $elsewhere, $checks, $regions)       // LLM-authored declarative rules
                    : $this->validators->resolve($field->validator, $region !== '' ? $region : null, $elsewhere, $regions); // named validator (phone:XX, geo:…)
                if ($validator === null) {
                    $data[$field->name] = is_string($value) ? trim($value) : $value;
                    $present = true;
                    if (isset($written[$field->name])) { $provenance['raw'][$field->name] = $written[$field->name]; }
                } else {
                    $result = $validator->validate($value, $raw);
                    if ($result->valid) {
                        $data[$field->name] = $result->normalized;
                        $present = true;
                        // The value as the page wrote it, when the field keeps another form of it.
                        $page = $written[$field->name] ?? (is_scalar($value) ? trim((string) $value) : null);
                        if ($page !== null && $page !== (string) $result->normalized) {
                            $provenance['raw'][$field->name] = $page;
                        }
                    }
                }
            }

            if ($present) {
                $anyPresent += $w;
                if ($field->required) {
                    $reqPresent += $w;
                }
            } elseif ($field->required) {
                $missing[] = $field->name;   // required field absent or invalid
            }
        }

        // An identifier that names its own canonical link (a DOI) gives the row's link to its own
        // page when no page did (Read\EntityLink, app/Config/identifier_links.json).
        $link = EntityLink::field($this->config->schema());
        if ($link !== null && !isset($data[$link]) && ($derived = EntityLink::derived($data)) !== null) {
            $data[$link] = $derived;
            $provenance['derived'][$link] = 'identifier';
        }

        if ($reqTotal > 0) {
            $score = round($reqPresent / $reqTotal, 4);
        } else {
            $score = $anyTotal > 0 ? round($anyPresent / $anyTotal, 4) : 0.0;
        }

        $row = new Row(
            data: $data,
            provenance: $provenance,
            score: $score,
            status: 'new',
            missingFields: $missing,
        );
        // Only the user's own key makes rows duplicates outright (the sink then skips them);
        // otherwise only identical rows are, and the entity resolver decides the rest.
        $row->dedupKey = DedupKey::for($data, $this->config->dedupKeyUserSet() ? $this->config->dedupKey() : []);
        return $row;
    }

    /**
     * The phone check of a phone column (its type, or a phone validator: phone:XX names its country), whatever else
     * checks it: null for any other column.
     *
     * @param list<string> $elsewhere @param list<string> $also the search's countries
     */
    private function phoneCheck(Field $field, string $region, array $elsewhere, array $also): ?Validator
    {
        $spec = strtolower(trim((string) $field->validator));
        if (strtolower($field->type) !== 'phone' && !str_starts_with($spec, 'phone')) {
            return null;
        }
        return $this->validators->resolve(str_starts_with($spec, 'phone') ? $spec : 'phone', $region !== '' ? $region : null, $elsewhere, $also);
    }

    /**
     * A field's declarative rules, checked on the value normalized for the field's type first
     * (its named validator, else the type's own: phone, url, email), so a rule written for the
     * normalized form (e.g. an international phone pattern) accepts the local and spaced forms
     * sources print; the rules' own normalized form is kept. A value the type validator rejects
     * is checked by the rules as it is.
     */
    private function ruleValidator(Field $field, string $region, array $elsewhere = [], ?array $checks = null, array $also = []): Validator
    {
        $rules = new RuleValidator($checks ?? $field->rules, $field->type);
        $spec = $field->validator ?? (in_array(strtolower($field->type), self::TYPED, true) ? strtolower($field->type) : null);
        $typed = $this->validators->resolve($spec, $region !== '' ? $region : null, $elsewhere, $also);
        if ($typed === null) {
            return $rules;
        }
        return new class($typed, $rules) implements Validator {
            public function __construct(private readonly Validator $typed, private readonly Validator $rules) {}
            public function validate(mixed $value, array $row = []): ValidationResult
            {
                $t = $this->typed->validate($value, $row);
                if ($t->valid) {
                    $r = $this->rules->validate($t->normalized, $row);
                    if ($r->valid) {
                        return $r;   // the rules' own form of the normalized value (e.g. an allowed spelling)
                    }
                }
                return $this->rules->validate($value, $row);
            }
        };
    }
}
