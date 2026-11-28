<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

use App\Lib\Harvester\Entity\Normalizer;

/**
 * A data API's records as the search's candidate rows ({data, provenance}), every value taken from the record alone:
 * - each column of the search gets the field whose column words its name holds best (ApiDescription::fields(): `columns`, the
 *   field's own id too), a field of a type the column can hold (a url column only a url, a date column only a date, a number or
 *   price column only an amount); each field fills one column at most; the identity column, when no field matched it, the
 *   record's identity field;
 * - a field's value is its first source (`from`) the record holds, a value its `none` lists being none: a multilingual value in
 *   the request's language, else English, else any; a list as its `list` says (first, all, latest, earliest); a country's code as
 *   its name in the request's language; a date as YYYY-MM-DD; an amount (`money`) the record's own value, else its lots' summed
 *   (one value every lot repeats is that value), with its currency; a label its words; else its first `template` the record's
 *   fields fill (a url made of them); the record's derived values (record.derive) are its fields too;
 * - each row's provenance names the record as each value's source: the API, the record's id and own page (the row's link; never
 *   read when the description says so), its identity keys (record.keys: the same repository, paper or channel from any source
 *   is one row), the record as used (record.fields: each source field as the record gave it, a multilingual one in the
 *   language taken) and as text (record_text: what the evidence gate checks each value against), each column's source fields
 *   (record_fields) and the record's own writing of a value that is not it (raw: IRL for Ireland, the lots of a sum); the
 *   record's country (page_countries) and town and country (address) are its place's evidence for the usual checks;
 * - a phone or an email column takes only a field of that type, an organisation's published business contact (an email only
 *   a role mailbox: info@, contact@, never a person's); a field the record's opt-out flag suppresses (`suppress_when`) gives no
 *   value, and a record the description drops (record.drop: a masked person) is no row (dropped() says why);
 * - with data_api_terms on, a search whose rows are sold or redistributed gets no field its API's terms keep out of a sold
 *   dataset (a field's `no_resale`: a publisher's abstract).
 */
final class RecordMapper
{
    /** @var array<string, string> column => field id */
    private readonly array $columns;
    private readonly string $language;
    /** The search's identity column (its row's name): a record with no value for it is no row. */
    private readonly ?string $identity;

    /**
     * @param list<mixed> $schema the search's columns (Field objects or arrays with name and type)
     * @param string $language the request's language (ISO 639-1; '' or unknown: English)
     * @param ?DataUse $use the search's ask (data_api_terms): sold or redistributed rows take no field a sold dataset may not carry
     */
    public function __construct(private readonly ApiDescription $api, array $schema, string $language = 'en', private readonly ?DataUse $use = null)
    {
        $this->language = IsoCodes::language($language) ?? 'en';
        $this->columns = self::match($api, $schema, $use !== null && $use->use() === DataUse::RESALE && ApiTerms::on());
        $this->identity = Normalizer::identityFieldName($schema);
    }

    /** Why the description drops a record for this search (a masked person; a unit that opposes prospecting, from sold rows); null when it is a row like any. */
    public function dropped(array $record): ?string
    {
        return $this->api->dropped($this->api->prepare($record), $this->use);
    }

    /** @return array<string, string> column => the field that fills it */
    public function columns(): array
    {
        return $this->columns;
    }

    /**
     * One record as a candidate row, or null when it gives no value for the row's name (the identity column) or no id.
     *
     * @param array<string, mixed> $record
     * @return ?array{data: array<string, string>, provenance: array<string, mixed>}
     */
    public function candidate(array $record, string $query, int $page): ?array
    {
        $record = $this->api->prepare($record);
        $id = ApiDescription::at($record, $this->api->idField());
        $id = is_scalar($id) ? trim((string) $id) : '';
        if ($id === '' || $this->api->dropped($record, $this->use) !== null) { return null; }
        $data = [];
        $raw = [];
        $paths = [];
        $used = [];
        $made = [];
        foreach ($this->columns as $column => $field) {
            $v = $this->value($field, $record);
            if ($v === null) { continue; }
            $data[$column] = $v['value'];
            if ($v['raw'] !== null && $v['raw'] !== $v['value']) { $raw[$column] = $v['raw']; }
            $paths[$column] = $v['paths'];
            $used += $v['used'];
            if (!empty($v['made'])) { $made[$field] = $v['value']; }
        }
        if ($this->identity !== null && !isset($data[$this->identity])) { return null; }
        $url = $this->api->pageOf($record);
        $keys = $this->api->keysOf($record);
        $prov = ['source' => 'data_api', 'api' => $this->api->id(), 'query' => $query, 'page' => $page, 'record_id' => $id]
            + ($url !== '' ? ['url' => $url] : [])
            + ($this->api->pageReadable() ? [] : ['readable' => false])
            + ['record' => ['api' => $this->api->id(), 'version' => $this->api->version(), 'id' => $id] + ($url !== '' ? ['url' => $url] : [])
                + ($keys !== [] ? ['keys' => $keys] : []) + ['fields' => $used],
                'record_fields' => $paths]
            + ($raw !== [] ? ['raw' => $raw] : [])
            // The record as the text its values are checked against (the evidence gate): each field used, the addresses made of them.
            + ['record_text' => self::text($used, $made, $url)]
            // Its terms' age limit (data_api_terms): when its values must be read again or are cleared (ValueExpiry).
            + (ApiTerms::on() && ($expires = $this->api->terms()->expiresAt(\App\Lib\Clock::now())) !== null ? ['expires_at' => $expires] : []);
        return ['data' => $data, 'provenance' => $prov + $this->place($record)];
    }

    /**
     * The record's fields this search's columns and the record's place take, each as the record writes its path (a derived
     * value: the fields it is derived from): what a page of records needs before it is mapped (a detail call is made only when
     * one of its fields is among them: DataApiTool).
     *
     * @return list<string>
     */
    public function sourcePaths(): array
    {
        $fields = $this->api->fields();
        $paths = [];
        $ids = array_values($this->columns);
        $place = $this->api->placeFields();
        foreach ([$place['country'], $place['city']] as $p) { if ($p !== null) { $ids[] = $p; } }
        foreach (array_unique($ids) as $id) {
            $spec = $fields[$id] ?? [];
            foreach ((array) ($spec['from'] ?? []) as $p) { $paths[] = (string) $p; }
            if (is_string($spec['lots'] ?? null)) { $paths[] = $spec['lots']; }
            foreach ((array) ($spec['currency'] ?? []) as $p) { $paths[] = (string) $p; }
            foreach ((array) ($spec['template'] ?? []) as $t) {
                if (preg_match_all('/\{([^{}]+)\}/', (string) $t, $m) > 0) { array_push($paths, ...$m[1]); }
            }
        }
        // A derived value's own sources (its `from`) are what it needs.
        $out = [];
        foreach (array_unique($paths) as $p) {
            $from = $this->api->derivedFrom($p);
            array_push($out, ...($from !== [] ? $from : [$p]));
        }
        return array_values(array_unique($out));
    }

    /**
     * The record as text, one line a value ("stargazers_count: 3705"): every field a value came from as the record gave it, and the
     * addresses made of its fields (a column's link, the record's own page), so a value is checked against what the record says.
     *
     * @param array<string, mixed> $used
     * @param array<string, string> $made field id => the address its template made
     */
    private static function text(array $used, array $made, string $page): string
    {
        $lines = [];
        $add = static function (string $k, mixed $v) use (&$lines, &$add): void {
            if (is_array($v)) { foreach ($v as $x) { $add($k, $x); } return; }
            if ($v === null) { return; }
            // A flag as the record writes it (a label's value is checked against it).
            if (is_bool($v)) { $lines[] = $k . ': ' . ($v ? 'true' : 'false'); return; }
            if (is_scalar($v) && trim((string) $v) !== '') { $lines[] = $k . ': ' . trim((string) $v); }
        };
        foreach ($used as $path => $v) { $add((string) $path, $v); }
        foreach ($made as $field => $v) { $lines[] = $field . ': ' . $v; }
        if ($page !== '') { $lines[] = 'page: ' . $page; }
        return mb_substr(implode("\n", array_values(array_unique($lines))), 0, \App\Lib\Engine\Evidence\ProviderRecord::MAX_CHARS);
    }

    /**
     * The record's place as the usual checks read a source's: its country (alpha-2, page_countries) and its town and country
     * (address), from the description's place fields.
     *
     * @return array<string, mixed>
     */
    private function place(array $record): array
    {
        $p = $this->api->placeFields();
        $out = [];
        $country = $p['country'] !== null ? $this->value($p['country'], $record) : null;
        $code = $country !== null ? IsoCodes::alpha2((string) $country['raw']) : null;
        if ($code !== null) { $out['page_countries'] = [$code]; }
        $city = $p['city'] !== null ? $this->value($p['city'], $record) : null;
        $address = implode(', ', array_filter([$city['value'] ?? '', $country['value'] ?? ''], 'strlen'));
        if ($address !== '') { $out['address'] = $address; }
        return $out;
    }

    /**
     * A field's value in a record, with the record's own writing of it (raw), the source fields it came from (paths) and those
     * fields as the record gave them (used); null when the record holds none.
     *
     * @return ?array{value: string, raw: ?string, paths: list<string>, used: array<string, mixed>}
     */
    private function value(string $field, array $record, ?string $language = null): ?array
    {
        $spec = $this->api->fields()[$field] ?? null;
        if ($spec === null) { return null; }
        $type = (string) $spec['type'];
        // The record's opt-out flag (a business that refuses marketing): the field gives no value for it.
        if (is_array($spec['suppress_when'] ?? null) && ApiDescription::flagged($record, $spec['suppress_when'])) { return null; }
        if ($type === 'money') { return $this->money($spec, $record); }
        // Values that say there is none (GitHub's NOASSERTION licence, a count of 0 a channel hides).
        $none = array_map(static fn($x): string => mb_strtolower(trim((string) $x)), (array) ($spec['none'] ?? []));
        foreach ((array) ($spec['from'] ?? []) as $path) {
            $v = ApiDescription::at($record, (string) $path);
            if (is_scalar($v) && in_array(mb_strtolower(trim((string) $v)), $none, true)) { continue; }
            if (self::empty($v)) { continue; }
            $used = $v;
            if (!empty($spec['multilingual']) && is_array($v) && !array_is_list($v)) {
                $lang = $this->pick(array_keys($v), $language ?? $this->language);
                if ($lang === null) { continue; }
                $v = $v[$lang];
                $used = [$lang => $v];
            }
            $out = $this->typed($type, $spec, $v);
            if ($out === null) { continue; }
            return ['value' => $out[0], 'raw' => $out[1], 'paths' => [(string) $path], 'used' => [(string) $path => $used], 'made' => false];
        }
        // Else an address (or a value) made of the record's fields, the first template whose fields it holds.
        foreach ((array) ($spec['template'] ?? []) as $template) {
            $v = ApiDescription::fill((string) $template, $record);
            if ($v === null) { continue; }
            preg_match_all('/\{([^{}]+)\}/', (string) $template, $m);
            $used = [];
            foreach ($m[1] as $path) { $used[$path] = ApiDescription::at($record, $path); }
            // A country the description writes for every record (a national registry's "FR"): its name, as a record's country is.
            if ($type === 'country' && ($c = $this->typed('country', $spec, $v)) !== null) {
                return ['value' => $c[0], 'raw' => $c[1], 'paths' => array_values($m[1]), 'used' => $used, 'made' => true];
            }
            return ['value' => $v, 'raw' => null, 'paths' => array_values($m[1]), 'used' => $used, 'made' => true];
        }
        return null;
    }

    /**
     * A value of a type as a column holds it, and the record's own writing when that differs: [value, raw]; null when none.
     *
     * @param array<string, mixed> $spec
     * @return ?array{0: string, 1: ?string}
     */
    private function typed(string $type, array $spec, mixed $v): ?array
    {
        // A label reads a record's true and false as words ("true", "false": an opt-out flag, an archived repository).
        $list = array_values(array_filter(array_map(static fn($x): string => is_bool($x) && $type === 'label' ? ($x ? 'true' : 'false') : (is_scalar($x) ? trim((string) $x) : ''),
            is_array($v) ? array_values($v) : [$v]), 'strlen'));
        if ($list === []) { return null; }
        $mode = (string) ($spec['list'] ?? 'first');
        switch ($type) {
            case 'date':
                $days = array_values(array_filter(array_map([self::class, 'day'], $list)));
                if ($days === []) { return null; }
                $day = match ($mode) { 'latest' => max($days), 'earliest' => min($days), default => $days[0] };
                $written = array_values(array_unique($list));
                return [$day, count($written) === 1 ? $written[0] : implode(', ', $written)];
            case 'country':
                $code = $list[0];
                $two = IsoCodes::alpha2($code);
                if ($two === null) { return [$code, null]; }
                return [self::countryName($two, $this->language), $code];
            case 'label':
                $labels = (array) ($spec['labels'] ?? []);
                return [(string) ($labels[$list[0]] ?? $list[0]), $list[0]];
            case 'codes':
                return [implode(', ', array_values(array_unique($list))), null];
            case 'phone':
                // A number as the record writes it (a "tel:" address its number): at least 6 digits, else none.
                $p = trim((string) preg_replace('/^tel:/i', '', $list[0]));
                return preg_match_all('/\d/', $p) >= 6 && preg_match('/^[+()\d][\d\s().\/-]*(?:\s*(?:ext\.?|x)\s*\d+)?$/i', $p) === 1 ? [$p, $list[0]] : null;
            case 'email':
                // An organisation's role mailbox only (info@, contact@): an address that may be a person's is never a value.
                $e = mb_strtolower(trim((string) preg_replace('/^mailto:/i', '', $list[0])));
                return filter_var($e, FILTER_VALIDATE_EMAIL) !== false && \App\Lib\Harvester\Entity\MatchVocabulary::isRoleMailbox($e) ? [$e, $list[0]] : null;
            default:
                $text = $mode === 'all' ? implode('; ', array_values(array_unique($list))) : $list[0];
                if (!empty($spec['html'])) {
                    // HTML text (WordPress.org's plugin names): its words, the record's own writing kept.
                    // A tag is a space between words ("<h4>Question</h4>What" is two words).
                    $plain = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('/<[^>]*>/', ' $0 ', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                    $plain = (string) preg_replace('/\s+([,.;:!?)])/u', '$1', $plain);
                    return $plain === '' ? null : [$plain, $plain !== $text ? $text : null];
                }
                return [$text, null];
        }
    }

    /**
     * An amount with its currency: the record's own value (`from`), else its lots' (`lots`) summed, or the one value every lot
     * repeats; the currency from the first of `currency` the record holds.
     *
     * @param array<string, mixed> $spec
     * @return ?array{value: string, raw: ?string, paths: list<string>, used: array<string, mixed>}
     */
    private function money(array $spec, array $record): ?array
    {
        $amount = null;
        $raw = null;
        $paths = [];
        $used = [];
        foreach ((array) $spec['from'] as $path) {
            $v = ApiDescription::at($record, (string) $path);
            $v = is_array($v) ? ($v[0] ?? null) : $v;
            if (is_scalar($v) && is_numeric(trim((string) $v))) { $amount = self::amount((float) $v, trim((string) $v)); $paths[] = (string) $path; $used[(string) $path] = $v; break; }
        }
        if ($amount === null && is_string($spec['lots'] ?? null)) {
            $lots = array_values(array_filter((array) ApiDescription::at($record, $spec['lots']), static fn($x): bool => is_scalar($x) && is_numeric(trim((string) $x))));
            if ($lots !== []) {
                $values = array_map(static fn($x): float => (float) $x, $lots);
                $amount = count(array_unique($values)) === 1 ? self::amount($values[0], trim((string) $lots[0])) : self::amount(array_sum($values), null);
                $raw = count(array_unique($values)) === 1 ? null : implode(' + ', array_map(static fn($x): string => trim((string) $x), $lots));
                $paths[] = $spec['lots'];
                $used[$spec['lots']] = $lots;
            }
        }
        if ($amount === null) { return null; }
        $currency = '';
        foreach ((array) ($spec['currency'] ?? []) as $path) {
            $c = ApiDescription::at($record, (string) $path);
            $c = is_array($c) ? ($c[0] ?? null) : $c;
            if (is_scalar($c) && trim((string) $c) !== '') { $currency = strtoupper(trim((string) $c)); $paths[] = (string) $path; $used[(string) $path] = $c; break; }
        }
        $value = $amount . ($currency !== '' ? ' ' . $currency : '');
        return ['value' => $value, 'raw' => $raw !== null ? $raw . ($currency !== '' ? ' ' . $currency : '') : null, 'paths' => $paths, 'used' => $used];
    }

    /** An amount as the record writes it (a whole one without its zero decimals), a sum with at most two decimals. */
    private static function amount(float $v, ?string $written): string
    {
        if ($written !== null && preg_match('/^\d+(?:\.\d+)?$/', $written) === 1) {
            return str_contains($written, '.') ? rtrim(rtrim($written, '0'), '.') : $written;
        }
        return rtrim(rtrim(sprintf('%.2f', $v), '0'), '.');
    }

    /** The language key to take of a multilingual value: the request's, else English, else the first (mul: any). @param list<string|int> $keys */
    private function pick(array $keys, string $language): ?string
    {
        $keys = array_map('strval', $keys);
        foreach ([$language, 'en'] as $want) {
            foreach ($keys as $k) { if (IsoCodes::language($k) === $want) { return $k; } }
        }
        return $keys[0] ?? null;
    }

    /** A day (YYYY-MM-DD) from an API's date ("2028-08-30Z", "2028-07-31+01:00", "2028-07-31T12:00:00"); null when none. */
    public static function day(string $s): ?string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim($s), $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "$m[1]-$m[2]-$m[3]" : null;
    }

    /** A country's name in a language (PHP intl's names), else its code. */
    public static function countryName(string $alpha2, string $language): string
    {
        if (!class_exists(\Locale::class)) { return $alpha2; }
        $n = (string) \Locale::getDisplayRegion('-' . $alpha2, $language !== '' ? $language : 'en');
        return $n !== '' && $n !== $alpha2 ? $n : $alpha2;
    }

    private static function empty(mixed $v): bool
    {
        return $v === null || $v === '' || $v === [] || (is_string($v) && trim($v) === '');
    }

    /**
     * The search's columns matched to the API's fields: for each pair whose types fit, the longest of the field's column words
     * (its id among them) the column's name holds as whole words scores it (a name that is those words alone more); the best
     * pairs first, each column and each field once. The identity column no field matched takes the record's identity field.
     *
     * @param list<mixed> $schema
     * @param bool $resale the rows are sold or redistributed: a field a sold dataset may not carry (`no_resale`) fills no column
     * @return array<string, string>
     */
    private static function match(ApiDescription $api, array $schema, bool $resale = false): array
    {
        $fields = $resale ? array_filter($api->fields(), static fn(array $f): bool => ($f['no_resale'] ?? false) !== true) : $api->fields();
        $pairs = [];
        $columns = [];
        foreach (array_values($schema) as $ci => $f) {
            [$name, $type] = self::describe($f);
            if ($name === '') { continue; }
            $columns[$name] = $type;
            $words = ' ' . ApiDescription::fold(str_replace('_', ' ', $name)) . ' ';
            $fi = 0;
            foreach ($fields as $id => $spec) {
                $fi++;
                if (!self::fits($type, (string) $spec['type'])) { continue; }
                $best = 0;
                foreach ([str_replace('_', ' ', (string) $id), ...array_map('strval', (array) ($spec['columns'] ?? []))] as $phrase) {
                    $p = ApiDescription::fold($phrase);
                    if ($p === '' || !str_contains($words, ' ' . $p . ' ')) { continue; }
                    $score = 10 * count(explode(' ', $p)) + (trim($words) === $p ? 5 : 0);
                    $best = max($best, $score);
                }
                if ($best > 0) { $pairs[] = [-$best, $ci, $fi, $name, (string) $id]; }
            }
        }
        usort($pairs, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        $out = [];
        $taken = [];
        foreach ($pairs as [, , , $column, $field]) {
            if (isset($out[$column]) || isset($taken[$field])) { continue; }
            $out[$column] = $field;
            $taken[$field] = true;
        }
        $identity = Normalizer::identityFieldName($schema);
        $fallback = $api->identityField();
        if ($identity !== null && !isset($out[$identity]) && !isset($taken[$fallback]) && self::fits($columns[$identity] ?? 'string', (string) ($fields[$fallback]['type'] ?? 'text'))) {
            $out[$identity] = $fallback;
        }
        // In the schema's order.
        $ordered = [];
        foreach (array_keys($columns) as $c) { if (isset($out[$c])) { $ordered[$c] = $out[$c]; } }
        return $ordered;
    }

    /** Whether a column of a type can hold a field of a type. */
    private static function fits(string $column, string $field): bool
    {
        $c = strtolower(trim($column));
        // Contact columns take only an organisation's published contact of their type (ApiDescription::CONTACT_TYPES), and such
        // a field fills no other typed column.
        if ($c === 'phone' || $c === 'email') { return $field === $c; }
        if (in_array($field, ApiDescription::CONTACT_TYPES, true)) { return in_array($c, ['string', 'text'], true); }
        if ($c === 'url') { return $field === 'url'; }
        if ($c === 'date' || $c === 'datetime') { return $field === 'date'; }
        if (\App\Lib\Harvester\Validators\ValueCleaner::isNumberType($c) || in_array($c, ['price', 'money', 'currency_amount'], true)) { return in_array($field, ['money', 'number'], true); }
        if (in_array($c, ['boolean', 'bool'], true)) { return false; }
        return true;
    }

    /** @return array{0: string, 1: string} a column's name and type */
    private static function describe(mixed $f): array
    {
        if ($f instanceof \App\Lib\Harvester\Field) { return [$f->name, strtolower($f->type)]; }
        if (is_array($f)) { return [(string) ($f['name'] ?? ''), strtolower((string) ($f['type'] ?? 'string'))]; }
        return [is_string($f) ? $f : '', 'string'];
    }
}
