<?php
namespace Taphra\Migration\StateBackend;

/**
 * Contract for migration state persistence backends.
 *
 * A backend is responsible for recording which migration IDs have been
 * executed and in which batch, so that `migrate up` and `migrate down`
 * know exactly what still needs to run or be rolled back.
 *
 * Three built-in implementations are provided:
 *   - FileStateBackend    — JSON file (default; backward-compatible)
 *   - DatabaseStateBackend — SQL table (recommended for teams)
 *   - RedisStateBackend  — Redis key/set (ephemeral or cache-layer use)
 */
interface MigrationStateBackendInterface
{
    /**
     * Return a sorted (ascending) array of all migration IDs that have
     * already been executed against this environment.
     *
     * @return int[]
     */
    public function getRanIds(): array;

    /**
     * Return true when the given migration ID has already been run.
     *
     * @param int $id  Numeric migration identifier.
     * @return bool
     */
    public function hasRun(int $id): bool;

    /**
     * Record a migration as successfully executed.
     *
     * @param int    $id          Numeric migration identifier.
     * @param string $description Human-readable label (e.g. "CreateUsersTable").
     * @param int    $batch       Batch number (increments on each `migrate up` run).
     */
    public function markRan(int $id, string $description = '', int $batch = 1): void;

    /**
     * Remove the record for a migration that has been rolled back.
     *
     * @param int $id  Numeric migration identifier.
     */
    public function markRolledBack(int $id): void;

    /**
     * Return the highest migration ID that has been run, or 0 when no
     * migrations have been executed yet.
     *
     * @return int
     */
    public function getLatestId(): int;

    /**
     * Return the current batch number (the batch of the most recently
     * executed `migrate up` run), or 0 when the state is empty.
     *
     * @return int
     */
    public function getCurrentBatch(): int;
}
