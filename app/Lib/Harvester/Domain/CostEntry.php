<?php
namespace App\Lib\Harvester\Domain;

final class CostEntry
{
    public function __construct(
        public readonly string $id,
        public readonly string $datasetId,
        public readonly string $runId,
        public readonly string $provider,
        public readonly string $op,
        public readonly float $credits,
        public readonly string $ts,
    ) {}

    public static function fromArray(array $a): self
    {
        return new self(
            (string) $a['id'],
            (string) $a['datasetId'],
            (string) $a['runId'],
            (string) $a['provider'],
            (string) $a['op'],
            (float) $a['credits'],
            (string) $a['ts'],
        );
    }

    public function toArray(): array
    {
        return [
            'id'        => $this->id,
            'datasetId' => $this->datasetId,
            'runId'     => $this->runId,
            'provider'  => $this->provider,
            'op'        => $this->op,
            'credits'   => $this->credits,
            'ts'        => $this->ts,
        ];
    }
}
