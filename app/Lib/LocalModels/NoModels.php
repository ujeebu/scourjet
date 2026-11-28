<?php

declare(strict_types=1);

namespace App\Lib\LocalModels;

/** No models sidecar: every call answers null, and the callers do what they do without one. */
final class NoModels implements ModelsClient
{
    public function __construct(private readonly string $why = 'no models sidecar is set') {}

    public function embed(array $texts, ?string $instruction = null): ?array
    {
        return null;
    }

    public function rerank(string $query, array $documents, ?string $instruction = null): ?array
    {
        return null;
    }

    public function gliner(array $texts, array $entities, array $relations = [], float $threshold = 0.5): ?array
    {
        return null;
    }

    public function lastFailure(): string
    {
        return $this->why;
    }
}
