<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/**
 * The plans made for review, one file per request (plans/<id>.json): the setup's structure, the v2 plan body, the deciding
 * model, the AI dollars and seconds it took, when, its version, and the earlier reviewed plans of the request (history:
 * each with its review and score, the "before" of a held-out request planned again). A failed plan is kept with its reason.
 */
final class PlanStore
{
    public const PLANNED = 'planned';
    public const FAILED = 'failed';

    public function __construct(private readonly RecordFiles $files) {}

    /** @return ?array<string, mixed> */
    public function get(string $id): ?array
    {
        return $this->files->get($id);
    }

    /** @param array<string, mixed> $record */
    public function put(string $id, array $record): void
    {
        $this->files->put($id, $record);
    }

    /** @return array<string, array<string, mixed>> by request id */
    public function all(): array
    {
        return $this->files->all();
    }

    /** @param ?array<string, mixed> $record */
    public static function planned(?array $record): bool
    {
        return ($record['status'] ?? null) === self::PLANNED;
    }

    /** @param ?array<string, mixed> $record */
    public static function version(?array $record): int
    {
        return (int) ($record['version'] ?? 0);
    }
}
