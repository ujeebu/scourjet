<?php
namespace App\Lib\Harvester;

final class Row
{
    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $provenance
     * @param list<string> $missingFields
     */
    public function __construct(
        public array $data = [],
        public array $provenance = [],
        public float $score = 0.0,
        public string $status = 'new',
        public array $missingFields = [],
        public int $creditsCost = 0,
        public string $dedupKey = '',
    ) {}

    /**
     * The entry's own detail-page link, used to fetch missing fields. Resolved
     * generically (not tied to a schema field name or provider): a `url` data field
     * if the schema has one, else the engine-captured provenance `detail_url`.
     */
    public function detailUrl(): ?string
    {
        $u = trim((string) ($this->data['url'] ?? $this->provenance['detail_url'] ?? ''));
        return $u !== '' ? $u : null;
    }
}
