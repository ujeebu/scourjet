<?php
namespace Taphra\Migration\StateBackend;

use Taphra\SqlDatabaseConnection;
use Taphra\SchemaBuilder;
use Taphra\SqlQuery;
use Taphra\Criteria;

/**
 * SQL-table migration state backend.
 *
 * Stores which migrations have been run in a `schema_migrations` table
 * (name is configurable).  The table is created automatically on first use
 * via SchemaBuilder, and all reads/writes go through SqlQuery so the full
 * connection-management, query-logging, and adapter stack is honoured.
 *
 * This is the recommended backend for teams: state lives in the same
 * database as the application, travels with backups, and is visible from
 * any developer's workstation without file-sharing.
 *
 * Configuration (migrations.yml)
 * ──────────────────────────────
 * state:
 *   backend: database
 *   database:
 *     connection: app_master   # key in databases.yml
 *     table: schema_migrations # optional, default: schema_migrations
 */
class DatabaseStateBackend implements MigrationStateBackendInterface
{
    /** @var SqlDatabaseConnection */
    private $conn;

    /** @var SchemaBuilder */
    private $schema;

    /** @var string Name of the migrations tracking table. */
    private $table;

    /** @var bool Whether the table has been verified/created this run. */
    private $booted = false;

    /**
     * @param SqlDatabaseConnection $conn   An active connection instance.
     * @param string                $table  Name of the migrations tracking table.
     */
    public function __construct(SqlDatabaseConnection $conn, string $table = 'schema_migrations')
    {
        $this->conn   = $conn;
        $this->schema = new SchemaBuilder($conn);
        $this->table  = $table;
    }

    /**
     * Build an instance from a databases.yml connection key.
     *
     * @param  string $connectionKey  Connection key as defined in databases.yml.
     * @param  string $table          Migrations table name.
     * @return self
     */
    public static function fromConnectionKey(string $connectionKey, string $table = 'schema_migrations'): self
    {
        return new self(SqlDatabaseConnection::load($connectionKey), $table);
    }

    /**
     * {@inheritdoc}
     */
    public function getRanIds(): array
    {
        $this->boot();

        $rows = (new SqlQuery($this->conn))
            ->select('id')
            ->from($this->table)
            ->fetch(true, false);

        if (!is_array($rows)) {
            return [];
        }

        $ids = array_map('intval', array_column($rows, 'id'));
        sort($ids, SORT_NUMERIC); // physical row order is not migration order: a down must walk ids descending

        return $ids;
    }

    /**
     * {@inheritdoc}
     */
    public function hasRun(int $id): bool
    {
        $this->boot();

        $row = (new SqlQuery($this->conn))
            ->select('COUNT(*) AS cnt')
            ->from($this->table)
            ->where(new Criteria('id', '=', $id))
            ->fetch(false, false);

        return isset($row['cnt']) && (int) $row['cnt'] > 0;
    }

    /**
     * {@inheritdoc}
     */
    public function markRan(int $id, string $description = '', int $batch = 1): void
    {
        $this->boot();

        (new SqlQuery($this->conn))
            ->insert($this->table, [
                'id'          => $id,
                'description' => $description,
                'batch'       => $batch,
                'ran_at'      => date('Y-m-d H:i:s'),
            ])
            ->execute();
    }

    /**
     * {@inheritdoc}
     */
    public function markRolledBack(int $id): void
    {
        $this->boot();

        (new SqlQuery($this->conn))
            ->delete($this->table, new Criteria('id', '=', $id))
            ->execute();
    }

    /**
     * {@inheritdoc}
     */
    public function getLatestId(): int
    {
        $this->boot();

        $row = (new SqlQuery($this->conn))
            ->select('MAX(id) AS max_id')
            ->from($this->table)
            ->fetch(false, false);

        return isset($row['max_id']) ? (int) $row['max_id'] : 0;
    }

    /**
     * {@inheritdoc}
     */
    public function getCurrentBatch(): int
    {
        $this->boot();

        $row = (new SqlQuery($this->conn))
            ->select('MAX(batch) AS max_batch')
            ->from($this->table)
            ->fetch(false, false);

        return isset($row['max_batch']) ? (int) $row['max_batch'] : 0;
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    /**
     * Create the tracking table if it does not already exist.
     *
     * Uses SchemaBuilder so column types are adapted per driver (SQLite,
     * MySQL, Postgres, MSSQL) without any conditional SQL in this class.
     * Safe to call multiple times; executes at most once per request.
     */
    private function boot(): void
    {
        if ($this->booted) {
            return;
        }

        if (!$this->schema->hasTable($this->table)) {
            $this->schema->create($this->table, function ($t) {
                $t->bigInteger('id');
                $t->string('description', 255)->default('');
                $t->integer('batch')->default(1);
                $t->dateTime('ran_at');
            });
        }

        $this->booted = true;
    }
}
