<?php
namespace App\Test\Eval\Battery;

/**
 * One finished search as the scorer reads it: its dataset (request, columns, planning AI, search state), its passes' summaries
 * (credits, AI dollars) and its rows (values, sources, review state), each as the storage writes it (Domain\Dataset,
 * Domain\Run, Domain\DatasetRow toArray). Read from a storage folder, from the running app's service, or from a fixture
 * (test/fixtures/battery/*.json: the same shapes, trimmed).
 */
final class StoredSearch
{
    /**
     * @param array<string, mixed> $dataset
     * @param list<array<string, mixed>> $runs
     * @param list<array<string, mixed>> $rows
     * @param ?float $recordedPassUsd the passes' AI dollars from their recordings, when the summaries hold none
     * @param ?float $recordedDecidingUsd the AI dollars of the deciding model's calls in its passes (its reconsiderations), from
     *        their recordings (null: not read)
     */
    public function __construct(public readonly array $dataset, public readonly array $runs, public readonly array $rows, public readonly ?float $recordedPassUsd = null,
        public readonly ?float $recordedDecidingUsd = null) {}

    public static function fromFile(string $file): self
    {
        $j = json_decode((string) file_get_contents($file), true);
        if (!is_array($j) || !is_array($j['dataset'] ?? null) || !is_array($j['rows'] ?? null)) { throw new \InvalidArgumentException("not a stored search: $file"); }
        return new self($j['dataset'], array_values((array) ($j['runs'] ?? [])), array_values($j['rows']));
    }

    /** From a storage folder (datasets/<id>.json, runs/*.json, rows/<id>/*.json, its passes' recordings in llm-log/), read only. */
    public static function fromStorage(string $storage, string $datasetId): self
    {
        $s = rtrim($storage, '/');
        if (preg_match('/^[0-9a-f]{8,32}$/', $datasetId) !== 1) { throw new \InvalidArgumentException("not a search id: $datasetId"); }
        $d = json_decode((string) @file_get_contents("$s/datasets/$datasetId.json"), true);
        if (!is_array($d)) { throw new \InvalidArgumentException("no search $datasetId in $s"); }
        $runs = [];
        foreach (glob("$s/runs/*.json") ?: [] as $f) {
            $r = json_decode((string) file_get_contents($f), true);
            if (is_array($r) && ($r['datasetId'] ?? null) === $datasetId) { $runs[] = $r; }
        }
        $rows = [];
        foreach (glob("$s/rows/$datasetId/*.json") ?: [] as $f) {
            $r = json_decode((string) file_get_contents($f), true);
            if (is_array($r) && isset($r['fields'])) { $rows[] = $r; }
        }
        $rec = self::recorded($s, $datasetId, array_values(array_filter(array_map(static fn(array $r): string => (string) ($r['id'] ?? ''), $runs), 'strlen')));
        return self::ordered($d, $runs, $rows, $rec['total'] ?? null, $rec['deciding'] ?? null);
    }

    /**
     * What a search's passes' recordings say they spent on AI (<storage>/llm-log/<dataset>/<run>.jsonl.gz, every call each
     * made): in all, and on the deciding model's calls (its reconsiderations, Engine\Run\Reconsider::PURPOSE); null when
     * none of them was recorded.
     *
     * @param list<string> $runIds
     * @return ?array{total: float, deciding: float}
     */
    public static function recorded(string $storage, string $datasetId, array $runIds): ?array
    {
        $out = null;
        foreach ($runIds as $runId) {
            $file = \App\Lib\Harvester\Llm\LlmRecorder::file(rtrim($storage, '/') . '/llm-log', $datasetId, $runId);
            if (!is_file($file)) { continue; }
            $out ??= ['total' => 0.0, 'deciding' => 0.0];
            foreach (\App\Lib\Harvester\Llm\LlmReplay::read($file) as $e) {
                if (($e['type'] ?? 'llm') !== 'llm') { continue; }
                $usd = (float) ($e['answer']['usd'] ?? 0);
                $out['total'] += $usd;
                if (($e['purpose'] ?? '') === \App\Lib\Engine\Run\Reconsider::PURPOSE) { $out['deciding'] += $usd; }
            }
        }
        return $out === null ? null : ['total' => round($out['total'], 6), 'deciding' => round($out['deciding'], 6)];
    }

    /** From the app's service (Service\RunService): what the storage holds for the search, read only. */
    public static function fromService(object $svc, string $datasetId, ?float $recordedPassUsd = null, ?float $recordedDecidingUsd = null): self
    {
        $d = $svc->getDataset($datasetId)->toArray();
        $runs = array_map(static fn($r): array => $r->toArray(), $svc->runs($datasetId));
        $rows = array_map(static fn($r): array => $r->toArray(), $svc->rows($datasetId, ['includeCut' => true]));
        return self::ordered($d, $runs, $rows, $recordedPassUsd, $recordedDecidingUsd);
    }

    private static function ordered(array $d, array $runs, array $rows, ?float $usd, ?float $deciding = null): self
    {
        usort($runs, static fn(array $a, array $b): int => ((int) ($a['cycle'] ?? 0)) <=> ((int) ($b['cycle'] ?? 0)));
        usort($rows, static fn(array $a, array $b): int => strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? '')));
        return new self($d, array_values($runs), array_values($rows), $usd, $deciding);
    }

    /** The rows the search keeps (every row but the cut ones), in stored order. @return list<array<string, mixed>> */
    public function kept(): array
    {
        return array_values(array_filter($this->rows, static fn(array $r): bool => ($r['reviewState'] ?? '') !== 'cut'));
    }

    /** @return list<string> the column names */
    public function columns(): array
    {
        return array_values(array_filter(array_map(static fn($f): string => (string) (is_array($f) ? ($f['name'] ?? '') : $f), (array) ($this->dataset['schema'] ?? [])), 'strlen'));
    }

    /** The page credits its passes spent. */
    public function pageCredits(): float
    {
        $sum = 0.0;
        foreach ($this->runs as $r) { $sum += (float) ($r['summary']['credits'] ?? 0); }
        return $sum > 0 ? $sum : (float) ($this->dataset['search']['credits'] ?? $this->dataset['stats']['credits'] ?? 0);
    }

    /**
     * Its AI dollars: its planning's and its passes', and of its passes' the deciding model's calls (its reconsiderations:
     * the planner's share of the passes; null when its recordings were not read).
     *
     * @return array{planning: float, passes: float, total: float, deciding: ?float}
     */
    public function aiUsd(): array
    {
        $planning = (float) ($this->dataset['stats']['planning_ai']['usd'] ?? 0) + (float) ($this->dataset['stats']['planning']['usd'] ?? 0);
        $passes = 0.0;
        $any = false;
        foreach ($this->runs as $r) {
            if (isset($r['summary']['llmUsd'])) { $any = true; $passes += (float) $r['summary']['llmUsd']; }
        }
        if (!$any && $this->recordedPassUsd !== null) { $passes = $this->recordedPassUsd; }
        return ['planning' => round($planning, 6), 'passes' => round($passes, 6), 'total' => round($planning + $passes, 6),
            'deciding' => $this->recordedDecidingUsd === null ? null : round($this->recordedDecidingUsd, 6)];
    }

    /** The minutes its passes ran (from their start and end times). */
    public function minutes(): float
    {
        $s = 0;
        foreach ($this->runs as $r) {
            $a = strtotime((string) ($r['startedAt'] ?? ''));
            $b = strtotime((string) ($r['finishedAt'] ?? ''));
            if ($a !== false && $b !== false && $b >= $a) { $s += $b - $a; }
        }
        return round($s / 60, 1);
    }
}
