<?php
namespace App\Lib\Harvester\Read;

/**
 * What was worked out from recent pages (their readable text, digit runs, word counts, layout),
 * kept by the memory it takes, not by how many pages: a multi-megabyte page costs what it costs,
 * so a few large pages can never hold more than the budget. The least recently used page goes
 * first. A page whose own state is larger than the budget is worked out and handed back, never
 * kept. What an entry takes is measured (the process's memory before and after it is built) and
 * can grow later (charge(): an index built on first use).
 */
final class PageMemo
{
    /** The memory a memo keeps at most by default. */
    public const BUDGET_BYTES = 16_000_000;

    /** @var array<string, mixed> key => value, least recently used first */
    private array $entries = [];
    /** @var array<string, int> key => bytes */
    private array $sizes = [];
    private int $bytes = 0;

    public function __construct(private readonly int $budget = self::BUDGET_BYTES) {}

    /**
     * The value kept for $key, else what $build returns (kept when it fits the budget).
     *
     * @template T
     * @param callable(): T $build
     * @return T
     */
    public function get(string $key, callable $build): mixed
    {
        if (array_key_exists($key, $this->entries)) {
            $v = $this->entries[$key];
            unset($this->entries[$key]);
            $this->entries[$key] = $v;   // most recently used last
            return $v;
        }
        $before = memory_get_usage();
        $v = $build();
        $size = max(1, memory_get_usage() - $before);
        if ($size > $this->budget) {
            return $v;   // larger than the whole budget: used once, not kept
        }
        $this->evictFor($size);
        $this->entries[$key] = $v;
        $this->sizes[$key] = $size;
        $this->bytes += $size;
        return $v;
    }

    /** $key's entry grew by $bytes (a lookup index built on first use): older entries make room, or it goes. */
    public function charge(string $key, int $bytes): void
    {
        if ($bytes <= 0 || !isset($this->sizes[$key])) { return; }
        $this->sizes[$key] += $bytes;
        $this->bytes += $bytes;
        if ($this->sizes[$key] > $this->budget) {
            $this->forget($key);
            return;
        }
        while ($this->bytes > $this->budget) {
            $oldest = array_key_first($this->entries);
            if ($oldest === null || $oldest === $key) { break; }
            $this->forget((string) $oldest);
        }
    }

    /** The memory the kept entries take, as measured. */
    public function bytes(): int
    {
        return $this->bytes;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /** Forget every entry (a page step is over). */
    public function clear(): void
    {
        $this->entries = [];
        $this->sizes = [];
        $this->bytes = 0;
    }

    private function evictFor(int $size): void
    {
        while ($this->entries !== [] && $this->bytes + $size > $this->budget) {
            $this->forget((string) array_key_first($this->entries));
        }
    }

    private function forget(string $key): void
    {
        $this->bytes -= $this->sizes[$key] ?? 0;
        unset($this->entries[$key], $this->sizes[$key]);
    }
}
