<?php
namespace App\Lib\Harvester\Entity;

/**
 * What the resolver decided for one candidate:
 * - `new`: no stored row is the same entity;
 * - `merge`: the candidate is row `rowId`, recognised `via` a strong key kind or `identity`;
 * - `separate`: rows `rowIds` share a strong key with the candidate but are different entities.
 *
 * Notes use the row note keys: `shared_key` (list of {key, value, rows}) and
 * `possible_duplicate` (list of row ids). A row's `shared_key` notes name at most
 * MAX_SHARED_REFS rows in all: past that nothing more is noted, on it or for it.
 */
final class MatchResult
{
    public const NEW = 'new';
    public const MERGE = 'merge';
    public const SEPARATE = 'separate';

    /** Most rows one row's `shared_key` notes refer to. */
    public const MAX_SHARED_REFS = 5;

    /**
     * @param list<string> $rowIds
     * @param list<array{key:string, value:string, rows:list<string>}> $sharedKeys
     * @param list<string> $possibleDuplicates
     */
    private function __construct(
        public readonly string $kind,
        public readonly ?string $rowId,
        public readonly ?string $via,
        public readonly array $rowIds,
        public readonly array $sharedKeys,
        public readonly array $possibleDuplicates,
    ) {}

    public static function new(): self
    {
        return new self(self::NEW, null, null, [], [], []);
    }

    /** @param list<string> $possibleDuplicates @param list<array{key:string, value:string, rows:list<string>}> $sharedKeys */
    public static function merge(string $rowId, string $via, array $possibleDuplicates = [], array $sharedKeys = []): self
    {
        return new self(self::MERGE, $rowId, $via, [$rowId], $sharedKeys, $possibleDuplicates);
    }

    /** @param list<string> $rowIds @param list<array{key:string, value:string, rows:list<string>}> $sharedKeys */
    public static function separate(array $rowIds, array $sharedKeys): self
    {
        return new self(self::SEPARATE, null, null, $rowIds, $sharedKeys, []);
    }

    /** Notes for the row the candidate becomes (the new row, or the row it merged into). */
    public function notes(): array
    {
        $notes = [];
        $shared = $this->cappedSharedKeys();
        if ($shared !== []) {
            $notes['shared_key'] = $shared;
        }
        if ($this->possibleDuplicates !== []) {
            $notes['possible_duplicate'] = $this->possibleDuplicates;
        }
        return $notes;
    }

    /**
     * The matching notes for the other rows involved, pointing back at $candidateRowId
     * (the id the candidate is saved under).
     *
     * @return array<string, array> row id => notes
     */
    public function reciprocalNotes(string $candidateRowId): array
    {
        $out = [];
        foreach ($this->cappedSharedKeys() as $s) {
            foreach ($s['rows'] as $rid) {
                $out[$rid]['shared_key'][] = ['key' => $s['key'], 'value' => $s['value'], 'rows' => [$candidateRowId]];
            }
        }
        foreach ($this->possibleDuplicates as $rid) {
            $out[$rid]['possible_duplicate'][] = $candidateRowId;
        }
        return $out;
    }

    /**
     * Adds notes to a row's notes, skipping entries it already has. A `shared_key` entry is
     * added only while the row's notes refer to fewer than MAX_SHARED_REFS rows (cut to fit).
     */
    public static function addNotes(array $notes, array $add): array
    {
        foreach ($add as $key => $entries) {
            foreach ((array) $entries as $e) {
                if (in_array($e, (array) ($notes[$key] ?? []), true)) {
                    continue;
                }
                if ($key === 'shared_key' && is_array($e)) {
                    $room = self::MAX_SHARED_REFS - self::sharedRefs((array) ($notes[$key] ?? []));
                    if ($room <= 0) {
                        continue;
                    }
                    $e['rows'] = array_slice(array_values((array) ($e['rows'] ?? [])), 0, $room);
                }
                $notes[$key][] = $e;
            }
        }
        return $notes;
    }

    /** The shared keys, their rows cut so they refer to at most MAX_SHARED_REFS rows in all. */
    private function cappedSharedKeys(): array
    {
        $out = [];
        $room = self::MAX_SHARED_REFS;
        foreach ($this->sharedKeys as $s) {
            if ($room <= 0) {
                break;
            }
            $s['rows'] = array_slice($s['rows'], 0, $room);
            $room -= count($s['rows']);
            $out[] = $s;
        }
        return $out;
    }

    /** @param list<array{rows?:list<string>}> $entries */
    private static function sharedRefs(array $entries): int
    {
        $n = 0;
        foreach ($entries as $e) {
            $n += count((array) ($e['rows'] ?? []));
        }
        return $n;
    }
}
