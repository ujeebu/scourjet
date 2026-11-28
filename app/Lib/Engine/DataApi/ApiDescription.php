<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

/**
 * One data API described as data (app/Config/data_apis/<id>.json; docs/data-apis.md): what one record is, the requests it fits
 * (its fit words and its coverage), its query language as a few typed filters the planner fills (Filters), its fields with the
 * columns each may fill (RecordMapper), how it is asked and paged, its limits, its cost, its key, an owner and a version. Nothing
 * here names an API: each is a file; another API is another file, with code only for a filter or field type no description has.
 *
 * A request is a POST of a JSON body (`request.body`) or a GET of query parameters (`request.params`), each a template of the
 * checked filters' clauses ({query}: the clauses of the filters with no `in`, joined by query.join; {query:<group>}: those whose
 * `in` is the group, joined by query.joins.<group>), {fields}, {limit}, and the page as its paging style says: {page} (page
 * numbers), {offset} (records before the page) or {token} (the token the previous answer gave; the first page's `first_token`);
 * {template:<name>} is one of `request.templates` (a query in a language of its own, SPARQL: several lines, its braces its own),
 * each of those placeholders written into it and a line a group no filter filled left out. A key (`key`) is read from the
 * environment and added to a call only as it leaves (withKey()), only to the API's own host: never in the request a run's
 * recording keeps, never in a notice (redact()).
 */
final class ApiDescription
{
    /** The format of the files this class reads. */
    public const FORMAT = 1;

    /** Filter types (Filters) and field types (RecordMapper) a description may use. */
    public const FILTER_TYPES = ['codes', 'countries', 'date_range', 'choice', 'text', 'terms', 'number_range'];
    public const FIELD_TYPES = ['text', 'country', 'date', 'money', 'label', 'codes', 'url', 'number', 'phone', 'email'];

    /** Field types that are contact data: only an organisation's published business contact (`contact: organisation`), never a person's. */
    public const CONTACT_TYPES = ['phone', 'email'];

    /** How an API's pages are asked for (paging.style; none: one answer holds every record a query has). */
    public const PAGING = ['page_number', 'offset', 'token', 'none'];

    /** What its answers are written in (response.format). */
    public const FORMATS = ['json', 'xml'];

    /** @param array<string, mixed> $d */
    private function __construct(private readonly array $d, private readonly ApiTerms $terms) {}

    /**
     * A description from its decoded file, checked: an unknown format, a missing part, a filter or field of an unknown type is
     * refused (InvalidArgumentException naming it), never half read.
     *
     * @param array<string, mixed> $d
     */
    public static function fromArray(array $d): self
    {
        $id = (string) ($d['id'] ?? '');
        $why = static fn(string $what): \InvalidArgumentException => new \InvalidArgumentException('data API ' . ($id !== '' ? $id : '?') . ': ' . $what);
        if ((int) ($d['format'] ?? 0) !== self::FORMAT) { throw $why('format ' . (string) ($d['format'] ?? 'missing') . ', not ' . self::FORMAT); }
        if (preg_match('/^[a-z][a-z0-9_]{1,30}$/', $id) !== 1) { throw $why('an id of lower-case letters, digits and _'); }
        foreach (['version', 'owner', 'name', 'title'] as $k) {
            if (!is_string($d[$k] ?? null) || trim($d[$k]) === '') { throw $why("no $k"); }
        }
        if (!is_string($d['record']['kind'] ?? null) || !is_string($d['record']['id'] ?? null) || !is_string($d['record']['page'] ?? null)) {
            throw $why('record needs its kind, id and page');
        }
        if (!is_string($d['request']['url'] ?? null) || !preg_match('#^https://#', $d['request']['url'])
            || (!is_array($d['request']['body'] ?? null) && !is_array($d['request']['params'] ?? null))) {
            throw $why('request needs an https url and a body or its params');
        }
        if (!is_string($d['response']['records'] ?? null)) { throw $why('response needs where its records are'); }
        if (!in_array((string) ($d['response']['format'] ?? 'json'), self::FORMATS, true)) { throw $why('response format is json or xml'); }
        $style = (string) ($d['paging']['style'] ?? 'page_number');
        if (!in_array($style, self::PAGING, true)) { throw $why('paging style is one of ' . implode(', ', self::PAGING)); }
        if ($style === 'token' && !is_string($d['response']['next'] ?? null)) { throw $why('token paging needs response.next'); }
        if (!is_array($d['fits']['words'] ?? null) || $d['fits']['words'] === []) { throw $why('fits needs its words'); }
        foreach ((array) ($d['filters'] ?? []) as $name => $f) {
            if (!in_array($f['type'] ?? '', self::FILTER_TYPES, true)) { throw $why("filter $name has no known type"); }
        }
        foreach ((array) ($d['fields'] ?? []) as $name => $f) {
            if (!in_array($f['type'] ?? '', self::FIELD_TYPES, true)) { throw $why("field $name has no known type"); }
            if (!is_array($f['from'] ?? null) && !is_string($f['template'] ?? null) && !is_array($f['template'] ?? null)) { throw $why("field $name has no source"); }
            // Contact data only as an organisation's published business contact (never a person's: docs/data-apis.md, "Format additions").
            if (in_array($f['type'], self::CONTACT_TYPES, true) && ($f['contact'] ?? null) !== 'organisation') {
                throw $why("field $name: a phone or email field is only an organisation's published contact (contact: organisation)");
            }
            if (isset($f['suppress_when']) && !self::flags($f['suppress_when'])) { throw $why("field $name: suppress_when is a record path and the values that suppress it"); }
        }
        foreach ((array) ($d['record']['drop'] ?? []) as $i => $x) {
            if (!is_array($x) || !self::flags($x['when'] ?? null) || !is_string($x['why'] ?? null) || trim($x['why']) === '') {
                throw $why("record.drop $i needs when (a record path and its values) and why");
            }
            if (isset($x['use']) && (!is_array($x['use']) || $x['use'] === [] || array_diff($x['use'], array_keys(DataUse::LABELS)) !== [])) {
                throw $why("record.drop $i: use is a list of the searches' uses it applies to (" . implode(', ', array_keys(DataUse::LABELS)) . ')');
            }
        }
        // A query template (SPARQL): every template the request names is its own; a filter written into it says only what its pattern allows.
        $templates = (array) ($d['request']['templates'] ?? []);
        foreach ($templates as $name => $t) {
            if (!is_string($t) && !(is_array($t) && array_is_list($t) && array_filter($t, 'is_string') === $t)) { throw $why("request template $name is a text or a list of lines"); }
        }
        foreach ([...array_values((array) ($d['request']['params'] ?? [])), ...array_values((array) ($d['request']['body'] ?? []))] as $v) {
            if (is_string($v) && preg_match_all('/\{template:([a-z0-9_]+)\}/', $v, $m) > 0) {
                foreach ($m[1] as $t) { if (!isset($templates[$t])) { throw $why("request names a template it has not ($t)"); } }
            }
        }
        if ($templates !== []) {
            foreach ((array) ($d['filters'] ?? []) as $name => $f) {
                if (in_array($f['type'] ?? '', ['terms', 'codes'], true) && !is_string($f['pattern'] ?? null)) {
                    throw $why("filter $name is written into a query template: it needs a pattern");
                }
            }
        }
        if (!isset($d['fields'][(string) ($d['record']['identity'] ?? '')])) { throw $why('record.identity names no field'); }
        foreach ((array) ($d['request']['query']['needs_one_of'] ?? []) as $n) {
            if (!isset($d['filters'][$n])) { throw $why("needs_one_of names no filter ($n)"); }
        }
        foreach ((array) ($d['record']['derive'] ?? []) as $name => $x) {
            if (!is_array($x['from'] ?? null) || !is_string($x['extract'] ?? null) || @preg_match(self::pattern($x['extract']), '') === false) {
                throw $why("derived $name needs its from and a valid extract");
            }
        }
        if (isset($d['key'])) {
            $k = $d['key'];
            if (!is_array($k) || preg_match('/^[A-Z][A-Z0-9_]{2,63}$/', (string) ($k['env'] ?? '')) !== 1) { throw $why('key needs the environment variable it is read from'); }
            if (!is_array($k['header'] ?? null) && !is_string($k['param'] ?? null)) { throw $why('key is sent as a header or a param'); }
        }
        if (isset($d['cost']['paid'])) {
            // A paid API's own price (cost.paid): per call or per record, in the provider's own unit; the edition prices it
            // (DataApiPrice: self-hosted the provider's own cost, hosted credits with the premium).
            $p = $d['cost']['paid'];
            if (!is_array($p) || !in_array($p['per'] ?? null, ['call', 'record'], true) || !is_numeric($p['price'] ?? null) || (float) $p['price'] <= 0.0
                || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,15}$/', (string) ($p['unit'] ?? '')) !== 1) {
                throw $why('cost.paid needs per (call or record), a price above 0 and its unit (USD, EUR...)');
            }
        }
        foreach ((array) ($d['details'] ?? []) as $i => $x) {
            if (!is_array($x) || !is_string($x['as'] ?? null) || !is_string($x['url'] ?? null) || !preg_match('#^https://#', $x['url'])) {
                throw $why("details $i needs as and an https url");
            }
            if ((int) ($x['batch'] ?? 1) > 1 && (!is_string($x['id'] ?? null) || !is_string($x['records'] ?? null) || !is_string($x['match'] ?? null))) {
                throw $why("details $i asks by batch: it needs id, records and match");
            }
        }
        // Its own terms (ApiTerms: an age limit, an attribution, no resale), when it says them.
        $terms = ApiTerms::none();
        if (array_key_exists('terms', $d)) {
            if (!is_array($d['terms'])) { throw $why('terms is an object'); }
            try {
                $terms = ApiTerms::fromArray($d['terms']);
            } catch (\InvalidArgumentException $e) {
                throw $why($e->getMessage());
            }
        }
        return new self($d, $terms);
    }

    public static function fromFile(string $path): self
    {
        $d = json_decode((string) @file_get_contents($path), true);
        if (!is_array($d)) { throw new \InvalidArgumentException('data API description unreadable: ' . basename($path)); }
        return self::fromArray($d);
    }

    public function id(): string { return (string) $this->d['id']; }
    public function version(): string { return (string) $this->d['version']; }
    public function owner(): string { return (string) $this->d['owner']; }
    public function name(): string { return (string) $this->d['name']; }
    public function title(): string { return (string) $this->d['title']; }
    public function recordKind(): string { return (string) $this->d['record']['kind']; }

    /** What its own terms ask of its data (an age limit, an attribution, no resale; ApiTerms). */
    public function terms(): ApiTerms { return $this->terms; }

    /** The record's id field (its path in a record). */
    public function idField(): string { return (string) $this->d['record']['id']; }

    /** The field a record's name comes from when no column of the search matched it (the identity column's fallback). */
    public function identityField(): string { return (string) $this->d['record']['identity']; }

    /**
     * Why the description drops a record (record.drop: a masked person always; a unit that opposes prospecting from rows that
     * are sold, a rule's `use`, with data_api_terms on and the search's ask given), the first rule the record meets; null when
     * none: the record is a row like any.
     *
     * @param array<string, mixed> $record
     */
    public function dropped(array $record, ?DataUse $use = null): ?string
    {
        foreach ((array) ($this->d['record']['drop'] ?? []) as $x) {
            if (isset($x['use']) && ($use === null || !ApiTerms::on() || !in_array($use->use(), (array) $x['use'], true))) { continue; }
            if (self::flagged($record, (array) $x['when'])) { return trim((string) $x['why']); }
        }
        return null;
    }

    /**
     * Whether a record meets a flag rule ({path: [values]}): one path holds one of its values (true, "P"; a list: one of its items).
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed> $when
     */
    public static function flagged(array $record, array $when): bool
    {
        foreach ($when as $path => $values) {
            $v = self::at($record, (string) $path);
            $want = array_map([self::class, 'flagText'], (array) $values);
            foreach (is_array($v) ? $v : [$v] as $x) {
                if ($x !== null && !is_array($x) && in_array(self::flagText($x), $want, true)) { return true; }
            }
        }
        return false;
    }

    private static function flagText(mixed $v): string
    {
        return is_bool($v) ? ($v ? 'true' : 'false') : (is_scalar($v) ? mb_strtolower(trim((string) $v)) : '');
    }

    /** Whether a flag rule is well made: a non-empty object of record paths, each with a non-empty list of values. */
    private static function flags(mixed $when): bool
    {
        if (!is_array($when) || $when === [] || array_is_list($when)) { return false; }
        foreach ($when as $values) {
            if (!is_array($values) || $values === [] || array_filter($values, static fn($x): bool => is_scalar($x)) !== $values) { return false; }
        }
        return true;
    }

    /**
     * @return list<string> the record paths of the fields a sold or redistributed dataset may not carry (a field's `no_resale`: a
     * publisher's abstract), what a share's copy leaves out too
     */
    public function noResalePaths(): array
    {
        $out = [];
        foreach ($this->fields() as $f) {
            if (($f['no_resale'] ?? false) === true) { array_push($out, ...array_map('strval', (array) ($f['from'] ?? []))); }
        }
        return array_values(array_unique($out));
    }

    /** Whether the API is offered only to a search that names a place it covers (coverage.place_required: a national registry). */
    public function placeRequired(): bool
    {
        return ($this->d['coverage']['place_required'] ?? false) === true;
    }

    /** Whether the record's page may be read by the pass (a JavaScript page: no; its values are the record's). */
    public function pageReadable(): bool { return ($this->d['record']['page_readable'] ?? false) === true; }

    /** The host of the records' own pages (TED: ted.europa.eu). */
    public function pageHost(): string
    {
        $h = strtolower((string) parse_url((string) $this->d['record']['page'], PHP_URL_HOST));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    /** A record's own page, from the record's template ({path} placeholders, each value url-encoded); '' when a value is missing. */
    public function pageOf(array $record): string
    {
        return self::fill((string) $this->d['record']['page'], $this->prepare($record)) ?? '';
    }

    /**
     * A record with the values its description derives from it (record.derive: a part of one of its fields, by a pattern: an
     * arXiv id from its address, a DOI from its link), each under its own name; a value already there is kept.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function prepare(array $record): array
    {
        foreach ((array) ($this->d['record']['derive'] ?? []) as $name => $x) {
            if (array_key_exists((string) $name, $record)) { continue; }
            foreach ((array) $x['from'] as $path) {
                $v = self::at($record, (string) $path);
                $v = is_array($v) ? ($v[0] ?? null) : $v;
                if (!is_scalar($v) || preg_match(self::pattern($x['extract']), trim((string) $v), $m) !== 1) { continue; }
                $out = (string) ($m[1] ?? $m[0]);
                if (!empty($x['lower'])) { $out = mb_strtolower($out); }
                if (trim($out) === '') { continue; }
                $record[(string) $name] = $out;
                break;
            }
        }
        return $record;
    }

    /** @return list<string> the record fields a derived value comes from (none: it is no derived value) */
    public function derivedFrom(string $name): array
    {
        return array_values(array_map('strval', (array) ($this->d['record']['derive'][$name]['from'] ?? [])));
    }

    /**
     * The keys a record is one entity by, whoever gives it (record.keys: "github:{full_name}", "doi:{doi}"): two rows sharing one
     * are one row (Entity\EntityIndex). Each template filled with the record's own values as written (lower-cased when it says).
     *
     * @return list<string>
     */
    public function keysOf(array $record): array
    {
        $record = $this->prepare($record);
        $out = [];
        foreach ((array) ($this->d['record']['keys'] ?? []) as $k) {
            $template = is_array($k) ? (string) ($k['template'] ?? '') : (string) $k;
            $v = self::fill($template, $record, false);
            if ($v === null || trim($v) === '') { continue; }
            $out[] = is_array($k) && !empty($k['lower']) ? mb_strtolower(trim($v)) : trim($v);
        }
        return array_values(array_unique($out));
    }

    /**
     * A template with each {path} replaced by the record's value at that path (url-encoded, an @ kept, unless $encode is false);
     * null when one is missing.
     */
    public static function fill(string $template, array $record, bool $encode = true): ?string
    {
        $missing = false;
        $out = (string) preg_replace_callback('/\{([^{}]+)\}/', static function (array $m) use ($record, &$missing, $encode): string {
            $v = self::at($record, $m[1]);
            if (is_array($v)) { $v = $v[0] ?? null; }
            if (!is_scalar($v) || trim((string) $v) === '') { $missing = true; return ''; }
            return $encode ? str_replace('%40', '@', rawurlencode(trim((string) $v))) : trim((string) $v);
        }, $template);
        return $missing ? null : $out;
    }

    /**
     * The value at a path of a decoded answer ("notices", "error.type", "authorships.*.author.display_name"): a path with no dot
     * is a key (a TED field holds dashes); `*` takes each item of a list (a single item too), so the value is the list of what
     * each holds.
     */
    public static function at(array $a, string $path): mixed
    {
        if (array_key_exists($path, $a)) { return $a[$path]; }
        return self::walk($a, explode('.', $path));
    }

    /** @param list<string> $parts */
    private static function walk(mixed $v, array $parts): mixed
    {
        foreach ($parts as $i => $k) {
            if ($k === '*') {
                if (!is_array($v)) { return null; }
                $items = array_is_list($v) ? $v : [$v];
                $rest = array_slice($parts, $i + 1);
                $out = [];
                foreach ($items as $item) {
                    $x = $rest === [] ? $item : self::walk($item, $rest);
                    if ($x === null) { continue; }
                    if (is_array($x) && array_is_list($x) && in_array('*', $rest, true)) { array_push($out, ...$x); } else { $out[] = $x; }
                }
                return $out;
            }
            if (!is_array($v) || !array_key_exists($k, $v)) { return null; }
            $v = $v[$k];
        }
        return $v;
    }

    /** @return list<string> the words of requests it fits, folded (TextUnits::fold) */
    public function fitWords(): array
    {
        return array_values(array_unique(array_filter(array_map(static fn($w): string => self::fold((string) $w), (array) $this->d['fits']['words']), 'strlen')));
    }

    /** @return list<string> the countries its records cover (ISO 3166-1 alpha-2); none: any place */
    public function coverage(): array
    {
        return array_values(array_map(static fn($c): string => strtoupper((string) $c), (array) ($this->d['coverage']['countries'] ?? [])));
    }

    /** @return array<string, array<string, mixed>> filter name => its spec, in the description's order (the query's clauses' order) */
    public function filters(): array
    {
        return (array) ($this->d['filters'] ?? []);
    }

    /** @return array<string, array<string, mixed>> field id => its spec, in the description's order */
    public function fields(): array
    {
        return (array) ($this->d['fields'] ?? []);
    }

    /** @return list<string> the filters a request needs one of (none: any request) */
    public function needsOneOf(): array
    {
        return array_values(array_map('strval', (array) ($this->d['request']['query']['needs_one_of'] ?? [])));
    }

    /** @return array{country: ?string, city: ?string} the fields that place a record (its country and town), when it says */
    public function placeFields(): array
    {
        $p = (array) ($this->d['place'] ?? []);
        return ['country' => is_string($p['country'] ?? null) ? $p['country'] : null, 'city' => is_string($p['city'] ?? null) ? $p['city'] : null];
    }

    /** Records a call asks for (paging.page_size, at most its max_page_size). */
    public function pageSize(): int
    {
        $p = (array) ($this->d['paging'] ?? []);
        return max(1, min((int) ($p['max_page_size'] ?? 250), (int) ($p['page_size'] ?? 50)));
    }

    /** How its pages are asked for: page_number, offset or token. */
    public function pagingStyle(): string
    {
        return (string) ($this->d['paging']['style'] ?? 'page_number');
    }

    /** Most records a query's pages reach (the API's own limit; 0: none said). */
    public function maxRecords(): int
    {
        return max(0, (int) ($this->d['paging']['max_records'] ?? 0));
    }

    /** What a call costs in credits by the description itself (a free API: 0; every shipped one: 0). The edition's price is DataApiPrice. */
    public function creditsPerCall(): int
    {
        return max(0, (int) ($this->d['cost']['credits_per_call'] ?? 0));
    }

    /**
     * A paid API's own price (cost.paid: what the provider charges, per call or per record, in its own unit: USD, EUR...);
     * null for a free one.
     *
     * @return ?array{per: string, price: float, unit: string}
     */
    public function paid(): ?array
    {
        $p = $this->d['cost']['paid'] ?? null;
        return is_array($p) ? ['per' => (string) $p['per'], 'price' => (float) $p['price'], 'unit' => strtoupper((string) $p['unit'])] : null;
    }

    /** What its key is for and how to get one, in words (key.about; '' when it takes none or says nothing). */
    public function keyAbout(): string
    {
        return is_array($this->d['key'] ?? null) && is_string($this->d['key']['about'] ?? null) ? trim($this->d['key']['about']) : '';
    }

    /** Where its documentation is (docs: an address or a list; the first https one, '' for none). */
    public function docs(): string
    {
        foreach ((array) ($this->d['docs'] ?? []) as $u) {
            if (is_string($u) && str_starts_with($u, 'https://')) { return $u; }
        }
        return '';
    }

    /** What its coverage is, in words (coverage.about; '' when it says none). */
    public function coverageWords(): string
    {
        return is_string($this->d['coverage']['about'] ?? null) ? trim($this->d['coverage']['about']) : '';
    }

    /** Least time between two calls (its rate limit, kept well under). */
    public function minIntervalMs(): int
    {
        return max(0, (int) ($this->d['limits']['min_interval_ms'] ?? 0));
    }

    /** @return array{on: list<int>, times: int, backoff_seconds: float, max_wait_seconds: float} when a call is tried again, and how long it waits */
    public function retry(): array
    {
        $r = (array) ($this->d['limits']['retry'] ?? []);
        return ['on' => array_values(array_map('intval', (array) ($r['on'] ?? [429, 500, 502, 503, 504]))), 'times' => max(0, (int) ($r['times'] ?? 1)),
            'backoff_seconds' => max(0.0, (float) ($r['backoff_seconds'] ?? 2)), 'max_wait_seconds' => max(0.0, (float) ($r['max_wait_seconds'] ?? 30))];
    }

    /** The environment variable its key is read from ('' when it takes none). */
    public function keyEnv(): string
    {
        return is_array($this->d['key'] ?? null) ? (string) $this->d['key']['env'] : '';
    }

    /** Whether a call needs its key: without it, the API is offered to no search (available()). */
    public function keyRequired(): bool
    {
        return is_array($this->d['key'] ?? null) && ($this->d['key']['required'] ?? true) === true;
    }

    /** Its key as this server holds it ('' when none is set or it takes none). */
    public function keyValue(): string
    {
        $env = $this->keyEnv();
        if ($env === '') { return ''; }
        $v = getenv($env);
        return is_string($v) ? trim($v) : '';
    }

    /** Whether a plan may read it here: an API whose key is required only once that key is set. */
    public function available(): bool
    {
        return !$this->keyRequired() || $this->keyValue() !== '';
    }

    /** @return list<string> the hosts its key may be sent to (key.hosts; else the host of its own request) */
    public function keyHosts(): array
    {
        $hosts = (array) ($this->d['key']['hosts'] ?? [parse_url((string) $this->d['request']['url'], PHP_URL_HOST)]);
        return array_values(array_filter(array_map(static fn($h): string => strtolower(trim((string) $h)), $hosts), 'strlen'));
    }

    /**
     * A request as it leaves: its address (its params and, with a key, the key's param) and its headers (with the key's header),
     * the key added only when the request goes to one of its own hosts over https. The request a recording keeps is the one
     * without (request(), detailRequests()).
     *
     * @param array{url: string, endpoint: string, params: array<string, string>, headers: array<string, string>} $req
     * @return array{url: string, headers: array<string, string>}
     */
    public function withKey(array $req): array
    {
        $url = $req['url'];
        $headers = $req['headers'];
        $key = $this->keyValue();
        $host = strtolower((string) parse_url($req['endpoint'], PHP_URL_HOST));
        if ($key === '' || !str_starts_with($req['endpoint'], 'https://') || !in_array($host, $this->keyHosts(), true)) {
            return ['url' => $url, 'headers' => $headers];
        }
        $k = (array) $this->d['key'];
        if (is_string($k['param'] ?? null)) {
            $url = self::address($req['endpoint'], $req['params'] + [$k['param'] => $key]);
        }
        foreach ((array) ($k['header'] ?? []) as $name => $template) {
            $headers[(string) $name] = str_replace('{key}', $key, (string) $template);
        }
        return ['url' => $url, 'headers' => $headers];
    }

    /** Text with this server's key taken out (an error that repeats its address), so no notice or log holds it. */
    public function redact(string $s): string
    {
        $key = $this->keyValue();
        return $key === '' ? $s : str_replace([$key, rawurlencode($key), urlencode($key)], '[key]', $s);
    }

    /**
     * The request for one page of checked filters (Filters::check): its method, address (with its params, never a key), headers,
     * body and query, built from the description's templates.
     *
     * @param array<string, mixed> $filters
     * @param ?string $token the previous answer's next-page token (token paging)
     * @return array{method: string, url: string, endpoint: string, params: array<string, string>, headers: array<string, string>, body: string, query: string}
     */
    public function request(array $filters, int $page, ?string $token = null): array
    {
        $groups = Filters::groups($this, $filters);
        $joins = (array) ($this->d['request']['query']['joins'] ?? []);
        $query = implode((string) ($this->d['request']['query']['join'] ?? ' AND '), $groups[''] ?? []);
        $page = max(1, $page);
        // The first page of a token-paged API sends its first token when it has one (Europe PMC's cursorMark=*).
        $first = $page === 1 && $token === null && is_scalar($this->d['paging']['first_token'] ?? null) ? (string) $this->d['paging']['first_token'] : '';
        $vars = ['{query}' => $query, '{fields}' => array_values(array_map('strval', (array) ($this->d['request']['fields'] ?? []))),
            '{limit}' => $this->pageSize(), '{page}' => $page, '{offset}' => ($page - 1) * $this->pageSize(), '{token}' => $token !== null ? (string) $token : $first];
        foreach ($groups as $g => $clauses) {
            if ($g !== '') { $vars['{query:' . $g . '}'] = implode((string) ($joins[$g] ?? ' '), $clauses); }
        }
        $plain = $vars;
        foreach ((array) ($this->d['request']['templates'] ?? []) as $name => $t) {
            $vars['{template:' . $name . '}'] = self::template(is_array($t) ? $t : explode("\n", (string) $t), $plain);
        }
        $endpoint = (string) $this->d['request']['url'];
        $params = [];
        foreach ((array) ($this->d['request']['params'] ?? []) as $k => $v) {
            $s = self::param($v, $vars);
            if ($s !== '') { $params[(string) $k] = $s; }
        }
        $body = '';
        if (is_array($this->d['request']['body'] ?? null)) {
            $b = [];
            foreach ((array) $this->d['request']['body'] as $k => $v) {
                $b[$k] = is_string($v) && array_key_exists($v, $vars) ? $vars[$v] : $v;
            }
            $body = (string) json_encode($b, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $all = implode(' | ', array_filter([$query, ...array_map(static fn(array $c): string => implode(' ', $c), array_diff_key($groups, ['' => true]))], 'strlen'));
        return ['method' => strtoupper((string) ($this->d['request']['method'] ?? 'POST')), 'url' => self::address($endpoint, $params), 'endpoint' => $endpoint,
            'params' => $params, 'headers' => array_map('strval', (array) ($this->d['request']['headers'] ?? [])), 'body' => $body, 'query' => $all];
    }

    /** A param's value from its template: a whole {var} its value (a list joined by commas), else the text with each {var} in it. */
    private static function param(mixed $v, array $vars): string
    {
        if ($v === null || is_array($v)) { return ''; }
        if (!is_string($v)) { return is_bool($v) ? ($v ? 'true' : 'false') : (string) $v; }
        if (array_key_exists($v, $vars)) {
            $x = $vars[$v];
            return is_array($x) ? implode(',', $x) : (string) $x;
        }
        if (preg_match('/^\{query:[a-z0-9_]+\}$/', $v) === 1) { return ''; }   // a group no filter filled
        $out = strtr($v, array_map(static fn($x): string => is_array($x) ? implode(',', $x) : (string) $x, $vars));
        // A group no filter filled is never left in the text.
        return str_contains($v, '{query:') ? trim((string) preg_replace('/\{query:[a-z0-9_]+\}/', '', $out)) : $out;
    }

    /**
     * A query template's text: each line with the request's placeholders written in (its braces are the query's own: only a
     * whole placeholder is replaced), a line that named only groups no filter filled left out.
     *
     * @param list<string> $lines
     * @param array<string, mixed> $vars
     */
    private static function template(array $lines, array $vars): string
    {
        $flat = array_map(static fn($x): string => is_array($x) ? implode(',', $x) : (string) $x, $vars);
        $out = [];
        foreach ($lines as $line) {
            $named = preg_match('/\{query(?::[a-z0-9_]+)?\}/', $line) === 1;
            $l = (string) preg_replace('/\{query:[a-z0-9_]+\}/', '', strtr($line, $flat));
            if ($named && trim($l) === '') { continue; }
            $out[] = rtrim($l);
        }
        return implode("\n", $out);
    }

    /** An address with its params (RFC 3986 encoded, in the description's order). @param array<string, string> $params */
    public static function address(string $endpoint, array $params): string
    {
        return $params === [] ? $endpoint : $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return list<array<string, mixed>> the details a page's records are completed with (details: a second call by their ids) */
    public function details(): array
    {
        return array_values(array_filter((array) ($this->d['details'] ?? []), 'is_array'));
    }

    /**
     * The calls that complete a page's records with one of its details: by batch, each call naming up to `batch` records' ids
     * ({ids}, {count}); one by one, each call's address a template of its record. A record with no id (or whose template a value
     * misses) is asked for nothing.
     *
     * @param array<string, mixed> $spec one of details()
     * @param list<array<string, mixed>> $records
     * @return list<array{method: string, url: string, endpoint: string, params: array<string, string>, headers: array<string, string>, body: string, query: string, records: list<int>, ids: list<string>}>
     */
    public function detailRequests(array $spec, array $records): array
    {
        $batch = max(1, (int) ($spec['batch'] ?? 1));
        $headers = array_map('strval', (array) ($spec['headers'] ?? $this->d['request']['headers'] ?? []));
        $out = [];
        if ($batch === 1) {
            foreach ($records as $i => $rec) {
                $endpoint = self::fill((string) $spec['url'], $rec);
                if ($endpoint === null) { continue; }
                $id = is_string($spec['id'] ?? null) ? self::at($rec, $spec['id']) : null;
                $params = [];
                foreach ((array) ($spec['params'] ?? []) as $k => $v) {
                    $s = self::param($v, ['{ids}' => is_scalar($id) ? (string) $id : '', '{count}' => 1]);
                    if ($s !== '') { $params[(string) $k] = $s; }
                }
                $out[] = ['method' => 'GET', 'url' => self::address($endpoint, $params), 'endpoint' => $endpoint, 'params' => $params, 'headers' => $headers,
                    'body' => '', 'query' => '', 'records' => [$i], 'ids' => is_scalar($id) ? [(string) $id] : []];
            }
            return $out;
        }
        $ids = [];
        foreach ($records as $i => $rec) {
            $id = self::at($rec, (string) $spec['id']);
            if (is_scalar($id) && trim((string) $id) !== '') { $ids[trim((string) $id)][] = $i; }
        }
        foreach (array_chunk(array_keys($ids), $batch) as $chunk) {
            $chunk = array_map('strval', $chunk);
            $params = [];
            foreach ((array) ($spec['params'] ?? []) as $k => $v) {
                $s = self::param($v, ['{ids}' => implode(',', $chunk), '{count}' => count($chunk)]);
                if ($s !== '') { $params[(string) $k] = $s; }
            }
            $which = [];
            foreach ($chunk as $id) { array_push($which, ...$ids[$id]); }
            $out[] = ['method' => 'GET', 'url' => self::address((string) $spec['url'], $params), 'endpoint' => (string) $spec['url'], 'params' => $params,
                'headers' => $headers, 'body' => '', 'query' => '', 'records' => $which, 'ids' => $chunk];
        }
        return $out;
    }

    /**
     * A page's records with one detail call's answer in each record it names (under the detail's `as`): by batch, each record
     * whose id the answer's records' `match` holds; one by one, the answer itself.
     *
     * @param array<string, mixed> $spec
     * @param list<array<string, mixed>> $records
     * @param array{records: list<int>} $req
     * @return list<array<string, mixed>>
     */
    public function withDetails(array $spec, array $records, array $req, array $answer): array
    {
        $as = (string) $spec['as'];
        if (!is_string($spec['records'] ?? null)) {
            foreach ($req['records'] as $i) { if (isset($records[$i])) { $records[$i][$as] = $answer; } }
            return $records;
        }
        $found = self::at($answer, (string) $spec['records']);
        $found = is_array($found) ? (array_is_list($found) ? $found : [$found]) : [];
        $byId = [];
        foreach ($found as $f) {
            $m = is_array($f) ? self::at($f, (string) $spec['match']) : null;
            if (is_scalar($m)) { $byId[(string) $m] = $f; }
        }
        foreach ($req['records'] as $i) {
            $id = isset($records[$i]) ? self::at($records[$i], (string) $spec['id']) : null;
            if (is_scalar($id) && isset($byId[(string) $id])) { $records[$i][$as] = $byId[(string) $id]; }
        }
        return $records;
    }

    /** An answer's body decoded as its format says (JSON, or XML read by XmlAnswer); null when it is none. */
    public function decode(string $body): ?array
    {
        if (($this->d['response']['format'] ?? 'json') === 'xml') { return XmlAnswer::decode($body); }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** @return list<array<string, mixed>> the records of a decoded answer (one record written alone is a list of one) */
    public function records(array $answer): array
    {
        $r = self::at($answer, (string) $this->d['response']['records']);
        if (!is_array($r)) { return []; }
        return array_values(array_filter(array_is_list($r) ? $r : [$r], 'is_array'));
    }

    /** The records the query matches in all, when the answer says (null: not said). */
    public function total(array $answer): ?int
    {
        $t = isset($this->d['response']['total']) ? self::at($answer, (string) $this->d['response']['total']) : null;
        return is_numeric($t) ? (int) $t : null;
    }

    /** The next page's token an answer gives (token paging); null when it gives none: its records end there. */
    public function nextToken(array $answer): ?string
    {
        $t = isset($this->d['response']['next']) ? self::at($answer, (string) $this->d['response']['next']) : null;
        return is_scalar($t) && trim((string) $t) !== '' ? trim((string) $t) : null;
    }

    /** What an error answer says, in its own words ('' when nothing): its kind and its message (each path, the first it holds). */
    public function errorOf(?array $answer): string
    {
        if ($answer === null) { return ''; }
        $first = static function (mixed $paths) use ($answer): ?string {
            foreach ((array) $paths as $p) {
                $v = self::at($answer, (string) $p);
                $v = is_array($v) && array_is_list($v) ? ($v[0] ?? null) : $v;
                if (is_scalar($v) && trim((string) $v) !== '') { return trim((string) $v); }
            }
            return null;
        };
        $type = isset($this->d['response']['error_type']) ? $first($this->d['response']['error_type']) : null;
        $msg = isset($this->d['response']['error']) ? $first($this->d['response']['error']) : null;
        return trim(($type !== null ? $type . ': ' : '') . ($msg !== null ? mb_substr($msg, 0, 300) : ''), ': ');
    }

    /**
     * The description as the planner reads it (Arsenal's DATA APIS section): what one record is, what it covers, what it costs
     * (the edition's price: Edition\BillingLedger::dataApiPrice; none given, the provider's own), its fields, and each filter
     * with what it takes.
     *
     * @return list<string>
     */
    public function promptLines(?DataApiPrice $price = null): array
    {
        $cov = (string) ($this->d['coverage']['about'] ?? '');
        $price ??= DataApiPrice::own($this);
        $lines = ['- ' . $this->id() . ': ' . $this->name() . ', ' . $this->title() . '. One record: ' . $this->recordKind() . '.'
            . ($cov !== '' ? ' Covers ' . $cov . '.' : '') . ' ' . $price->words() . ', up to '
            . $this->pageSize() . ' records a call. Fields: ' . implode(', ', array_keys($this->fields())) . '.'
            . ($this->terms->shareAlike() !== '' ? ' Its data is under ' . $this->terms->shareAlike() . ' (share-alike): a dataset holding it is sold under that licence.' : '')];
        $needs = $this->needsOneOf();
        $lines[] = '  filters' . ($needs !== [] ? ' (at least one of ' . implode(', ', $needs) . ')' : '') . ':';
        foreach ($this->filters() as $name => $f) {
            $what = (string) ($f['what'] ?? $name);
            if (($f['type'] ?? '') === 'choice') {
                $what .= ': ' . implode('; ', array_map(static fn(string $k, $c): string => $k . ' (' . (string) ($c['what'] ?? $k) . ')',
                    array_keys((array) $f['choices']), (array) $f['choices']));
            }
            $lines[] = '  - ' . $name . ': ' . $what . ' ' . self::shape((string) $f['type']);
        }
        return $lines;
    }

    /** How a filter of a type is written in an answer. */
    private static function shape(string $type): string
    {
        return match ($type) {
            'codes', 'countries', 'choice', 'terms' => '(a list)',
            'date_range', 'number_range' => '(an object)',
            default => '(words)',
        };
    }

    /** A description's pattern (a derived value's extract, a term's pattern) as a regular expression: any / in it is the text's own. */
    public static function pattern(string $p): string
    {
        return '~' . str_replace('~', '\~', $p) . '~u';
    }

    /** Text folded as fit words and column names are compared: lower case, no accents, words apart by single spaces. */
    public static function fold(string $s): string
    {
        $f = \App\Lib\Harvester\Language\TextUnits::fold($s);
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $f)));
    }
}
