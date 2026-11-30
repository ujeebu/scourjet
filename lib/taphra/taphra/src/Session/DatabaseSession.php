<?php
namespace Taphra\Session;

use Taphra\TaphraException;
use Taphra\Config;
use Taphra\Criteria;
use Taphra\DatabaseConnection;
use Taphra\SchemaBuilder;
use Taphra\SqlQuery;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * Database-backed PHP session handler.
 *
 * Supports relational (MySQL / PostgreSQL / SQLite via PDO) and key-value
 * (Redis) backends.  Pass a connection name from `databases.yml` to the
 * constructor.
 *
 * ## Usage in bootstrap / app config
 *
 *   $handler = new DatabaseSession('main', 1800); // connection name, TTL in seconds
 *   session_set_save_handler($handler, true);
 *   session_start();
 *
 * The sessions table is created automatically on first use via SchemaBuilder.
 * The table name is configurable via `app.session.table` in app.yml (default: "sessions").
 *
 * For key-value backends (Redis) the TTL is passed directly to the store;
 * no table creation is needed.
 */
class DatabaseSession extends AbstractSession implements \SessionUpdateTimestampHandlerInterface {

  /** @var int DatabaseConnection::ARCHETYPE_* */
  protected $archetype = 0;
  /** @var int Session lifetime in seconds */
  protected $timeOut   = 0;
  /** @var string Sessions table name (relational only) */
  protected $table     = '';
  /** @var DatabaseConnection|null Active database connection */
  protected $conn      = null;
  /** @var string databases.yml entry, to reconnect after close() */
  protected $dbConnection = '';
  /** @var bool close() ran: open() connects again (a second session_start()) */
  protected $closed = false;

  /**
   * @param  string $dbConnection  Connection name from databases.yml.
   * @param  int    $timeOut       Session lifetime in seconds (default: 1800).
   * @throws TaphraException      If the connection config is missing or the DB type is unsupported.
   */
  public function __construct(string $dbConnection, int $timeOut = 1800) {
    $dbConfig = Config::get("databases.{$dbConnection}");
    if (!$dbConfig) {
      throw new TaphraException("Could not find '$dbConnection' entry in databases.yml");
    }

    $this->dbConnection = $dbConnection;
    $this->archetype = DatabaseConnection::getArcheTypeByType($dbConfig['type']);
    $this->timeOut   = $timeOut;

    if ($this->archetype === DatabaseConnection::ARCHETYPE_RELATIONAL) {
      $this->table = Config::get('app.session.table') ?: 'sessions';
      $this->conn  = DatabaseConnection::load($dbConnection);
      $this->createTable();

    } elseif ($this->archetype === DatabaseConnection::ARCHETYPE_KEYVAL) {
      $this->conn = DatabaseConnection::load($dbConnection);

    } else {
      throw new TaphraException(
        "Database type '{$dbConfig['type']}' is not supported for session storage."
      );
    }
  }

  // ---------------------------------------------------------------------------
  // SessionHandlerInterface
  // ---------------------------------------------------------------------------

  /**
   * {@inheritdoc}
   */
  public function open(string $path, string $name): bool {
    if ($this->closed) {
      $this->conn   = DatabaseConnection::load($this->dbConnection);
      $this->closed = false;
    }
    return true;
  }

  /**
   * {@inheritdoc}
   */
  public function close(): bool {
    if ($this->conn !== null) {
      $this->conn->close();
      $this->closed = true;
    }
    return true;
  }

  /**
   * Read session data by session ID.
   *
   * Returns an empty string (not false) when the session is not found or has
   * expired — PHP's session machinery requires this.
   *
   * {@inheritdoc}
   */
  public function read(string $sessionId): string {
    if ($this->archetype === DatabaseConnection::ARCHETYPE_RELATIONAL) {
      $row = (new SqlQuery($this->conn))
          ->select('*')
          ->from($this->table)
          ->where(new Criteria('id', '=', $sessionId))
          ->fetch(false, false);

      if (empty($row)) {
        return '';
      }

      if ($row['expires'] > date('Y-m-d H:i:s')) {
        return (string) ($row['data'] ?? '');
      }

      // Session expired — clean up
      $this->deleteById($sessionId);
      return '';
    }

    // Key-value backend
    $data = $this->conn->findByKey($sessionId);
    return empty($data) ? '' : (string) $data;
  }

  /**
   * Write session data.
   *
   * Uses an upsert (INSERT … ON CONFLICT / ON DUPLICATE KEY UPDATE / MERGE)
   * so new and existing sessions are handled atomically in a single query.
   *
   * {@inheritdoc}
   */
  public function write(string $sessionId, string $data): bool {
    if ($this->archetype === DatabaseConnection::ARCHETYPE_RELATIONAL) {
      $expires = date('Y-m-d H:i:s', time() + $this->timeOut);
      $row     = ['id' => $sessionId, 'data' => $data, 'expires' => $expires];
      (new SqlQuery($this->conn))
          ->upsert($this->table, $row, ['id'])
          ->execute();
      return true;
    }

    // Key-value backend
    $this->conn->updateByKey($sessionId, $data, $this->timeOut);
    return true;
  }

  /**
   * Destroy a session by ID.
   *
   * {@inheritdoc}
   */
  public function destroy(string $sessionId): bool {
    if ($this->archetype === DatabaseConnection::ARCHETYPE_RELATIONAL) {
      $this->deleteById($sessionId);
    } else {
      $this->conn->deleteByKey($sessionId);
    }
    return true;
  }

  /**
   * Garbage-collect expired sessions.
   *
   * Deletes rows where `expires` is in the past using the connection's
   * dialect-appropriate current-timestamp expression ($conn->now()).
   * Key-value stores handle TTL expiry automatically; this is a no-op for them.
   *
   * {@inheritdoc}
   */
  public function gc(int $maxLifetime): int|false {
    if ($this->archetype === DatabaseConnection::ARCHETYPE_RELATIONAL) {
      (new SqlQuery($this->conn))
          ->delete($this->table, new Criteria('expires', '<=', $this->conn->now()))
          ->execute();
    }
    return 0;
  }

  // ---------------------------------------------------------------------------
  // SessionUpdateTimestampHandlerInterface
  // ---------------------------------------------------------------------------

  /**
   * With session.use_strict_mode (always on, see Session::applyCookieSettings())
   * PHP asks this before using a session ID from the cookie: an ID this store
   * never issued (or one that expired) is refused and a new one is made, so an
   * attacker cannot plant a session ID they know.
   */
  public function validateId(string $sessionId): bool {
    if ($this->archetype === DatabaseConnection::ARCHETYPE_RELATIONAL) {
      $row = (new SqlQuery($this->conn))
          ->select(['id', 'expires'])
          ->from($this->table)
          ->where(new Criteria('id', '=', $sessionId))
          ->fetch(false, false);
      return !empty($row) && $row['expires'] > date('Y-m-d H:i:s');
    }
    $data = $this->conn->findByKey($sessionId);
    return $data !== null && $data !== false && $data !== '';
  }

  /** Unchanged data (lazy write): only push the expiry forward. */
  public function updateTimestamp(string $sessionId, string $data): bool {
    return $this->write($sessionId, $data);
  }

  // ---------------------------------------------------------------------------
  // Internals
  // ---------------------------------------------------------------------------

  /**
   * Create the sessions table and index if they do not already exist.
   *
   * SchemaBuilder handles quoting and column-type mapping per driver;
   * create() also emits the expires index (inline for MySQL, separate
   * CREATE INDEX for Postgres / SQLite).
   */
  protected function createTable(): void {
    $schema = new SchemaBuilder($this->conn);
    if (!$schema->hasTable($this->table)) {
      $schema->create($this->table, function ($t) {
        $t->string('id', 255)->primary();
        $t->dateTime('expires')->index();
        $t->text('data')->nullable();
      });
    }
  }

  /**
   * Delete a single session row by its ID.
   */
  private function deleteById(string $sessionId): void {
    (new SqlQuery($this->conn))
        ->delete($this->table, new Criteria('id', '=', $sessionId))
        ->execute();
  }
}
