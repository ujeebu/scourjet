<?php
namespace App\Lib\Harvester\Domain;

final class PlanVersion
{
    public function __construct(
        public readonly string $id,
        public readonly string $datasetId,
        public readonly int $version,
        public readonly int $cycle,
        public readonly array $body,
        public readonly PlanStatus $status,
        public readonly array $provenance,
        public readonly array $feasibility,
        public readonly array $creditEstimate,
        public readonly ?string $createdAt,
        public readonly ?string $approvedAt,
    ) {}

    public static function canonicalize(array $body): string
    {
        $sort = function (&$v) use (&$sort) {
            if (is_array($v)) {
                if (array_is_list($v)) { foreach ($v as &$x) { $sort($x); } }
                else { ksort($v); foreach ($v as &$x) { $sort($x); } }
            }
        };
        $sort($body);
        return json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function hash(): string
    {
        return substr(hash('sha256', self::canonicalize($this->body)), 0, 12);
    }

    public function with(array $patch): self
    {
        $g = fn(string $k, $d) => array_key_exists($k, $patch) ? $patch[$k] : $d;
        $status = $g('status', $this->status);
        if (is_string($status)) { $status = PlanStatus::from($status); }
        return new self(
            $this->id, $this->datasetId, $g('version', $this->version), $g('cycle', $this->cycle),
            $g('body', $this->body), $status, $g('provenance', $this->provenance),
            $g('feasibility', $this->feasibility), $g('creditEstimate', $this->creditEstimate),
            $g('createdAt', $this->createdAt), $g('approvedAt', $this->approvedAt),
        );
    }

    public static function fromArray(array $a): self
    {
        return new self(
            (string) $a['id'], (string) $a['datasetId'], (int) $a['version'], (int) $a['cycle'],
            (array) $a['body'], PlanStatus::from((string) $a['status']),
            (array) $a['provenance'], (array) $a['feasibility'], (array) $a['creditEstimate'],
            isset($a['createdAt']) ? (string) $a['createdAt'] : null,
            isset($a['approvedAt']) ? (string) $a['approvedAt'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'datasetId' => $this->datasetId, 'version' => $this->version, 'cycle' => $this->cycle,
            'body' => $this->body, 'status' => $this->status->value, 'provenance' => $this->provenance,
            'feasibility' => $this->feasibility, 'creditEstimate' => $this->creditEstimate,
            'createdAt' => $this->createdAt, 'approvedAt' => $this->approvedAt,
        ];
    }
}
