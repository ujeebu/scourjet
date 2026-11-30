<?php
namespace Taphra\Queue;

use Taphra\DatabaseConnection;
use Taphra\SqlDatabaseConnection;
use Taphra\SchemaBuilder;
use Taphra\TableBlueprint;

/*
Taphra (https://github.com/taphra/taphra)
*/

/**
 * Database-backed queue adapter.
 *
 * Jobs are stored in a `_queue_jobs_` table.  The table is created
 * automatically on first use when autoMigrate is true (the default).
 *
 * Uses the Taphra /db package — no direct PDO wiring needed.
 * The connection is resolved from databases.yml by name, so you can
 * point the queue at any configured database (main app DB, a dedicated
 * queue DB, SQLite file for local dev, etc.).
 *
 * queue.yml configuration:
 *
 *   default:
 *     type:       database
 *     connection: myapp        # key in databases.yml; defaults to "default"
 *
 * Payloads are stored with QueuePayload: strings as they are, arrays and
 * other values as JSON that pull() decodes again.
 *
 * pull() uses a polling loop (sleep 1 s between polls).  For
 * sub-millisecond pickup latency in production, use the Redis driver.
 */
class DatabaseQueue extends AbstractQueue
{
    /** @var SqlDatabaseConnection */
    private SqlDatabaseConnection $conn;

    /** @var bool */
    private bool $autoMigrate;

    /** @var bool */
    private bool $tableEnsured = false;

    /**
     * @param array $config  Keys: connection (databases.yml name, default "default"),
     *                             autoMigrate (bool, default true)
     */
    public function __construct(array $config)
    {
        $connectionName    = $config['connection'] ?? 'default';
        $this->autoMigrate = (bool) ($config['autoMigrate'] ?? true);
        $this->conn        = DatabaseConnection::load($connectionName);
    }

    // -------------------------------------------------------------------------
    // AbstractQueue contract
    // -------------------------------------------------------------------------

    public function push(string $queueName, QueueJobOrMessage $msgOrJob): mixed
    {
        $this->ensureTable();
        $stmt = $this->conn->statementPrepare(
            'INSERT INTO _queue_jobs_ (queue, payload) VALUES (:queue, :payload)'
        );
        $this->conn->statementExecute($stmt, [
            ':queue'   => $queueName,
            ':payload' => QueuePayload::encode($msgOrJob->getData()),
        ]);
        return (int) $this->conn->lastInsertId();
    }

    /**
     * Reserve and return the next ready job on $queueName.
     *
     * Blocks in a polling loop when $timeout is null.
     * Returns immediately (null) when $timeout is 0 and the queue is empty.
     * Polls up to $timeout seconds, then returns null.
     */
    public function pull(string $queueName, ?int $timeout = null): ?QueueJobOrMessage
    {
        $this->ensureTable();
        $deadline = $timeout === null ? PHP_INT_MAX : (time() + $timeout);

        while (true) {
            $row = $this->reserveNext($queueName);
            if ($row) {
                return new QueueJobOrMessage($this, QueuePayload::decode($row['payload']), (string) $row['id']);
            }
            if ($timeout === 0 || time() >= $deadline) {
                return null;
            }
            sleep(1);
        }
    }

    /**
     * Fetch a job by its row id, whatever its status (ready, reserved or failed).
     * Finished jobs are deleted, so they are not found.
     *
     * @return QueueJobOrMessage|null null when no row has that id.
     */
    public function getJobById(string $jobId): ?QueueJobOrMessage
    {
        $this->ensureTable();
        $stmt = $this->conn->statementPrepare(
            'SELECT * FROM _queue_jobs_ WHERE id = :id'
        );
        $this->conn->statementExecute($stmt, [':id' => (int) $jobId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return new QueueJobOrMessage($this, QueuePayload::decode($row['payload']), (string) $row['id']);
    }

    /** Mark job as failed/buried (keeps row for inspection). */
    public function delete(string $jobId): void
    {
        $this->ensureTable();
        $stmt = $this->conn->statementPrepare(
            'UPDATE _queue_jobs_ SET status = :status WHERE id = :id'
        );
        $this->conn->statementExecute($stmt, [':status' => 'failed', ':id' => (int) $jobId]);
    }

    /** Mark job as successfully processed (deletes row). */
    public function done(string $jobId): void
    {
        $this->ensureTable();
        $stmt = $this->conn->statementPrepare('DELETE FROM _queue_jobs_ WHERE id = :id');
        $this->conn->statementExecute($stmt, [':id' => (int) $jobId]);
    }

    /** Release a reserved job back to ready state. */
    public function requeue(string $jobId): void
    {
        $this->ensureTable();
        $stmt = $this->conn->statementPrepare(
            'UPDATE _queue_jobs_ SET status = :status, reserved_at = NULL WHERE id = :id'
        );
        $this->conn->statementExecute($stmt, [':status' => 'ready', ':id' => (int) $jobId]);
    }

    /** Delete all ready jobs on the given queue channel (leaves reserved/failed rows). */
    public function clear(string $queueName): void
    {
        $this->ensureTable();
        $stmt = $this->conn->statementPrepare(
            'DELETE FROM _queue_jobs_ WHERE queue = :queue AND status = :status'
        );
        $this->conn->statementExecute($stmt, [':queue' => $queueName, ':status' => 'ready']);
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    /**
     * Atomically reserve the next ready job.
     *
     * SQLite serialises writes, so a SELECT + conditional UPDATE is safe.
     * MySQL / PostgreSQL use a transaction with SELECT FOR UPDATE to prevent
     * two workers from claiming the same row.
     *
     * @return array|false
     */
    private function reserveNext(string $queueName): array|false
    {
        $isSqlite = $this->conn->getTypeId() === DatabaseConnection::CONNTYPE_SQLITE;
        $now      = date('Y-m-d H:i:s');

        if ($isSqlite) {
            $stmt = $this->conn->statementPrepare(
                'SELECT * FROM _queue_jobs_
                  WHERE queue = :queue AND status = :status
                  ORDER BY id ASC LIMIT 1'
            );
            $this->conn->statementExecute($stmt, [':queue' => $queueName, ':status' => 'ready']);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                return false;
            }
            $upd = $this->conn->statementPrepare(
                'UPDATE _queue_jobs_
                    SET status = :res, reserved_at = :now, attempts = attempts + 1
                  WHERE id = :id AND status = :ready'
            );
            $this->conn->statementExecute($upd, [
                ':res'   => 'reserved',
                ':now'   => $now,
                ':id'    => $row['id'],
                ':ready' => 'ready',
            ]);
            // Another worker may have grabbed it between SELECT and UPDATE.
            return $this->conn->affectedRows() ? $row : false;
        }

        // MySQL / PostgreSQL: transaction + SELECT FOR UPDATE for multi-worker safety.
        $this->conn->beginTransaction();
        try {
            $stmt = $this->conn->statementPrepare(
                'SELECT * FROM _queue_jobs_
                  WHERE queue = :queue AND status = :status
                  ORDER BY id ASC LIMIT 1
                  FOR UPDATE'
            );
            $this->conn->statementExecute($stmt, [':queue' => $queueName, ':status' => 'ready']);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                $this->conn->rollback();
                return false;
            }
            $upd = $this->conn->statementPrepare(
                'UPDATE _queue_jobs_
                    SET status = :res, reserved_at = :now, attempts = attempts + 1
                  WHERE id = :id'
            );
            $this->conn->statementExecute($upd, [
                ':res' => 'reserved',
                ':now' => $now,
                ':id'  => $row['id'],
            ]);
            $this->conn->commit();
            return $row;
        } catch (\Exception $e) {
            $this->conn->rollback();
            throw $e;
        }
    }

    /** Create the _queue_jobs_ table if it does not exist. */
    private function ensureTable(): void
    {
        if ($this->tableEnsured || !$this->autoMigrate) {
            $this->tableEnsured = true;
            return;
        }
        $this->tableEnsured = true;

        $schema = new SchemaBuilder($this->conn);
        if ($schema->hasTable('_queue_jobs_')) {
            return;
        }

        $schema->create('_queue_jobs_', function (TableBlueprint $t) {
            $t->id();
            $t->string('queue', 128)->default('default')->index();
            $t->text('payload');
            $t->string('status', 16)->default('ready');
            $t->integer('attempts')->default(0);
            $t->dateTime('reserved_at')->nullable();
            $t->dateTime('created_at')->nullable();
        });
    }
}
