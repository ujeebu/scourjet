<?php

declare(strict_types=1);

namespace App\Lib\Engine\Evidence;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\Normalizer;
use App\Lib\Harvester\Parked;

/**
 * ScourJet's promise held by rules (the parked change evidence_gate): every value kept is shown on the page, or the provider's
 * record (a Maps place, a Jobs posting), it cites. After a row's values are read and merged and before the row is stored or
 * updated, each value is checked (ValueMatch, no model) against its own source's text, the pages the search already read
 * (EvidencePages: nothing is read for it):
 *
 * - shown there: kept as it is;
 * - not shown there, shown on another page (or record) read for the row: kept, cited to that page;
 * - shown on none of the texts read so far, its sources' saved copies are looked up again (a copy the pass saved since the
 *   gate first read the page: a fill's full copy, which keeps the dateline the filtered copy drops);
 * - shown on none: dropped, its cell left empty ("dropped: not on its page"), counted per column (EvidenceTally);
 * - its source not kept (a page the cache did not save, a Maps place from before records were kept): unchecked, kept.
 *
 * A yes or a no is never checked. The row's identity (its name) dropped drops the row: a row without its name is no row, as
 * the pass leaves out any row whose required name is empty.
 */
final class EvidenceGate
{
    /** The parked change (app/Config/parked.json). */
    public const SWITCH = 'evidence_gate';

    /** Why a value's source has no text to check against. */
    public const NOT_KEPT = 'its page was not kept';

    /**
     * The line the reader is told with the switch on (Extract\LlmExtractor, SingleRecordExtractor): a column is filled only
     * from what the page shows, never from what the model knows of the entry.
     */
    public const READER_LINE = 'Fill a field only with what this page itself shows for that entry; leave it empty when the page does not show it. '
        . 'Never fill a field from what you know or assume about the entry, from what is usual for its kind, or from the address, '
        . 'language or country of the site.';

    /** @var array<string, string> field => type */
    private readonly array $types;
    private readonly ?string $identity;

    /** Whose a value is, read by a local model where the rules leave it open (the parked model_entity_check; null: off). */
    private ?EntityCheck $entities = null;

    /** @param list<\App\Lib\Harvester\Field>|list<array<string, mixed>> $schema */
    public function __construct(public readonly EvidencePages $pages, private readonly array $schema)
    {
        $types = [];
        foreach ($schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if ($name !== '') { $types[$name] = strtolower($type); }
        }
        $this->types = $types;
        $this->identity = Normalizer::identityFieldName($schema);
    }

    public static function on(): bool
    {
        return Parked::on(self::SWITCH);
    }

    public function identity(): ?string
    {
        return $this->identity;
    }

    /**
     * A value its page shows is also checked to be said of the row's entity there (EntityCheck, the parked
     * model_entity_check): one said of another entry is not shown for this one, re-cited to another source that shows it for
     * it, else dropped. Null: off.
     */
    public function useEntityCheck(?EntityCheck $check): void
    {
        $this->entities = $check;
    }

    /** What the entity check has to say (the local models did not answer), once. @return list<string> */
    public function notices(): array
    {
        return $this->entities?->drainNotices() ?? [];
    }

    /**
     * Each value on its source, else another of the row's sources.
     *
     * @param array<string, mixed> $values field => value
     * @param array<string, string> $sources field => its source's key (a page's URL, or EvidencePages::recordKey())
     * @param array<string, mixed> $raw field => the page's own writing of the value, when the row holds another form of it
     * @param list<string> $others the row's other sources' keys, in the order they are tried
     * @return array{kept: array<string, string>, recited: array<string, string>, dropped: array<string, string>, unchecked: array<string, string>, identity: bool, other?: array<string, string>}
     *         field => the key it is cited to (kept, recited), the key it was not shown on (dropped), why it was not checked
     *         (unchecked); identity: the row's name was dropped; other (with the entity check): field => the name its page
     *         said it of, the value then re-cited or dropped
     */
    public function check(array $values, array $sources, array $raw, array $others): array
    {
        $out = ['kept' => [], 'recited' => [], 'dropped' => [], 'unchecked' => [], 'identity' => false];
        foreach ($values as $field => $value) {
            $field = (string) $field;
            if (!is_scalar($value) || is_bool($value) || !Words::filled($value)) { continue; }
            $forms = array_values(array_unique(array_filter([trim((string) $value), is_scalar($raw[$field] ?? null) ? trim((string) $raw[$field]) : ''], 'strlen')));
            $type = $this->types[$field] ?? '';
            $own = (string) ($sources[$field] ?? '');
            $verdict = $this->verdictOn($forms, $field, $type, $own);
            if ($verdict === ValueMatch::UNCHECKED) { $out['unchecked'][$field] = 'yes or no'; continue; }
            if ($verdict === ValueMatch::FOUND) { $out['kept'][$field] = $own; continue; }
            $at = $this->elsewhere($forms, $field, $type, $own, $others);
            // Shown on none of the texts read so far: a copy of one of its sources saved since the gate read it (a fill's full
            // copy of the page, with the dateline the filtered copy drops) is read too before the value is let go.
            if ($at === null && $this->pages->refresh([$own, ...$others])) {
                $verdict = $this->verdictOn($forms, $field, $type, $own);
                if ($verdict === ValueMatch::FOUND) { $out['kept'][$field] = $own; continue; }
                $at = $this->elsewhere($forms, $field, $type, $own, $others);
            }
            if ($at !== null) { $out['recited'][$field] = $at; continue; }
            if ($verdict === null) { $out['unchecked'][$field] = self::NOT_KEPT; continue; }
            $out['dropped'][$field] = $own;
            if ($field === $this->identity) { $out['identity'] = true; }
        }
        return $this->entities !== null && !$out['identity'] ? $this->whose($out, $values, $raw, $others) : $out;
    }

    /**
     * The values kept on a page that the entity check reads as another entry's there (EntityCheck::OTHER): each tried on the
     * row's other sources (a provider's record is one entity's; another page must show it for this entry), re-cited to the
     * first that does, else dropped. `other` keeps, by field, the name it was said of.
     *
     * @param array<string, mixed> $out check()'s verdict
     * @param array<string, mixed> $values @param array<string, mixed> $raw @param list<string> $others
     * @return array<string, mixed>
     */
    private function whose(array $out, array $values, array $raw, array $others): array
    {
        $name = EntityCheck::nameOf($values, $this->schema);
        if ($name === '') { return $out; }
        $items = [];
        foreach ($out['kept'] as $field => $key) {
            $item = $this->item((string) $field, $values[$field] ?? null, (string) $key, $name);
            if ($item !== null) { $items[] = $item; }
        }
        if ($items === []) { return $out; }
        foreach ($this->entities->check($name, $items) as $field => $v) {
            if ($v['verdict'] !== EntityCheck::OTHER) { continue; }
            $own = (string) $out['kept'][$field];
            unset($out['kept'][$field]);
            $out['other'][$field] = (string) ($v['said_of'] ?? '');
            $forms = array_values(array_unique(array_filter([trim((string) $values[$field]), is_scalar($raw[$field] ?? null) ? trim((string) $raw[$field]) : ''], 'strlen')));
            $at = null;
            foreach ($others as $key) {
                if ($key === $own || $key === '' || $this->verdictOn($forms, (string) $field, $this->types[$field] ?? '', $key) !== ValueMatch::FOUND) { continue; }
                $there = EvidencePages::isRecord($key) ? null : $this->item((string) $field, $values[$field], $key, $name);
                if ($there === null || ($this->entities->check($name, [$there])[$field]['verdict'] ?? '') !== EntityCheck::OTHER) { $at = $key; break; }
            }
            if ($at !== null) { $out['recited'][$field] = $at; } else { $out['dropped'][$field] = $own; }
        }
        return $out;
    }

    /**
     * A kept value as the entity check reads it: on a page (a provider's record is one entity's own), not the name, not a link
     * or a list of people (they name their own). Null when it is not read.
     *
     * @return ?array{key: string, value: string, text: string}
     */
    private function item(string $field, mixed $value, string $key, string $name): ?array
    {
        if ($field === $this->identity || !is_scalar($value) || EvidencePages::isRecord($key) || trim((string) $value) === $name) { return null; }
        $page = $this->pages->page($key);
        if ($page === null) { return null; }
        [$found, $rule] = ValueMatch::check((string) $value, $field, $page, $this->types[$field] ?? '');
        if ($found !== ValueMatch::FOUND || in_array($rule, ['link', 'names'], true)) { return null; }
        return ['key' => $field, 'value' => trim((string) $value), 'text' => (string) ($page['text'] ?? $page['raw'])];
    }

    /** The first of the row's other sources that shows the value, or null. @param list<string> $forms @param list<string> $others */
    private function elsewhere(array $forms, string $field, string $type, string $own, array $others): ?string
    {
        foreach ($others as $key) {
            if ($key === $own || $key === '') { continue; }
            if ($this->verdictOn($forms, $field, $type, $key) === ValueMatch::FOUND) { return $key; }
        }
        return null;
    }

    /** FOUND, MISSING or UNCHECKED on the key's text; null when it has none. @param list<string> $forms */
    private function verdictOn(array $forms, string $field, string $type, string $key): ?string
    {
        $page = $this->pages->page($key);
        if ($page === null) {
            // A yes or a no needs no text to be left unchecked.
            return $forms !== [] && ValueMatch::check($forms[0], $field, ValueMatch::page('', ''), $type)[0] === ValueMatch::UNCHECKED ? ValueMatch::UNCHECKED : null;
        }
        $last = ValueMatch::MISSING;
        foreach ($forms as $f) {
            $v = ValueMatch::check($f, $field, $page, $type)[0];
            if ($v === ValueMatch::FOUND) { return $v; }
            if ($v === ValueMatch::UNCHECKED) { $last = $v; }
        }
        return $last;
    }

    /**
     * A listing's values on its own sources (the engine's row hook: Service\Pass\PassRowWriter): each value's own page (the
     * page it was read on: `field_urls`, else the listing's), or the provider's record it came from (`record`, `record_text`:
     * Discovery\CandidateRows), against the listing's other sources (its page, its entry's own page, the pages its other
     * values were read on, its record). The listing comes back with the values dropped taken out and the values re-cited
     * pointing at their page (`field_urls`, `field_records`).
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $source the listing's provenance
     * @return array{fields: array<string, mixed>, source: array<string, mixed>, verdict: array<string, mixed>, dropped: array<string, mixed>}
     *         dropped: field => the value taken out
     */
    public function listing(array $fields, array $source): array
    {
        [$sources, $others] = $this->listingSources($fields, $source);
        $raw = is_array($source['raw'] ?? null) ? $source['raw'] : [];
        $verdict = $this->check($fields, $sources, $raw, $others);
        $dropped = [];
        foreach (array_keys($verdict['dropped']) as $f) {
            $dropped[$f] = $fields[$f];
            unset($fields[$f]);
        }
        foreach ($verdict['recited'] as $f => $key) { $source = $this->citedTo($source, (string) $f, $key); }
        return ['fields' => $fields, 'source' => $source, 'verdict' => $verdict, 'dropped' => $dropped];
    }

    /**
     * The values a listing's sources did not show, tried on the pages and records read for the stored row it merges into
     * (its values' sources, its listings, their entries' own pages): those one shows come back cited to it.
     *
     * @param array<string, mixed> $dropped field => value (listing()'s)
     * @param array<string, mixed> $source the listing's provenance
     * @return array{fields: array<string, mixed>, source: array<string, mixed>, recited: array<string, string>}
     */
    public function onRow(array $dropped, array $source, DatasetRow $row): array
    {
        $others = $this->rowSources($row);
        $raw = is_array($source['raw'] ?? null) ? $source['raw'] : [];
        $back = [];
        $recited = [];
        foreach ($dropped as $f => $v) {
            $verdict = $this->check([$f => $v], [], $raw, $others);
            if (isset($verdict['recited'][$f])) {
                $back[$f] = $v;
                $recited[$f] = $verdict['recited'][$f];
                $source = $this->citedTo($source, (string) $f, $verdict['recited'][$f]);
            }
        }
        return ['fields' => $back, 'source' => $source, 'recited' => $recited];
    }

    /**
     * A stored row's update (a gap fill, a detail read, a reveal: Service\Engine\DatasetFillStore) through the gate: each value
     * the update brought (a field it filled or changed, with the field source it added) checked on the page or record that
     * source cites, else on another source of the row. Shown on none, the field keeps what it held (a fill's stays empty)
     * and the update's sources for it go; shown on another, its source cites that one. An update never drops a row: its name
     * keeps what it held.
     *
     * @return array{row: DatasetRow, verdict: array<string, mixed>, values: array<string, mixed>} the row as stored, the
     *         verdict on the values the update brought (identity always false), those values
     */
    public function update(DatasetRow $before, DatasetRow $after): array
    {
        $values = [];
        $own = [];
        $raw = [];
        $added = [];
        foreach ($after->fields as $f => $v) {
            $f = (string) $f;
            if (!is_scalar($v) || is_bool($v) || trim((string) $v) === '') { continue; }
            $was = $before->fields[$f] ?? null;
            if (is_scalar($was) && (string) $was === (string) $v) { continue; }
            $had = array_map('json_encode', (array) ($before->fieldSources[$f] ?? []));
            $new = array_values(array_filter((array) ($after->fieldSources[$f] ?? []), static fn($e): bool => is_array($e) && !in_array(json_encode($e), $had, true)));
            $entry = null;
            foreach ($new as $e) { if (is_scalar($e['value'] ?? null) && (string) $e['value'] === (string) $v) { $entry = $e; } }
            $entry ??= $new === [] ? null : $new[count($new) - 1];
            $url = is_array($entry) ? trim((string) ($entry['url'] ?? '')) : '';
            if ($url === '') { continue; }   // no source the update added: nothing it read
            $values[$f] = $v;
            $own[$f] = self::recordKind($entry) !== '' || Words::isMaps($url) ? EvidencePages::recordKey($url) : $url;
            if (is_scalar($entry['raw'] ?? null)) { $raw[$f] = (string) $entry['raw']; }
            $added[$f] = array_map('json_encode', $new);
        }
        if ($values === []) { return ['row' => $after, 'verdict' => ['kept' => [], 'recited' => [], 'dropped' => [], 'unchecked' => [], 'identity' => false], 'values' => []]; }
        $verdict = $this->check($values, $own, $raw, $this->rowSources($before));
        $verdict['identity'] = false;
        $fields = $after->fields;
        $sources = $after->fieldSources;
        foreach (array_keys($verdict['dropped']) as $f) {
            if (array_key_exists($f, $before->fields)) { $fields[$f] = $before->fields[$f]; } else { unset($fields[$f]); }
            $keep = array_values(array_filter((array) ($sources[$f] ?? []), static fn($e): bool => !in_array(json_encode($e), $added[$f], true)));
            if ($keep === []) { unset($sources[$f]); } else { $sources[$f] = $keep; }
        }
        foreach ($verdict['recited'] as $f => $key) {
            foreach ((array) ($sources[$f] ?? []) as $i => $e) {
                if (!is_array($e) || !in_array(json_encode($e), $added[$f], true)) { continue; }
                $url = EvidencePages::urlOf($key);
                $sources[$f][$i] = ['url' => $url, 'host' => strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''))] + $e;
                $kind = $this->pages->kindOf($key);
                if ($kind !== '') { $sources[$f][$i]['record'] = $kind; } else { unset($sources[$f][$i]['record']); }
            }
        }
        $row = $verdict['dropped'] === [] && $verdict['recited'] === [] ? $after : $after->with(['fields' => $fields, 'fieldSources' => $sources]);
        return ['row' => $row, 'verdict' => $verdict, 'values' => $values];
    }

    /**
     * Each value's own source and the listing's sources (records registered with the pages).
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $source
     * @return array{0: array<string, string>, 1: list<string>}
     */
    public function listingSources(array $fields, array $source): array
    {
        $url = trim((string) ($source['url'] ?? ''));
        $kind = self::recordKind($source);
        $text = is_string($source['record_text'] ?? null) ? $source['record_text'] : '';
        if ($kind !== '' && $url !== '' && $text !== '') { $this->pages->record($url, $text, $kind); }
        // A provider's record (or a Maps place, never a page) is its values' source; else the page the listing was read on.
        $base = $url === '' ? '' : ($kind !== '' || Words::isMaps($url) || ($source['readable'] ?? true) === false ? EvidencePages::recordKey($url) : $url);
        $fieldUrls = is_array($source['field_urls'] ?? null) ? $source['field_urls'] : [];
        $fieldRecords = is_array($source['field_records'] ?? null) ? $source['field_records'] : [];
        $sources = [];
        foreach (array_keys($fields) as $f) {
            $f = (string) $f;
            $at = is_string($fieldUrls[$f] ?? null) && $fieldUrls[$f] !== '' ? $fieldUrls[$f] : null;
            $sources[$f] = $at === null ? $base : (($fieldRecords[$f] ?? '') !== '' ? EvidencePages::recordKey($at) : $at);
        }
        $others = [$base, ...array_values($sources)];
        foreach ([$source['detail_url'] ?? null, ...array_values($fieldUrls)] as $u) {
            if (is_string($u) && trim($u) !== '' && !Words::isMaps($u)) { $others[] = trim($u); }
        }
        return [$sources, array_values(array_unique(array_filter($others, 'strlen')))];
    }

    /**
     * The kind of provider record a source is ('' a page): a Maps place's or a Jobs posting's (`record`: its kind), or a data
     * API's record (`record`: {api, id, ...}, its text kept beside: Engine\DataApi\RecordMapper), named data_api:<id>.
     *
     * @param array<string, mixed> $s
     */
    public static function recordKind(array $s): string
    {
        $r = $s['record'] ?? null;
        if (is_string($r)) { return $r; }
        return is_array($r) && is_string($r['api'] ?? null) && $r['api'] !== '' ? 'data_api:' . $r['api'] : '';
    }

    /**
     * The sources read for a stored row: its values' sources (a provider's record where the entry says so, or where it is a
     * Maps place), its listings and their entries' own pages; the records its listings kept registered with the pages.
     *
     * @return list<string>
     */
    public function rowSources(DatasetRow $row): array
    {
        $keys = [];
        foreach ([$row->source, ...$row->sources] as $s) {
            if (!is_array($s)) { continue; }
            $url = trim((string) ($s['url'] ?? ''));
            if ($url === '') { continue; }
            $kind = self::recordKind($s);
            $record = $kind !== '';
            if ($record && is_string($s['record_text'] ?? null)) { $this->pages->record($url, $s['record_text'], $kind); }
            $keys[] = $record || Words::isMaps($url) || ($s['readable'] ?? true) === false ? EvidencePages::recordKey($url) : $url;
            if (is_string($s['detail_url'] ?? null) && trim($s['detail_url']) !== '' && !Words::isMaps($s['detail_url'])) { $keys[] = trim($s['detail_url']); }
        }
        foreach ($row->fieldSources as $entries) {
            foreach ((array) $entries as $e) {
                $url = is_array($e) ? trim((string) ($e['url'] ?? '')) : '';
                if ($url === '') { continue; }
                $keys[] = (is_string($e['record'] ?? null) && $e['record'] !== '') || Words::isMaps($url) || ($e['readable'] ?? true) === false
                    ? EvidencePages::recordKey($url) : $url;
            }
        }
        return array_values(array_unique($keys));
    }

    /**
     * The listing with one value cited to another of the row's sources: its page (`field_urls`), and whether that source is
     * a provider's record (`field_records`: its kind, '' for a page).
     *
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    public function citedTo(array $source, string $field, string $key): array
    {
        $source['field_urls'][$field] = EvidencePages::urlOf($key);
        $source['field_records'][$field] = $this->pages->kindOf($key);
        return $source;
    }
}
