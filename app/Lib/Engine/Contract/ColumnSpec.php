<?php

declare(strict_types=1);

namespace App\Lib\Engine\Contract;

/**
 * One column of the result: its name, its type, whether a row needs it, and whether it wants a second source.
 * registry: for a registry_id column, the registry scheme its ids follow (a name in app/Config/engine/registries.json).
 * person: the column is about a person (a decision maker's LinkedIn URL, their direct phone or email), whatever its
 * type; it stays in the customer's own results and never reaches the shared graph or a hard key.
 */
final class ColumnSpec
{
    public const TYPES = ['name', 'url', 'phone', 'email', 'address', 'person', 'role', 'date', 'number', 'enum', 'text', 'registry_id'];

    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly bool $required,
        public readonly bool $secondSource = false,
        public readonly string $registry = '',
        public readonly bool $person = false,
    ) {}

    /** @return array{name:string, type:string, required:bool, second_source:bool, registry:string, person:bool} */
    public function toArray(): array
    {
        return [
            'name' => $this->name, 'type' => $this->type, 'required' => $this->required, 'second_source' => $this->secondSource,
            'registry' => $this->registry, 'person' => $this->person,
        ];
    }

    public static function fromArray(array $a): self
    {
        return new self(
            (string) ($a['name'] ?? ''),
            (string) ($a['type'] ?? ''),
            (bool) ($a['required'] ?? false),
            (bool) ($a['second_source'] ?? false),
            (string) ($a['registry'] ?? ''),
            (bool) ($a['person'] ?? false),
        );
    }
}
