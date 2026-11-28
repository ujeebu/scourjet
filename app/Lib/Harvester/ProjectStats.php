<?php
namespace App\Lib\Harvester;

/** File-backed cumulative stats across all runs of a job (for project-level per-row cost). */
final class ProjectStats
{
    public function __construct(private readonly string $path) {}

    public static function pathFor(string $job, string $dir): string
    {
        return rtrim($dir, '/') . '/' . $job . '.stats.json';
    }

    /** @return array{runs:int,rows:int,credits:int,llm_in:int,llm_out:int,cost_usd:float} */
    public function load(): array
    {
        $d = is_readable($this->path) ? json_decode((string) file_get_contents($this->path), true) : null;
        return [
            'runs' => (int) ($d['runs'] ?? 0),
            'rows' => (int) ($d['rows'] ?? 0),
            'credits' => (int) ($d['credits'] ?? 0),
            'llm_in' => (int) ($d['llm_in'] ?? 0),
            'llm_out' => (int) ($d['llm_out'] ?? 0),
            'cost_usd' => (float) ($d['cost_usd'] ?? 0),
        ];
    }

    /** Add a finished run's totals to the cumulative project stats. @return array<string,mixed> */
    public function recordRun(int $rows, int $credits, int $llmIn, int $llmOut, float $costUsd): array
    {
        $t = $this->load();
        $t['runs'] += 1;
        $t['rows'] += $rows;
        $t['credits'] += $credits;
        $t['llm_in'] += $llmIn;
        $t['llm_out'] += $llmOut;
        $t['cost_usd'] = round($t['cost_usd'] + $costUsd, 4);

        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        file_put_contents($this->path, json_encode($t, JSON_PRETTY_PRINT));
        return $t;
    }
}
