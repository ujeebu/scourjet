<?php
namespace App\Lib\Harvester\Service\Usage;

/**
 * One search's storage as StorageReckoning measured it: the bytes kept until the search is deleted, the bytes that go by
 * themselves grouped by the UTC day they go, the time the first of them goes, its parts (data, saved pages, AI
 * recordings, share copies, each whole) and when it was measured. Stored by StorageMeter.
 */
final class SearchStorage
{
    /**
     * @param array<string, int> $expiring UTC day (Y-m-d) => the bytes that go that day, oldest first
     * @param ?int $next unix time the first of them goes; null when none goes by itself
     * @param array<string, int> $parts data, pages, recordings, shares: each part's bytes, kept and expiring together
     */
    public function __construct(
        public readonly string $id,
        public readonly int $kept,
        public readonly array $expiring,
        public readonly ?int $next,
        public readonly array $parts,
        public readonly int $at,
    ) {}

    public function expiringBytes(): int
    {
        return (int) array_sum($this->expiring);
    }

    public function total(): int
    {
        return $this->kept + $this->expiringBytes();
    }

    /** The bytes that go before $until (unix time), counted by their day; a day already past counts (it goes at the next sweep). */
    public function freesBefore(int $until): int
    {
        $bytes = 0;
        foreach ($this->expiring as $day => $n) {
            $t = strtotime($day . 'T00:00:00Z', $until);
            if ($t !== false && $t < $until) { $bytes += $n; }
        }
        return $bytes;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'kept' => $this->kept, 'expiring' => $this->expiring, 'next' => $this->next, 'parts' => $this->parts, 'at' => $this->at];
    }

    /** @param array<string, mixed> $a toArray()'s */
    public static function fromArray(array $a): ?self
    {
        if (!is_string($a['id'] ?? null) || $a['id'] === '') { return null; }
        $expiring = [];
        foreach ((array) ($a['expiring'] ?? []) as $day => $n) {
            if (is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1) { $expiring[$day] = max(0, (int) $n); }
        }
        ksort($expiring);
        return new self($a['id'], max(0, (int) ($a['kept'] ?? 0)), $expiring, is_numeric($a['next'] ?? null) ? (int) $a['next'] : null,
            array_map('intval', array_filter((array) ($a['parts'] ?? []), 'is_numeric')), (int) ($a['at'] ?? 0));
    }
}
