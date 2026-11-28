<?php
namespace App\Lib\Harvester\Domain;

final class Template
{
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly array $schema,
        public readonly array $sources = [],
        public readonly array $providers = [],
        public readonly array $models = [],
        public readonly array $rules = [],
        public readonly array $stopConditions = [],
    ) {}

    public static function fromArray(array $a): self
    {
        return new self(
            (string) ($a['key'] ?? ''),
            (string) ($a['name'] ?? ($a['key'] ?? '')),
            (array) ($a['schema'] ?? []),
            (array) ($a['sources'] ?? []),
            (array) ($a['providers'] ?? []),
            (array) ($a['models'] ?? []),
            (array) ($a['rules'] ?? []),
            (array) ($a['stop_conditions'] ?? $a['stopConditions'] ?? []),
        );
    }

    public function toArray(): array
    {
        return [
            'key' => $this->key, 'name' => $this->name, 'schema' => $this->schema,
            'sources' => $this->sources, 'providers' => $this->providers, 'models' => $this->models,
            'rules' => $this->rules, 'stop_conditions' => $this->stopConditions,
        ];
    }
}
