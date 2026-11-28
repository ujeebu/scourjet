<?php
namespace App\Lib\Harvester\Service\Pass;

/**
 * The AI dollars a pass has spent so far, written after each of its AI calls (its meter's total), one small file per run:
 * a stop from another process bills a pass with no spend guard from it, behind by at most the call in flight (its events
 * carry the total only as of the last page). Read once the pass is billed; cleared when its pass end is done.
 */
final class PassAiTally
{
    public function __construct(private readonly string $dir) {}

    public function note(string $runId, float $usd): void
    {
        if (!is_dir($this->dir)) { @mkdir($this->dir, 0777, true); }
        $tmp = $this->path($runId) . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, sprintf('%.9F', $usd)) !== false) { @rename($tmp, $this->path($runId)); }
    }

    /** What the pass spent as of its last call ended; 0 when nothing was written. */
    public function of(string $runId): float
    {
        $v = @file_get_contents($this->path($runId));
        return is_string($v) && is_numeric(trim($v)) ? (float) trim($v) : 0.0;
    }

    public function clear(string $runId): void
    {
        if (is_file($this->path($runId))) { @unlink($this->path($runId)); }
    }

    private function path(string $runId): string
    {
        return $this->dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $runId) . '.usd';
    }
}
