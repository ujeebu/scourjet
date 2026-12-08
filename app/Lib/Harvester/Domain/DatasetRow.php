<?php
namespace App\Lib\Harvester\Domain;

/**
 * One collected row. `source` is the first sighting (kept for backward compatibility);
 * `sources` lists every listing the entity was seen on and `fieldSources` records, per field,
 * every value seen with where it came from. `rev` is the dataset's row rev
 * (RunService::rowRev) at the row's last insert or in-place update (the workbook stream's
 * update cursor); `updatedAt` is set by an in-place update. `notes` holds resolver notes (shared_key, possible_duplicate).
 * `reviewCode` is the mark's reason code (Feedback\MarkReason; null on a mark saved before codes,
 * whose free text MarkReason::of maps). `cellMarks` holds the user's marks on single cells:
 * {column: {code, text, value, at, removed}}; a `removed` value was taken out of `fields` and is
 * put back when the mark is cleared.
 *
 * Every field after `dedupKey` is additive: rows saved before they existed load with
 * empty defaults.
 */
final class DatasetRow
{
    /**
     * @param array<string, list<array{value:mixed, host:string, url:string, at:string}>> $fieldSources
     * @param list<array{host:string, url:string, at:string}> $sources
     */
    public function __construct(
        public readonly string $id,
        public readonly string $datasetId,
        public readonly int $cycle,
        public readonly array $fields,
        public readonly array $source,
        public readonly array $validation,
        public readonly int $qualityScore,
        public readonly string $reviewState,
        public readonly ?string $reviewReason,
        public readonly string $dedupKey,
        public readonly array $fieldSources = [],
        public readonly array $sources = [],
        public readonly ?string $updatedAt = null,
        public readonly int $rev = 0,
        public readonly array $notes = [],
        public readonly ?string $reviewCode = null,
        public readonly array $cellMarks = [],
    ) {}

    public function with(array $patch): self
    {
        $g = fn(string $k, $d) => array_key_exists($k, $patch) ? $patch[$k] : $d;
        return new self(
            $g('id', $this->id),
            $g('datasetId', $this->datasetId),
            $g('cycle', $this->cycle),
            $g('fields', $this->fields),
            $g('source', $this->source),
            $g('validation', $this->validation),
            $g('qualityScore', $this->qualityScore),
            $g('reviewState', $this->reviewState),
            $g('reviewReason', $this->reviewReason),
            $g('dedupKey', $this->dedupKey),
            $g('fieldSources', $this->fieldSources),
            $g('sources', $this->sources),
            $g('updatedAt', $this->updatedAt),
            $g('rev', $this->rev),
            $g('notes', $this->notes),
            $g('reviewCode', $this->reviewCode),
            $g('cellMarks', $this->cellMarks),
        );
    }

    /**
     * The reason a row cut while its value for a requested range was not confirmed showed, before such rows stayed in the
     * table (2026-12-08). Only read: a stored row cut so is read as kept, marked (keptUnconfirmed()).
     */
    public const LEGACY_RANGE_WAIT = 'waiting for its own page: its value for the requested range is not confirmed';

    /** The reason codes a cut that waited for a row's own page carried (RequestRanges::CODE, RequestConditions::CODE). */
    private const LEGACY_WAIT_CODES = ['outside_range', 'request_condition'];

    /**
     * A stored row as the table reads it now. Until 2026-12-08 a row whose value for a requested range, or a condition the
     * request requires, was not confirmed was cut "waiting for its own page"; such a row is never cut now, it stays in the
     * table marked (notes.unconfirmed, Service\RowConfirmation). A stored row cut so, the cut still the engine's own (its
     * reason the cut's, no code of the person's), reads as a row kept and marked, so every search shows it without a run;
     * its next write stores it so. A row marked unconfirmed but kept (the strictness rule `leads` off) reads the same way.
     * A row the person cut, or cut again with a reason of their own, stays cut. The mark is only what was stored: where the
     * search is known (Service\Rows::rows) it is judged again as the pass end judges, on its last pass end's date
     * (RelevanceCuts::rechecked: a relative date counted from when it was read may be inside, or outside).
     *
     * @param array<string, mixed> $a a stored row
     * @return array<string, mixed>
     */
    private static function keptUnconfirmed(array $a): array
    {
        $n = $a['notes']['relevance'] ?? null;
        if (!is_array($n) || ($n['class'] ?? null) !== 'unconfirmed' || !in_array($n['code'] ?? null, self::LEGACY_WAIT_CODES, true)) { return $a; }
        $state = (string) ($a['reviewState'] ?? '');
        $reason = $a['reviewReason'] ?? null;
        if (!empty($n['cut'])) {
            $asMade = $state === 'cut' && ($a['reviewCode'] ?? null) === null
                && (($reason !== null && $reason === ($n['reason'] ?? null)) || $reason === self::LEGACY_RANGE_WAIT);
            if (!$asMade) { return $a; }
            $a['reviewState'] = 'pending';
            $a['reviewReason'] = null;
        } elseif ($state !== 'pending') {
            return $a;
        }
        $field = is_scalar($n['field'] ?? null) ? (string) $n['field'] : '';
        $notes = (array) $a['notes'];
        unset($notes['relevance']);
        if ($field !== '') {
            $mark = ['code' => (string) $n['code'], 'value' => is_scalar($n['value'] ?? null) ? (string) $n['value'] : '', 'url' => is_scalar($n['url'] ?? null) ? (string) $n['url'] : '']
                + (is_scalar($n['condition'] ?? null) ? ['condition' => (string) $n['condition']] : []);
            $notes['unconfirmed'] = [$field => $mark] + (array) ($notes['unconfirmed'] ?? []);
        }
        $a['notes'] = $notes;
        return $a;
    }

    public static function fromArray(array $a): self
    {
        $a = self::keptUnconfirmed($a);
        return new self(
            (string) $a['id'],
            (string) $a['datasetId'],
            (int) $a['cycle'],
            (array) $a['fields'],
            (array) $a['source'],
            (array) $a['validation'],
            (int) $a['qualityScore'],
            (string) $a['reviewState'],
            $a['reviewReason'] !== null ? (string) $a['reviewReason'] : null,
            (string) $a['dedupKey'],
            (array) ($a['fieldSources'] ?? []),
            array_values((array) ($a['sources'] ?? [])),
            isset($a['updatedAt']) ? (string) $a['updatedAt'] : null,
            (int) ($a['rev'] ?? 0),
            (array) ($a['notes'] ?? []),
            isset($a['reviewCode']) ? (string) $a['reviewCode'] : null,
            (array) ($a['cellMarks'] ?? []),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'datasetId' => $this->datasetId,
            'cycle' => $this->cycle,
            'fields' => $this->fields,
            'source' => $this->source,
            'validation' => $this->validation,
            'qualityScore' => $this->qualityScore,
            'reviewState' => $this->reviewState,
            'reviewReason' => $this->reviewReason,
            'dedupKey' => $this->dedupKey,
            'fieldSources' => $this->fieldSources,
            'sources' => $this->sources,
            'updatedAt' => $this->updatedAt,
            'rev' => $this->rev,
            'notes' => $this->notes,
            'reviewCode' => $this->reviewCode,
            'cellMarks' => $this->cellMarks,
        ];
    }
}
