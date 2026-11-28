<?php
namespace App\Lib\Harvester\Domain;

final class RunEvent
{
    public function __construct(
        public readonly string $id,
        public readonly string $runId,
        public readonly int $seq,
        public readonly string $ts,
        public readonly RunStage $stage,
        public readonly string $type,
        public readonly string $message,
        public readonly float $credits,
        public readonly array $metrics,
    ) {}

    public static function fromArray(array $a): self
    {
        return new self(
            (string) $a['id'], (string) $a['runId'], (int) $a['seq'], (string) $a['ts'],
            RunStage::from((string) $a['stage']), (string) $a['type'], (string) $a['message'],
            (float) $a['credits'], (array) $a['metrics'],
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'runId' => $this->runId, 'seq' => $this->seq, 'ts' => $this->ts,
            'stage' => $this->stage->value, 'type' => $this->type, 'message' => $this->message,
            'credits' => $this->credits, 'metrics' => $this->metrics,
        ];
    }
}
