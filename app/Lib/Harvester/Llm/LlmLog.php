<?php
namespace App\Lib\Harvester\Llm;

use App\Lib\Harvester\HarvesterConfig;

/**
 * The run recordings of every dataset (storage/scourjet/llm-log, harvester.yml llm.*): opens a
 * run's recorder when recording is on, and removes a dataset's recordings with its rows (Clear
 * rows) or the dataset itself (Delete), whether or not recording is on now.
 */
final class LlmLog
{
    public function __construct(
        private readonly string $dir,
        private readonly bool $record = true,
        private readonly int $maxBytesPerRun = 100 * 1048576,
        private readonly int $retentionDays = LlmRecorder::DEFAULT_RETENTION_DAYS,
        private readonly int $maxTotalBytes = 2048 * 1048576,
    ) {}

    public static function fromConfig(HarvesterConfig $cfg, string $dir): self
    {
        return new self($dir, $cfg->llmRecord(), $cfg->llmRecordMaxMbPerRun() * 1048576, $cfg->llmRecordRetentionDays(), $cfg->llmRecordMaxTotalMb() * 1048576);
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** The run's recorder, or null when llm.record is off. */
    public function open(string $datasetId, string $runId): ?LlmRecorder
    {
        return $this->record ? LlmRecorder::open($this->dir, $datasetId, $runId, $this->maxBytesPerRun, $this->retentionDays, $this->maxTotalBytes) : null;
    }

    /** Removes every recording of a dataset (its runs cannot be replayed after). */
    public function clear(string $datasetId): void
    {
        $dir = dirname(LlmRecorder::file($this->dir, $datasetId, 'run'));
        if (!is_dir($dir) || dirname($dir) !== rtrim($this->dir, '/')) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $f) { @unlink($f); }
        @rmdir($dir);
    }
}
