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

    public static function fromArray(array $a): self
    {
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
