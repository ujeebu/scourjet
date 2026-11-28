<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/**
 * What planning the review set has cost, across runs (spend.json): every attempt's AI dollars, planned or failed, and the
 * cap of the last run. The generator reads it so a later run keeps to the cap, and the list page shows it. Each change is
 * made under a lock and written by rename.
 */
final class SpendLedger
{
    public function __construct(private readonly string $file) {}

    /** Every attempt's dollars, added up. */
    public function total(): float
    {
        return round(array_sum(array_map(static fn(array $e): float => (float) ($e['usd'] ?? 0), $this->entries())), 6);
    }

    public function attempts(): int
    {
        return count($this->entries());
    }

    /** What an attempt cost on average, measured; null before the first. */
    public function average(): ?float
    {
        $n = $this->attempts();
        return $n > 0 ? $this->total() / $n : null;
    }

    /** The cap the last run kept to; null before the first run. */
    public function cap(): ?float
    {
        $c = $this->read()['cap_usd'] ?? null;
        return is_numeric($c) ? (float) $c : null;
    }

    /** @return list<array{id: string, usd: float, ok: bool, kind: string, at: string}> */
    public function entries(): array
    {
        return array_values(array_filter((array) ($this->read()['entries'] ?? []), 'is_array'));
    }

    public function add(string $id, float $usd, bool $ok, string $kind, string $at): void
    {
        $this->update(static function (array $d) use ($id, $usd, $ok, $kind, $at): array {
            $d['entries'] = array_values(array_filter((array) ($d['entries'] ?? []), 'is_array'));
            $d['entries'][] = ['id' => $id, 'usd' => round(max(0.0, $usd), 6), 'ok' => $ok, 'kind' => $kind, 'at' => $at];
            return $d;
        });
    }

    public function keepTo(float $capUsd): void
    {
        $this->update(static fn(array $d): array => ['cap_usd' => round($capUsd, 2)] + $d);
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        $d = is_file($this->file) ? json_decode((string) @file_get_contents($this->file), true) : null;
        return is_array($d) ? $d : [];
    }

    /** @param \Closure(array<string, mixed>): array<string, mixed> $change */
    private function update(\Closure $change): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException('cannot make the folder ' . basename($dir));
        }
        $lock = fopen($this->file . '.lock', 'c');
        if ($lock === false) { throw new \RuntimeException('cannot lock ' . basename($this->file)); }
        try {
            flock($lock, LOCK_EX);
            $json = json_encode($change($this->read()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
            $tmp = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (file_put_contents($tmp, $json . "\n") === false || !rename($tmp, $this->file)) {
                @unlink($tmp);
                throw new \RuntimeException('cannot write ' . basename($this->file));
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
