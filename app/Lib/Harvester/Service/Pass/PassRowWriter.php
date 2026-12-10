<?php
namespace App\Lib\Harvester\Service\Pass;

use App\Lib\Clock;
use App\Lib\Engine\Evidence\{EvidenceGate, EvidenceTally};
use App\Lib\Harvester\Attribution\{OwnWebsite, WebsiteHosts};
use App\Lib\Harvester\DedupKey;
use App\Lib\Harvester\Domain\{Dataset, DatasetRow, RunStage};
use App\Lib\Harvester\Enrich\RowPages;
use App\Lib\Harvester\Entity\{EntityIndex, MatchResult, MergePolicy, Normalizer};
use App\Lib\Harvester\Port\{Scorer, SourceClassifier};
use App\Lib\Harvester\Refresh\RefreshTape;
use App\Lib\Harvester\Service\Engine\CallbackRowSink;
use App\Lib\Harvester\Service\Rows;
use App\Lib\Harvester\Validators\MaskedValue;

/**
 * Where a pass's listings land: each is resolved against every stored row (cut ones included: a
 * cut row still blocks rediscovery) and merged into the entity it is, or saved as a new row,
 * classified and scored. It answers what became of the listing (inserted | merged — a stored row
 * changed — | dropped | halted), so the engine counts only real inserts toward its totals and row
 * target, and stops once the run is halted. Saving a row already collected is free: the credit
 * caps are the engine meter's, never checked here.
 *
 * With the evidence gate (the parked evidence_gate: useEvidence()), each value of a listing is checked on the page or provider
 * record it cites before the row is stored or merged into (Engine\Evidence\EvidenceGate): a value no page read for the row
 * shows is dropped, one another page shows is cited to it, and a listing whose name is not on its page is dropped; each
 * column's first drop is said in the run's events, and the counts are the pass's (evidenceTally).
 */
final class PassRowWriter
{
    public int $newRows = 0;
    public int $qualitySum = 0;
    /** Listings merged into a stored row (the row changed), and the empty fields merges and fills filled. */
    public int $merged = 0;
    public int $filled = 0;
    /** @var array<string,int> host => values read there that its page did not show (Read\Traceability) */
    public array $unverified = [];
    private readonly MergePolicy $mergePolicy;
    /** The evidence gate, with the parked evidence_gate on (useEvidence()); null: values are stored as read. */
    private ?EvidenceGate $evidence = null;
    /** What the evidence gate kept, re-cited and dropped this pass (null without the gate). */
    public ?EvidenceTally $evidenceTally = null;

    public function __construct(
        private readonly Rows $rows,
        private readonly Dataset $dataset,
        private readonly int $cycle,
        private readonly EntityIndex $index,
        private readonly GenericKeys $genericKeys,
        private readonly PassEventLog $log,
        private readonly ?SourceClassifier $classifier = null,
        private readonly ?Scorer $scorer = null,
        private readonly ?WebsiteHosts $websites = null,
    ) {
        $this->mergePolicy = new MergePolicy($dataset->schema, Normalizer::forLocation($dataset->sources['serp_location'] ?? null), \App\Lib\Harvester\Read\PageLanguage::ofSearch($dataset->sources));
    }

    /** @var array<string, true> the masked rows stored this pass, by dedup key */
    private array $maskedKeys = [];

    /** The search's first look this pass is (Service\FirstLook), by its run id: each new row is marked as its own. Null: none. */
    private ?string $firstLook = null;

    /** The pass is the search's first look ($runId, its pass): the rows it stores say so in their notes (FirstLook::ROW_NOTE). */
    public function fromFirstLook(string $runId): void
    {
        $this->firstLook = $runId !== '' ? $runId : null;
    }

    /** Each listing's values checked on the pages and records they cite before they are stored (the parked evidence_gate). */
    public function useEvidence(?EvidenceGate $gate): void
    {
        $this->evidence = $gate;
        $this->evidenceTally = $gate !== null ? new EvidenceTally() : null;
    }

    /** A listing's verdict counted, and a column's first drop (or the first row dropped) said in the run's events. */
    private function noteEvidence(array $verdict, array $values): void
    {
        if ($this->evidence === null || $this->evidenceTally === null) { return; }
        foreach ([...$this->evidenceTally->note($verdict, $values, $this->evidence->identity()), ...$this->evidence->notices()] as $line) {
            $this->log->record(RunStage::Score, 'notice', $line, 0.0, ['evidence' => true]);
        }
    }

    /** The engine's row hook. */
    public function write(array $fields, array $source): string
    {
        if ($this->log->halted()) { return 'halted'; }   // cancelled or capped: the engine stops at once
        $datasetId = $this->dataset->id;

        // Provenance host: the page a row was extracted from, from the provenance URL (which the
        // discoverer sets), so rows carry real source attribution instead of an empty host.
        $srcHost = (string) ($source['host'] ?? '');
        if ($srcHost === '' && !empty($source['url'])) {
            $srcHost = strtolower((string) (parse_url((string) $source['url'], PHP_URL_HOST) ?: ''));
        }
        $seen = ['host' => $srcHost, 'url' => (string) ($source['url'] ?? ''), 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
        // A source page that is never read (a maps place page): it names the source only.
        if (($source['readable'] ?? true) === false) { $seen['readable'] = false; }
        // A data API's record (Engine\DataApi, the parked data_apis): each value's source is the record, by its API and id; the
        // record as used is the row's source (source.record), each value's source fields its field source's record_field. Its
        // identity keys go with the sighting: a candidate sharing one is the row that holds it (Entity\EntityIndex::RECORD).
        if (is_array($source['record'] ?? null) && is_string($source['record']['api'] ?? null)) {
            $seen['record'] = array_intersect_key($source['record'], ['api' => true, 'id' => true, 'version' => true, 'keys' => true]);
            // Its terms' age limit (data_api_terms): each of its values carries when it expires (Engine\DataApi\ValueExpiry).
            if (is_string($source['expires_at'] ?? null) && $source['expires_at'] !== '') { $seen['expires_at'] = $source['expires_at']; }
        }
        // A page in another language than the search's (Read\PageLanguage): its values are noted in it.
        if (is_string($source['lang'] ?? null) && $source['lang'] !== '') { $seen['lang'] = $source['lang']; }
        // The entity's own page on that listing: a gap fill reads it for the row's empty fields.
        $detail = trim((string) ($source['detail_url'] ?? ''));
        if ($detail !== '') { $seen['detail_url'] = $detail; }
        // An address the source gave (a maps place's) is locality evidence, never a field value.
        $address = trim((string) (is_string($source['address'] ?? null) ? $source['address'] : ''));
        if ($address !== '') { $seen['address'] = $address; }
        // A listing page's host is a directory, never an entity's own website; a page of the row's own website, read for it, is none.
        if (($source['source'] ?? '') === 'extract' && !EntityIndex::readOnOwnSite($fields, $srcHost, $this->dataset->schema)) { $this->index->sawListing($srcHost); }
        // A website is the entity's own site (Attribution\OwnWebsite): a profile on a host known to
        // list entries (the search's listings, a learned directory, a host carrying many entries'
        // pages, the page the row was read from) is not; the row normaliser already took out what
        // needs no such evidence.
        if ($this->websites !== null) {
            $this->websites->note($fields);
            // A deep page of the site the row was read from is that page, never its site (unless named after it or an entry's home).
            $read = ($source['readable'] ?? true) !== false && $srcHost !== '' ? [$srcHost] : [];
            [$fields, $notOwn] = OwnWebsite::apply($fields, $this->dataset->schema, $this->websites->directories($this->index->listingHosts()), $this->websites->homes(), null, $read);
            if ($notOwn !== []) { $source['not_own_site'] = $notOwn + (array) ($source['not_own_site'] ?? []); }
        }
        // The evidence gate (parked evidence_gate): each value on the page or record it cites, else on another the listing read;
        // shown on none, dropped. A listing whose name is not on its page is no row (as one without a name is not).
        $gate = null;
        if ($this->evidence !== null && empty($source['masked_identity']) && empty($source['masked_name_only'])) {
            $gate = $this->evidence->listing($fields, $source);
            [$fields, $source] = [$gate['fields'], $gate['source']];
            if ($gate['verdict']['identity']) {
                $this->noteEvidence($gate['verdict'], $gate['dropped'] + $fields);
                return 'dropped';
            }
        }
        // A provider's record its values came from (a Maps place, a Jobs posting): named on each value's source.
        if (is_string($source['record'] ?? null) && $source['record'] !== '') { $seen['record'] = $source['record']; }
        // Per field: the page it was read from (and whether it is a provider's record), its flags (unverified), the page's own form of it;
        // a data API record's value names the record's fields it came from (record_fields: Engine\DataApi\RecordMapper).
        $perField = array_filter(array_intersect_key($source, ['flags' => true, 'raw' => true, 'field_urls' => true, 'field_records' => true, 'record_fields' => true]), 'is_array');
        $readAs = $seen + $perField;
        foreach ((array) ($perField['flags'] ?? []) as $flags) {
            if (in_array(\App\Lib\Harvester\Read\Traceability::FLAG, (array) $flags, true)) {
                $h = str_starts_with($srcHost, 'www.') ? substr($srcHost, 4) : $srcHost;
                $this->unverified[$h !== '' ? $h : '?'] = ($this->unverified[$h !== '' ? $h : '?'] ?? 0) + 1;
            }
        }

        // A row whose identity the page masks (RowNormalizer: "CABINET DENTAIRE RA...") is no sighting of any row: it is stored
        // on its own, cut (below), never merged into a row whose name it only begins.
        // So is one the masks leave with nothing but its name (PagePipeline): a name alone is no row and no lead.
        $masked = !empty($source['masked_identity']) || !empty($source['masked_name_only']);
        $maskedReason = !empty($source['masked_identity']) ? MaskedValue::REASON : MaskedValue::NAME_ONLY_REASON;
        // An unverified value forms no key (its field sources carry the flag).
        $match = $masked ? MatchResult::new() : $this->index->match($fields, [$seen], Rows::fieldSourcesFor($fields, array_diff_key($readAs, ['detail_url' => true, 'address' => true])));
        // Where the listing places the entity (LocalityEvidence): kept in the row's notes.
        $locality = $this->index->localityFor($fields, [$seen]);
        // A search for one item's offers: a seller's offer in another condition (refurbished, used, renewed against a plain
        // one) is another item, never a sighting of the row (Entity\ItemQualifiers::conditionsOf): it is a row of its own.
        if ($match->kind === MatchResult::MERGE && is_array($this->dataset->sources['item'] ?? null)
            && ($into = $this->rows->find($this->dataset->id, (string) $match->rowId)) !== null
            && \App\Lib\Harvester\Entity\ItemQualifiers::conditionsOf($fields, $this->dataset->objective, \App\Lib\Harvester\Entity\Normalizer::identityFieldName($this->dataset->schema))
                !== \App\Lib\Harvester\Entity\ItemQualifiers::conditionsOf($into->fields, $this->dataset->objective, \App\Lib\Harvester\Entity\Normalizer::identityFieldName($this->dataset->schema))) {
            $match = MatchResult::new();
        }
        // A refresh session (the parked refresh_core): the listing's own id (a data API record, a Maps place, the entity's own page)
        // says which row it is when it named one row as the session began, where the name and place matching found none.
        if (!$masked && $match->kind !== MatchResult::MERGE && ($byId = RefreshTape::identityFor($seen, $fields)) !== null && $this->rows->find($this->dataset->id, $byId) !== null) {
            $match = MatchResult::merge($byId, 'refresh_identity');
        }
        // A value the listing's pages did not show may be on a page read for the row it merges into: cited to it there.
        if ($gate !== null && $gate['dropped'] !== [] && $match->kind === MatchResult::MERGE && ($stored = $this->rows->find($this->dataset->id, (string) $match->rowId)) !== null) {
            $back = $this->evidence->onRow($gate['dropped'], $source, $stored);
            if ($back['fields'] !== []) {
                [$fields, $source] = [$fields + $back['fields'], $back['source']];
                foreach ($back['recited'] as $f => $key) {
                    unset($gate['verdict']['dropped'][$f]);
                    $gate['verdict']['recited'][$f] = $key;
                }
                $perField = array_filter(array_intersect_key($source, ['flags' => true, 'raw' => true, 'field_urls' => true, 'field_records' => true]), 'is_array');
                $readAs = $seen + $perField;
            }
        }
        if ($gate !== null) { $this->noteEvidence($gate['verdict'], $gate['dropped'] + $fields); }
        // The page's words naming the row a user of the request's subject (buyer_sources), and the page: the row's evidence.
        $evidence = is_string($source['relation_quote'] ?? null) && trim($source['relation_quote']) !== ''
            ? ['quote' => trim($source['relation_quote']), 'url' => (string) ($source['relation_quote_url'] ?? $source['url'] ?? '')] : null;
        if ($match->kind === MatchResult::MERGE) {
            // A provider's record keeps its text with the listing it joins the row's sources as (evidence_gate).
            $mergeAs = $readAs + (is_string($source['record_text'] ?? null) && $source['record_text'] !== '' ? ['record_text' => $source['record_text']] : []);
            $row = $this->rows->mergeIntoRow($this->mergePolicy, $datasetId, (string) $match->rowId, $fields, $mergeAs, $match, $changed, $fieldsFilled, $locality);
            // The row was merged into another meanwhile (Review's merge): the listing goes there.
            $into = $row === null ? $this->rows->resolveId($datasetId, (string) $match->rowId) : (string) $match->rowId;
            if ($row === null && $into !== (string) $match->rowId) {
                $row = $this->rows->mergeIntoRow($this->mergePolicy, $datasetId, $into, $fields, $mergeAs, $match, $changed, $fieldsFilled, $locality);
            }
            // A row with no evidence yet takes this sighting's: the page that names it a user.
            if ($row !== null && $evidence !== null && empty($row->notes['evidence'])) {
                $with = $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): ?DatasetRow
                    => empty($r->notes['evidence']) ? $r->with(['notes' => $r->notes + ['evidence' => $evidence]]) : null);
                if ($with !== null) { [$row, $changed] = [$with, true]; }
            }
            if ($row !== null) {
                // A refresh session's tape (none: nothing): the row seen again, with the values as read.
                RefreshTape::seen($row->id, $changed ? 'merged' : 'same', $fields, $seen, (array) ($perField['field_urls'] ?? []));
                if (!$changed) { return 'dropped'; }   // it added nothing the row didn't have
                $this->index->addRow($row);
                $this->genericKeys->record();
                $this->merged++;
                $this->filled += count($fieldsFilled);
                return 'merged';
            }
            // The row is gone (rows cleared meanwhile): the listing is a new row.
            $match = MatchResult::new();
        }
        // A sighting of an entity the engine already handed over merges or is dropped: it never
        // becomes a row the engine didn't count, judge or check.
        if (!empty($source[CallbackRowSink::SIGHTING])) { return 'dropped'; }

        // The stored dedup key (kept for compatibility): the user's key, else the first non-empty field.
        $dedupKey = DedupKey::for($fields, !empty($this->dataset->dedupKey) ? $this->dataset->dedupKey : array_keys($fields));
        // A masked row read again (its page twice) is stored once.
        if ($masked) {
            if (isset($this->maskedKeys[$dedupKey])) { return 'dropped'; }
            $this->maskedKeys[$dedupKey] = true;
        }

        $sourceLabel = 'unknown';
        $trustWeight = 0.5;
        if ($this->classifier !== null) {
            $classified  = $this->classifier->classify((string) ($source['url'] ?? ''));
            $sourceLabel = $classified['label'];
            $trustWeight = $classified['trustWeight'];
        }
        $qualityScore = $this->scorer !== null ? $this->scorer->score($fields, $this->dataset->schema)['grade'] : 50;

        // The row, with its first sighting as its per-field and listing provenance, and the
        // resolver's notes (a shared key with, or a possible duplicate of, other rows).
        $row = $this->rows->commitRow(new DatasetRow(
            id: Rows::newRowId(),
            datasetId: $datasetId,
            cycle: $this->cycle,
            fields: $fields,
            source: array_merge(array_diff_key($source, ['record_text' => true]), ['host' => $srcHost, 'label' => $sourceLabel, 'trustWeight' => $trustWeight]),
            validation: [],
            qualityScore: $qualityScore,
            // Its identity masked by the page: cut, reversibly, with the reason the person sees (an engine cut: notes.relevance).
            reviewState: $masked ? 'cut' : 'pending',
            reviewReason: $masked ? $maskedReason : null,
            dedupKey: $dedupKey,
            fieldSources: Rows::fieldSourcesFor($fields, array_diff_key($readAs, ['detail_url' => true, 'address' => true])),
            // A provider's record keeps its text with the source, so its values stay checkable (evidence_gate).
            sources: [$seen + (is_string($source['record_text'] ?? null) && $source['record_text'] !== '' ? ['record_text' => $source['record_text']] : [])],
            notes: $match->notes() + ($locality !== [] ? ['locality' => $locality] : []) + ($evidence !== null ? ['evidence' => $evidence] : [])
                // What its page says of it where it names it (kind_qualifier: the row-kind check reads it with the row's values).
                + (is_string($source['entry_text'] ?? null) && $source['entry_text'] !== '' ? ['entry_text' => mb_substr($source['entry_text'], 0, \App\Lib\Harvester\Read\EntryText::MAX)] : [])
                + ($masked ? ['relevance' => ['class' => 'out', 'cut' => true, 'code' => MaskedValue::CODE, 'reason' => $maskedReason]] : [])
                // A row of the search's first look (FirstLook): the plan card shows it under "A first look".
                + ($this->firstLook !== null ? [\App\Lib\Harvester\Service\FirstLook::ROW_NOTE => $this->firstLook] : []),
        ));
        RefreshTape::seen($row->id, 'inserted', $fields, $seen, (array) ($perField['field_urls'] ?? []));
        // A cut masked row is no row a later sighting merges into (its name is only the start of one).
        if (!$masked) { $this->index->addRow($row); }
        $this->rows->noteOtherRows($datasetId, $match, $row->id);
        $this->genericKeys->record();

        $this->newRows++;
        $this->qualitySum += $qualityScore;
        return 'inserted';
    }

    /** The gap fill changed a stored row: the index learns its new values, and its newly filled fields count. */
    public function filledByGapFill(DatasetRow $before, DatasetRow $after): void
    {
        $this->index->addRow($after);
        $this->genericKeys->record();
        foreach ($after->fields as $name => $v) {
            if (RowPages::isEmpty($before->fields[$name] ?? null) && !RowPages::isEmpty($v)) { $this->filled++; }
        }
    }

    /**
     * A stored row's update by the gap fill, a detail read or a reveal (Service\Engine\DatasetFillStore) through the evidence
     * gate: each value the update brought (a field it filled or changed, with the field source it added) checked on the page
     * or record that source cites, else on another source of the row. Shown on none, the field keeps what it held (a fill's
     * stays empty) and the update's sources for it go; shown on another, its source cites that one. An update never drops a
     * row: its name keeps what it held.
     */
    public function gatedUpdate(DatasetRow $before, DatasetRow $after): DatasetRow
    {
        if ($this->evidence === null) { return $after; }
        $gated = $this->evidence->update($before, $after);
        if ($gated['values'] !== []) { $this->noteEvidence($gated['verdict'], $gated['values']); }
        return $gated['row'];
    }

    public function avgQuality(): int
    {
        return $this->newRows > 0 ? (int) round($this->qualitySum / $this->newRows) : 0;
    }
}
