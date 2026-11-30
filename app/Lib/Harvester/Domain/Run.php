<?php
namespace App\Lib\Harvester\Domain;

final class Run
{
    public function __construct(
        public readonly string $id,
        public readonly string $datasetId,
        public readonly string $planVersionId,
        public readonly int $cycle,
        public readonly RunStatus $status,
        public readonly ?string $startedAt,
        public readonly ?string $finishedAt,
        public readonly array $summary,
        public readonly ?string $haltReason,
    ) {}

    public function with(array $patch): self
    {
        $g = fn(string $k, $d) => array_key_exists($k, $patch) ? $patch[$k] : $d;
        $status = $g('status', $this->status);
        if (is_string($status)) { $status = RunStatus::from($status); }
        return new self(
            $this->id, $this->datasetId, $this->planVersionId, (int) $g('cycle', $this->cycle),
            $status, $g('startedAt', $this->startedAt), $g('finishedAt', $this->finishedAt),
            $g('summary', $this->summary), $g('haltReason', $this->haltReason),
        );
    }

    public static function fromArray(array $a): self
    {
        return new self(
            (string) $a['id'], (string) $a['datasetId'], (string) $a['planVersionId'], (int) $a['cycle'],
            RunStatus::from((string) $a['status']),
            isset($a['startedAt']) ? (string) $a['startedAt'] : null,
            isset($a['finishedAt']) ? (string) $a['finishedAt'] : null,
            (array) $a['summary'],
            isset($a['haltReason']) ? (string) $a['haltReason'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'datasetId' => $this->datasetId, 'planVersionId' => $this->planVersionId,
            'cycle' => $this->cycle, 'status' => $this->status->value, 'startedAt' => $this->startedAt,
            'finishedAt' => $this->finishedAt, 'summary' => $this->summary, 'haltReason' => $this->haltReason,
        ];
    }
}
