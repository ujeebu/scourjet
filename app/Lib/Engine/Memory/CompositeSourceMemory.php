<?php

declare(strict_types=1);

namespace App\Lib\Engine\Memory;

use App\Lib\Harvester\Domain\Dataset;

/**
 * v2's own source memory with what v1's searches learned about sites (LearnedSites), as one memory:
 * - lines: v2's own first (its runs of this kind, place and language), then the learned ones, cheapest credits a kept
 *   row first, at most $max in all, the learned ones keeping LEARNED_ROOM of them however many v2's own are (a site's
 *   "only on each entry's own page" is what tells a dear directory from a cheap one);
 * - priors: v2's own, and for a learned host's pages v2 has no figure for, the learned one at its lower weight
 *   (prior.learned_weight);
 * - record: v2's own (v1's pass end keeps the learned store).
 */
final class CompositeSourceMemory implements SourceMemory, MemorySnapshots
{
    /** The lines kept for what v1's searches learned, however many v2's own memory has. */
    public const LEARNED_ROOM = 6;

    public function __construct(private readonly SourceMemory&MemorySnapshots $own, private readonly LearnedSites $learned) {}

    /** The install's: v2's memory and v1's learned store of the same storage. */
    public static function inStorage(string $storageDir, ?bool $hosted = null): self
    {
        return new self(SourceMap::inStorage($storageDir, $hosted), LearnedSites::inStorage($storageDir, $hosted));
    }

    public function familyPriors(Dataset $d): array
    {
        return $this->own->familyPriors($d) + $this->learned->familyPriors($d);
    }

    public function lines(Dataset $d, int $max = 16): array
    {
        $own = $this->own->lines($d, max(0, $max - self::LEARNED_ROOM));
        return [...$own, ...$this->learned->lines($d, max(0, $max - count($own)))];
    }

    public function record(Dataset $d, array $trace): void
    {
        $this->own->record($d, $trace);
    }

    /**
     * What a replay needs to start a pass from the memory it read: v2's own (FileSourceMemory::snapshot: file, data) and the
     * learned parts (`learned`, LearnedSites::snapshot). Null: neither holds anything.
     *
     * @return ?array<string, mixed>
     */
    public function snapshot(Dataset $d): ?array
    {
        $own = $this->own->snapshot($d) ?? [];
        $learned = $this->learned->snapshot($d);
        $out = $own + ($learned !== null ? ['learned' => $learned] : []);
        return $out === [] ? null : $out;
    }

    /** A snapshot (snapshot(), or a FileSourceMemory one) written back under $storageDir (a replay's storage). @param array<string, mixed> $snapshot */
    public static function restore(string $storageDir, array $snapshot): void
    {
        if (isset($snapshot['file'], $snapshot['data']) && is_array($snapshot['data'])) {
            FileSourceMemory::restore($storageDir, ['file' => (string) $snapshot['file'], 'data' => $snapshot['data']]);
        }
        if (is_array($snapshot['learned'] ?? null)) { LearnedSites::restore($storageDir, $snapshot['learned']); }
    }
}
