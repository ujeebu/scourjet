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

    /** Days a recording is kept after its last write (llm.retention_days). */
    public function retentionDays(): int
    {
        return $this->retentionDays;
    }

    /**
     * Removes every recording of a dataset (its runs cannot be replayed after): its folder's files, then the folder. Only
     * for a dataset id that can be a folder name (letters, digits, - and _), never one that could name another folder.
     */
    public function clear(string $datasetId): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $datasetId) !== 1) {
            return;
        }
        $dir = rtrim($this->dir, '/') . '/' . $datasetId;
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if ($name !== '.' && $name !== '..' && is_file($dir . '/' . $name)) { @unlink($dir . '/' . $name); }
        }
        @rmdir($dir);
    }
}
