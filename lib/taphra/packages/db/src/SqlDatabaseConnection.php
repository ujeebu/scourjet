<?php
namespace Taphra;

use Taphra\Database\SqlAdapter;
use Taphra\Database\MysqlAdapter;
use Taphra\Db\DbException;

/*

Taphra (https://github.com/taphra/taphra)

*/

class SqlDatabaseConnection extends DatabaseConnection {

  /**
   * Column metadata for one table on PostgreSQL 12+. Bound parameter: table name.
   * Uses pg_get_expr() (pg_attrdef.adsrc was removed in PG 12), restricts to the
   * current search_path, and skips dropped columns.
   */
  private const PG_SCHEMA_SQL = <<<'SQL'
SELECT a.attname                               AS field,
       format_type(a.atttypid, a.atttypmod)    AS type,
       NOT a.attnotnull                        AS is_null,
       pg_get_expr(d.adbin, d.adrelid)         AS default_value,
       COALESCE(i.indisprimary, false)         AS is_primary,
       a.attgenerated <> ''                    AS is_generated
FROM pg_attribute a
JOIN pg_class     c ON c.oid = a.attrelid
JOIN pg_namespace n ON n.oid = c.relnamespace
LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
LEFT JOIN pg_index   i ON i.indrelid = a.attrelid AND a.attnum = ANY(i.indkey) AND i.indisprimary
WHERE c.relname = ?
  AND n.nspname = ANY(current_schemas(false))
  AND a.attnum > 0
  AND NOT a.attisdropped
ORDER BY a.attnum
SQL;


  /** SQLite table that holds the named locks of getLock(). */
  public const LOCK_TABLE = '_locks_';

  private const SQLITE_LOCK_TABLE_SQL = 'CREATE TABLE IF NOT EXISTS "' . self::LOCK_TABLE . '" '
    . '(name TEXT PRIMARY KEY NOT NULL, owner TEXT NOT NULL, expires_at INTEGER NOT NULL)';

  /** Insert the lock row; take over a row of this owner (renew) or one that has expired. */
  private const SQLITE_TRY_LOCK_SQL = 'INSERT INTO "' . self::LOCK_TABLE . '" (name, owner, expires_at) VALUES (?, ?, ?) '
    . 'ON CONFLICT (name) DO UPDATE SET owner = excluded.owner, expires_at = excluded.expires_at '
    . 'WHERE "' . self::LOCK_TABLE . '".owner = excluded.owner OR "' . self::LOCK_TABLE . '".expires_at <= ?';

  private const SQLITE_UNLOCK_SQL = 'DELETE FROM "' . self::LOCK_TABLE . '" WHERE name = ? AND owner = ?';

  private const PG_TRY_LOCK_SQL = 'SELECT pg_try_advisory_lock(CAST(? AS bigint))';

  private const PG_UNLOCK_SQL = 'SELECT pg_advisory_unlock(CAST(? AS bigint))';

  /** Seconds between two tries while getLock() waits on PostgreSQL or SQLite. */
  private const LOCK_RETRY_SECONDS = 0.05;

  /** @var string|null Owner token of this connection's SQLite lock rows. */
  private $lockOwner = null;

  /** @var bool Whether the SQLite lock table is known to exist. */
  private $lockTableReady = false;

  protected $pdoInstance = null;
  protected $curStatementObj = null;
  protected $affectedRows = 0;
//  protected $sqlAdapter = null;

  /** @var TypeCaster|null  Lazily created by castRow(); replace via setTypeCaster(). */
  protected $typeCaster = null;
  protected $lastStatement = '';

  /** @var int */
  protected $maxConnectRetries = 1;

  /** @var int milliseconds to wait between retries */
  protected $connectRetryDelayMs = 200;

  /** @var array<string,array> table => schemaMap cache for type casting */
  private $typeCastMaps = [];

  /**
   * Configure automatic reconnect retries on connection failure.
   * @param int $maxRetries  Total attempts (1 = no retry, 2 = one retry, etc.)
   * @param int $delayMs     Milliseconds to sleep between attempts
   * @return $this
   */
  public function setRetry($maxRetries, $delayMs = 200)
  {
      $this->maxConnectRetries = max(1, (int)$maxRetries);
      $this->connectRetryDelayMs = max(0, (int)$delayMs);
      return $this;
  }

  /**
   * Return a SqlRawExpr representing the current timestamp in the dialect
   * of this connection.  Use as a Criteria value to avoid quoting:
   *
   *   new Criteria('expires', '<=', $conn->now())
   *   // MySQL/Postgres → expires <= NOW()
   *   // SQLite         → expires <= datetime('now')
   *   // MSSQL          → expires <= GETDATE()
   *
   * @return SqlRawExpr
   */
  public function now(): SqlRawExpr
  {
      switch ($this->getTypeId()) {
          case DatabaseConnection::CONNTYPE_SQLITE: return new SqlRawExpr("datetime('now')");
          case DatabaseConnection::CONNTYPE_MSSQL:  return new SqlRawExpr('GETDATE()');
          default:                                   return new SqlRawExpr('NOW()');
      }
  }

  /**
   * Standard SQL (SQLite, PostgreSQL, MSSQL) escapes a quote by doubling it;
   * the MySQL-style backslash escaping of the parent applies to MySQL only.
   *
   * @deprecated Bind values instead (see DatabaseConnection::escapeValue()).
   * @param mixed $value
   * @return mixed
   */
  public function escapeValue($value)
  {
      if ($this->getTypeId() === self::CONNTYPE_MYSQL || $this->getTypeId() === null) {
          return parent::escapeValue($value);
      }
      if (is_array($value)) {
          return array_map([$this, 'escapeValue'], $value);
      }
      if (!empty($value) && is_string($value)) {
          return str_replace(["\0", "'"], ['', "''"], $value);
      }
      return $value;
  }

  /**
   * Quote a string literal with the driver's own escaping (PDO::quote), which
   * knows the server settings (standard_conforming_strings, NO_BACKSLASH_ESCAPES).
   * Falls back to the dialect rules when there is no live handle.
   */
  protected function quoteString(string $value): string
  {
      if ($this->pdoInstance instanceof \PDO) {
          try {
              $quoted = $this->pdoInstance->quote(str_replace("\0", '', $value), \PDO::PARAM_STR);
              if (is_string($quoted)) {
                  return $quoted;
              }
          } catch (\Throwable $e) {
              // driver without quote() support: use the dialect rules below
          }
      }
      return parent::quoteString($value);
  }

  /**
   * Enable automatic type casting for rows fetched from $table.
   * Fetches the schema once and caches it.
   *
   * @param string $table
   * @return $this
   */
  public function enableTypeCasting($table)
  {
      if (!isset($this->typeCastMaps[$table])) {
          $schema = $this->getSchema($table);
          $map = [];
          foreach ($schema as $col => $info) {
              $map[$col] = $info['type'] ?? '';
          }
          $this->typeCastMaps[$table] = $map;
      }
      return $this;
  }

  /**
   * Cast a fetched row using the registered type map for $table.
   * No-op if type casting is not enabled for the table.
   *
   * @param array  $row
   * @param string $table
   * @return array
   */
  public function castRow(array $row, $table)
  {
      if (!isset($this->typeCastMaps[$table])) {
          return $row;
      }
      if ($this->typeCaster === null) {
          $this->typeCaster = new TypeCaster();
      }
      return $this->typeCaster->castRow($row, $this->typeCastMaps[$table]);
  }

  /**
   * Replace the TypeCaster used by castRow() (e.g. to add custom column types).
   */
  public function setTypeCaster(TypeCaster $caster): void
  {
      $this->typeCaster = $caster;
  }

  /**
   *
   * @param mixed $type
   * @param mixed $host
   * @param mixed $port
   * @param mixed $name
   * @param mixed $charset
   * @param mixed $username
   * @param mixed $password
   * @param mixed $driver
   * @param mixed $persistent
   * @param mixed $extraParams
   * @return mixed
   * @throws DbException
   */
  public function connect($type, $host, $port, $name, $charset="utf8", $username = "", $password = "", $driver = "", $persistent=true,$extraParams=[]) {

    $this->type = $type;
    $this->typeId = self::getDatabaseTypeId($type);

    $dsn = "";

    // "param.<name>" keys of $extraParams become "<name>=<value>" DSN parameters.
    $extra = [];
    if (!empty($extraParams)) {
      foreach($extraParams as $k=>$v) {
        if (stripos($k,"param.")===0) {
          $extra[] = substr($k,6)."=$v";
        }
      }
    }
    $extra = !empty($extra) ? ";".implode(";",$extra) : "";

    switch ($this->typeId) {
      case self::CONNTYPE_MYSQL: $port = $port ? ";port=$port" : "";
        $dsn = "mysql:host=$host;charset=$charset;dbname=$name" . $port . $extra;
        break;

      // PDO_PGSQL ignores charset= in the DSN; client_encoding is set post-connect below.
      case self::CONNTYPE_POSTGRES: $port = $port ? ";port=$port" : "";
        $dsn = "pgsql:host=$host;dbname=$name" . $port . $extra;
        break;

      case self::CONNTYPE_ORACLE: $port = $port ? ",$port" : "";
        $dsn = "oci:dbname=$name" . $port . ";charset=$charset" . $extra;
        break;

      case self::CONNTYPE_DB2: $port = $port ? ";port=$port" : "";
        $dsn = "ibm:DRIVER={IBM DB2 ODBC DRIVER};DATABASE=$name;HOSTNAME=$host;PROTOCOL=TCPIP;CHARSET=$charset" . $port . $extra;
        break;

      case self::CONNTYPE_INFORMIX: $port = $port ? ";service=$port" : "";
        $dsn = "informix:host=$host;database=$name;protocol=onsoctcp;EnableScrollableCursors=1;charset=$charset" . $port . $extra;
        break;

      case self::CONNTYPE_MSSQL: $port = $port ? ";port=$port" : "";
        $dsn = "dblib:host=$host;dbname=$name;charset=$charset" . $port . $extra;
        break;

      // SQLite always uses UTF-8 internally; no charset DSN parameter is supported.
      // Persistent connections to :memory: SQLite databases are never useful — each
      // persistent handle would share state across otherwise independent code paths.
      case self::CONNTYPE_SQLITE:
        // Resolve relative paths against APP_PATH so the same DB file is used
        // regardless of the process working directory (web server vs CLI).
        if ($name !== ':memory:' && !str_starts_with($name, '/') && defined('APP_PATH')) {
            $name = APP_PATH . DIRECTORY_SEPARATOR . $name;
        }
        $dsn = "sqlite:$name";
        if ($name === ':memory:') {
            $persistent = false;
        }
        break;

      default: throw new DbException("Database '$type' is unsupported");
    }

    $result = $this->_dsnConnect($dsn, $username, $password, $persistent, $extraParams);

    // Postgres requires a post-connect command to set the client encoding.
    if ($this->typeId === self::CONNTYPE_POSTGRES && $charset) {
      $safe = preg_replace('/[^a-zA-Z0-9_\-]/', '', $charset);
      $this->pdoInstance->exec("SET client_encoding TO '$safe'");
    }

    return $result;
  }

  /**
   *
   * @param mixed $dsn
   * @param mixed $username
   * @param mixed $password
   * @param mixed $persistent
   * @param mixed $extraParams
   * @return boolean
   * @throws DbException
   */
  protected function _dsnConnect($dsn, $username, $password, $persistent=true,$extraParams=[]) {
    $timerKey = 'connect' . $dsn;
    $hasTimer = class_exists('\TaphraTimer');
    if ($hasTimer) { \TaphraTimer::start($timerKey); }

    $options = array(\PDO::ATTR_PERSISTENT => $persistent);
    if ($this->typeId === self::CONNTYPE_MYSQL) {
      // Real server-side prepares: values never pass through pdo_mysql's
      // emulation scanner, which treats \ as an escape and so misreads
      // literals written for NO_BACKSLASH_ESCAPES. An explicit
      // 'option.ATTR_EMULATE_PREPARES' in the connection's extra overrides it.
      $options[\PDO::ATTR_EMULATE_PREPARES] = false;
    }

    //extra options
    if (!empty($extraParams)) {
      foreach($extraParams as $k=>$v) {
        if (stripos($k,"option.")===0) {
          $_o = strtoupper(substr($k,7));
          $o = constant("PDO::$_o");
          if ($o) {
            $options[$o] = $v;
          } else {
            throw new DbException("option: PDO::$_o unrecognized");
          }
        }
      }
    }

    $attempts = 0;
    $lastException = null;
    while ($attempts < $this->maxConnectRetries) {
        try {
            $this->pdoInstance = new \PDO($dsn, $username, $password, $options);
            $lastException = null;
            break;
        } catch (\Exception $e) {
            $lastException = $e;
            $attempts++;
            if ($attempts < $this->maxConnectRetries && $this->connectRetryDelayMs > 0) {
                usleep($this->connectRetryDelayMs * 1000);
            }
        }
    }
    if ($lastException !== null) {
        throw new DbException("Could not connect using: $dsn after {$this->maxConnectRetries} attempt(s): " . $lastException->getMessage());
    }
    $this->pdoInstance->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    if ($hasTimer) {
      \TaphraTimer::stop($timerKey);
      $this->connectionTime = \TaphraTimer::get($timerKey);
    }
    $this->emit('connect', ['connection' => $this]);
    return true;
  }

  /**
   *
   * @param <type> $st
   * @return <type>
   */
  public function executeStatement($st) {

    $success = true;

    $this->affectedRows = 0;
    //Prepare and execute if multiple rows
    if (isset($st["sqlWithParams"])) {
      $stObj = $this->statementPrepare($st["sqlWithParams"]);
      // Adapters set 'multi' => true when 'values' holds one value-list per row
      // (multi-row UPDATE). Otherwise 'values' is a single flat list — even when
      // its first element is an array (JSON value), which the old is_array()
      // sniff mistook for a row.
      $valRows = !empty($st['multi']) ? $st['values'] : [$st['values']];
      foreach ($valRows as $valRow) {
        $success = $success && $this->statementExecute($stObj, $valRow);
        if ($success) $this->affectedRows++;
      }
    } else {

      if (is_string($st))  {
        $st = ["sql"=> $st];
      }

      if (is_array($st["sql"])) {
        foreach ($st["sql"] as $sql) {
          $affectedRows = $this->pdoInstance->exec($sql);
          if ($affectedRows) {
            $this->affectedRows+=$affectedRows;
            $success = $success && true;
          } elseif ($affectedRows === false) {
            $err = $this->pdoInstance->errorInfo();
            if ($err[0] === '00000' || $err[0] === '01000') {
              $success = $success && true;
            } else {
              $success = false;
            }
          } else {
            $success = $success && true;
          }
        }
      } else {
        $this->affectedRows = $this->pdoInstance->exec($st["sql"]);
        if ($this->affectedRows) {
          return true;
        } else {
          $err = $this->pdoInstance->errorInfo();
          return  ($err[0] === '00000' || $err[0] === '01000') ? true: false;
        }
//        return $this->execute($st["sql"]);
      }
    }

    return $success;
  }

  /**
   * Execute a write statement that carries a RETURNING clause and fetch the rows.
   * Accepts the same ['sqlWithParams','values'(,'multi')] / ['sql'] shapes as executeStatement().
   *
   * @return array  Flat associative rows (no table-name prefixes)
   */
  public function executeReturning(array $st): array {
    $sql     = $st['sqlWithParams'] ?? $st['sql'];
    $values  = $st['values'] ?? [];
    $valRows = !empty($st['multi']) ? $values : [$values];
    $rows    = [];
    try {
      $this->pdoInstance->setAttribute(\PDO::ATTR_FETCH_TABLE_NAMES, 0);
      $stmt = $this->pdoInstance->prepare($sql);
      if ($stmt === false) {
        throw new DbException("Failed to prepare statement '$sql'");
      }
      foreach ($valRows as $valRow) {
        $this->bindValues($stmt, $valRow);
        $stmt->execute();
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) { $rows[] = $r; }
        $stmt->closeCursor();
      }
      $this->affectedRows  = count($rows);
      $this->lastStatement = $sql;
      if (class_exists('\Taphra\QueryLog')) {
        \Taphra\QueryLog::record($sql, 0);
      }
      return $rows;
    } catch (\PDOException $e) {
      throw new DbException("Failed to execute returning statement '$sql'. Reason: " . $e->getMessage());
    }
  }

  /**
   * Generates a SQL insert query based on the data provided.
   *
   * @param mixed $data  array or object
   * @param mixed $object
   * @param mixed $addendum any sql to append to the insert statement (useful for Mysql ON DUPLICATE for instance...)
   * @param mixed $links
   * @return mixed
   */
  public function insert($data, $object,$addendum='',$links=array()) {
    $queryObj = new SqlQuery($this);
    $queryObj->insert($object, $data, $addendum);
      return $this->executeStatement($queryObj->toString());
  }

  /**
   *
   * @param <type> $table
   * @param Mixed $data could be a simple array, or an object
   * @param <type> $criteria
   */
  public function update($criteria, $data, $object,$links=array()) {
    $queryObj = new SqlQuery($this);
    $queryObj->update($object, $data, $criteria);
    return $this->executeStatement($queryObj->toString());
  }

  /**
   *
   * @param <type> $table
   * @param <type> $criteria
   */
  public function delete($criteria,$object) {
    $queryObj = new SqlQuery($this);
    $queryObj->delete($object, $criteria);
    return $this->executeStatement($queryObj->toString());
  }

  /**
   *
   * @param string $sqlStatement
   * @param bool   $returnAll    false → one row, true (default) → all rows
   * @param bool   $withAliases  true → rows grouped by table name
   * @param array  $params       Values for '?' (or ':name') placeholders; non-empty → prepared statement
   * @return mixed
   * @throws DbException
   */
  public function query($sqlStatement, $returnAll = true, $withAliases = true, array $params = []) {
    if (!empty($params)) {
      // Bound parameters → prepared-statement path (typed via bindValues()).
      return $this->queryStatement(['sqlWithParams' => $sqlStatement, 'values' => $params], $returnAll, $withAliases);
    }
    $timerKey = 'sqlQuery' . $sqlStatement;
    $hasTimer = class_exists('\TaphraTimer');
    if ($hasTimer) { \TaphraTimer::start($timerKey); }

    if ($withAliases) {
      $this->pdoInstance->setAttribute(\PDO::ATTR_FETCH_TABLE_NAMES, 1);
    } else {
      $this->pdoInstance->setAttribute(\PDO::ATTR_FETCH_TABLE_NAMES, 0);
    }

    $this->emit('before_query', ['sql' => $sqlStatement, 'connection' => $this]);
    $statement = null;
    try {
      $statement = $this->pdoInstance->query($sqlStatement,\PDO::ATTR_CURSOR | \PDO::CURSOR_SCROLL);
      if ($hasTimer) {
        \TaphraTimer::stop($timerKey);
        $this->lastExecutionTime = \TaphraTimer::get($timerKey);
      }
      if (class_exists('\Taphra\QueryLog')) {
        \Taphra\QueryLog::record($sqlStatement, $this->lastExecutionTime * 1000);
      }
      $this->emit('after_query', ['sql' => $sqlStatement, 'time_ms' => $this->lastExecutionTime * 1000, 'connection' => $this]);
      if ($statement) {

        if ($returnAll) {
          $fetched = $statement->fetchAll(\PDO::FETCH_ASSOC);
        } else {
          $fetched = $statement->fetch(\PDO::FETCH_ASSOC);
        }

        $statement->closeCursor();

        if ($withAliases) {
          return $returnAll ? $this->_formatQueryResults($fetched,true) : $this->_formatQueryResults($fetched,false);
        } else {
          return $fetched;
        }
      }
      return false;
    } catch (\PDOException $e) {
      if ($statement) {
        $statement->closeCursor();
      }
      $this->emit('query_error', ['sql' => $sqlStatement, 'error' => $e->getMessage(), 'connection' => $this]);
      $err = $this->pdoInstance->errorInfo();
      throw new DbException("failed to execute sql query '$sqlStatement'. Reason:". $e->getMessage() ."- Details: " . $err[2]);
    }
  }

  /**
   * execute direct sql statement and returns nb. of affected rows
   *
   * @param <type> $sql
   * @return <type>
   */
  public function execute($sql, array $params = []) {
    $this->emit('before_execute', ['sql' => $sql, 'connection' => $this]);
    try {
      $timerKey = "sqlExecute:{$sql}";
      $hasTimer = class_exists('\TaphraTimer');
      if ($hasTimer) { \TaphraTimer::start($timerKey); }
      if (!empty($params)) {
        // Parameterized execute — use the prepared-statement path.
        $this->executeStatement([
          'sqlWithParams' => $sql,
          'values'        => $params,
        ]);
      } else {
        $this->executeStatement($sql);
      }
      if ($hasTimer) {
        \TaphraTimer::stop($timerKey);
        $this->lastExecutionTime = \TaphraTimer::get($timerKey);
      }
      $this->lastStatement = $sql;
      if (class_exists('\Taphra\QueryLog')) {
        \Taphra\QueryLog::record($sql, $this->lastExecutionTime * 1000);
      }
      $this->emit('after_execute', ['sql' => $sql, 'time_ms' => $this->lastExecutionTime * 1000, 'connection' => $this]);

      return $this->affectedRows;
    } catch (\PDOException $e) {
      throw new DbException("failed to execute sql statement '$sql'. Reason:" . $e->getMessage());
    }
  }

  /**
   *
   * @param mixed $conditions array or Criteria object
   * @param mixed $object
   * @param mixed $links
   */
  public function findCount($conditions,$object,$links=array()) {

    // $links is part of the connection interface; SQL connections do not use it.
    $queryObj = new SqlQuery($this);
    $queryObj->select("COUNT(*)","_count")->from($object)->where($conditions);

    $res = $queryObj->fetch(true, true);

    if (isset($res[0][0]['_count'])) {
      return $res[0][0]['_count'];
    } else {
      throw new DbException("findCount query failed: ".(string)$queryObj);
    }
  }

  /**
   * Execute a parameterized SELECT statement and return formatted results.
   *
   * Accepts the same ['sqlWithParams' => ..., 'values' => [...]] array produced
   * by getSelectStatement() in the adapters.
   *
   * @param array $st         ['sqlWithParams' => string, 'values' => array]
   * @param bool  $returnAll  true = fetchAll, false = fetch one row
   * @param bool  $withAliases
   * @return mixed
   */
  public function queryStatement(array $st, bool $returnAll = true, bool $withAliases = true)
  {
      $sql      = $st['sqlWithParams'] ?? $st['sql'] ?? '';
      $values   = $st['values'] ?? [];
      $timerKey = 'sqlQuery' . $sql;
      $hasTimer = class_exists('\TaphraTimer');

      if ($withAliases) {
          $this->pdoInstance->setAttribute(\PDO::ATTR_FETCH_TABLE_NAMES, 1);
      } else {
          $this->pdoInstance->setAttribute(\PDO::ATTR_FETCH_TABLE_NAMES, 0);
      }

      $this->emit('before_query', ['sql' => $sql, 'connection' => $this]);
      if ($hasTimer) { \TaphraTimer::start($timerKey); }
      try {
          $statement = $this->pdoInstance->prepare($sql);
          if ($statement === false) {
              throw new DbException("Failed to prepare statement '$sql'");
          }
          $this->bindValues($statement, $values);
          $statement->execute();
          if ($hasTimer) {
              \TaphraTimer::stop($timerKey);
              $this->lastExecutionTime = \TaphraTimer::get($timerKey);
          }
          if (class_exists('\Taphra\QueryLog')) {
              \Taphra\QueryLog::record($sql, $this->lastExecutionTime * 1000);
          }
          $this->emit('after_query', ['sql' => $sql, 'time_ms' => $this->lastExecutionTime * 1000, 'connection' => $this]);

          // FETCH_ASSOC: PDO's default FETCH_BOTH adds numeric keys to every row,
          // which then leak into DataStore active records and break update().
          $fetched = $returnAll ? $statement->fetchAll(\PDO::FETCH_ASSOC) : $statement->fetch(\PDO::FETCH_ASSOC);
          $statement->closeCursor();

          if ($withAliases) {
              return $returnAll
                  ? $this->_formatQueryResults($fetched, true)
                  : $this->_formatQueryResults($fetched, false);
          }
          return $fetched;
      } catch (\PDOException $e) {
          $this->emit('query_error', ['sql' => $sql, 'error' => $e->getMessage(), 'connection' => $this]);
          throw new DbException("Failed to execute prepared query '$sql'. Reason: " . $e->getMessage());
      }
  }

  /**
   * Select the rows of table $object that match $conditions (a Criteria, a
   * column => value array or a raw SQL string), with the values bound as
   * parameters. $limit 0 means no limit. $orderField (false: no ORDER BY) may
   * list several columns; each is checked and quoted. SQL connections do not
   * use $links.
   *
   * @return array  The rows, keyed by column name.
   * @throws DbException  When the query fails.
   */
  public function find($conditions,$object,$links=array(),$limit=0,$offset=0,$orderField=false,$order=false) {
    // $links is part of the connection interface; SQL connections do not use it.
    $queryObj = new SqlQuery($this);
    $queryObj->select("*")->from($object)->where($conditions)->limit($limit,$offset)->orderBy($orderField,$order);

    // Use fetch() which handles the parameterized path automatically.
    // withAliases=false: return flat row arrays keyed by column name only.
    return $queryObj->fetch(true, false);
  }

  /**
   *
   * @param <type> $sqlStatement
   */
  public function statementPrepare($sqlStatement) {
    try {
      // pdo_pgsql implements CURSOR_SCROLL by wrapping the SQL in
      // "DECLARE ... SCROLL CURSOR WITH HOLD FOR <sql>", which is only valid
      // for SELECT and breaks every INSERT/UPDATE/DELETE (and RETURNING).
      // pdo_sqlite does not support it and answers with the connection's
      // last error, so after one failed statement every later write failed.
      $options = ($this->typeId === self::CONNTYPE_POSTGRES || $this->typeId === self::CONNTYPE_SQLITE)
        ? []
        : [\PDO::ATTR_CURSOR => \PDO::CURSOR_SCROLL];
      $this->curStatementObj = $this->pdoInstance->prepare($sqlStatement, $options);
      // SQLite (and some other drivers) silently return false when CURSOR_SCROLL
      // is not supported — fall back to a plain prepare.
      if ($this->curStatementObj === false) {
        $this->curStatementObj = $this->pdoInstance->prepare($sqlStatement);
      }
      return $this->curStatementObj;
    } catch (\PDOException $e) {
      throw new DbException("Failed to prepare statement '$sqlStatement'. Reason:" . $e->getMessage());
    }
  }

  /**
   *
   * @param <type> $statement
   * @param <type> $params
   *
   */
  public function statementExecute($statement = false, $params = array()) {
    $statement = $statement ? $statement : $this->curStatementObj;
    if (!$statement) {
      throw new DbException("No active PDO statement. A valid PDO Statement needs to be explicitely provided");
    }

    try {
      $timerKey  = "sqlStatementExecute:{$statement->queryString}";
      $hasTimer  = class_exists('\TaphraTimer');
      $startTime = microtime(true);
      if ($hasTimer) { \TaphraTimer::start($timerKey); }
      $this->bindValues($statement, $params);
      $ret = $statement->execute();
      if ($hasTimer) {
        \TaphraTimer::stop($timerKey);
        $this->lastExecutionTime = \TaphraTimer::get($timerKey);
      } else {
        $this->lastExecutionTime = microtime(true) - $startTime;
      }
      $this->lastStatement = $statement->queryString;
      $this->affectedRows = $statement->rowCount();
      if (class_exists('\Taphra\QueryLog')) {
        \Taphra\QueryLog::record($statement->queryString, $this->lastExecutionTime * 1000);
      }
      return $ret;
    } catch (\PDOException $e) {
      throw new DbException("Failed to execute statement. Reason:" . $e->getMessage());
    }
  }

  /**
   * Bind every value with an explicit PDO type. Positional keys bind 1-based;
   * string keys (':name') bind by name. Needed because execute(array) binds
   * everything as a string, which turns PHP false into '' (rejected by Postgres
   * booleans) and leaves arrays unencoded.
   */
  public function bindValues(\PDOStatement $st, array $values): void {
    $pos = 1;
    foreach ($values as $k => $v) {
      [$val, $type] = $this->pdoBinding($v);
      $st->bindValue(is_int($k) ? $pos : $k, $val, $type);
      $pos++;
    }
  }

  /**
   * Resolve the value and PDO::PARAM_* type a PHP value is bound with.
   * Booleans are native on Postgres and 1/0 integers elsewhere; arrays become
   * JSON text (json/jsonb columns); DateTime becomes 'Y-m-d H:i:s'.
   *
   * @return array{0: mixed, 1: int}  [value to bind, PDO::PARAM_* constant]
   */
  public function pdoBinding(mixed $v): array {
    if ($v === null) {
      return [null, \PDO::PARAM_NULL];
    }
    if (is_bool($v)) {
      return $this->typeId === self::CONNTYPE_POSTGRES ? [$v, \PDO::PARAM_BOOL] : [(int) $v, \PDO::PARAM_INT];
    }
    if (is_int($v)) {
      return [$v, \PDO::PARAM_INT];
    }
    if (is_array($v)) {
      return [json_encode($v), \PDO::PARAM_STR];
    }
    if ($v instanceof \DateTimeInterface) {
      return [$v->format('Y-m-d H:i:s'), \PDO::PARAM_STR];
    }
    if (is_object($v)) {
      return [(string) $v, \PDO::PARAM_STR];
    }
    return [$v, \PDO::PARAM_STR];
  }

  /**
   * Returns the last auto-generated row ID from the underlying PDO driver.
   *
   * For composite PKs this only covers the auto-increment column (if any);
   * explicitly-provided PK values are read from the INSERT data by DataStore::insert().
   *
   * @param string $objName sequence name (required by some drivers, e.g. Postgres)
   * @return string
   */
  public function lastInsertId($objName = NULL) {
    try {
      return $this->pdoInstance->lastInsertId($objName);
    } catch (\PDOException $e) {
      throw new DbException("Failed to return last insert id. Reason:" . $e->getMessage());
    }
  }

  /**
   *
   * @return mixed
   */
  public function affectedRows() {
    return $this->affectedRows;
  }

  /**
   *
   * @return mixed
   * @throws DbException
   */
  public function beginTransaction() {
    try {
      return $this->pdoInstance->beginTransaction();
    } catch (\PDOException $e) {
      throw new DbException("Failed to begin transaction. Reason:" . $e->getMessage());
    }
  }

  /**
   *
   * @return mixed
   * @throws DbException
   */
  public function commit() {
    try {
      return $this->pdoInstance->commit();
    } catch (\PDOException $e) {
      throw new DbException("Failed to commit transaction. Reason:" . $e->getMessage());
    }
  }

  /**
   *
   */
  public function rollback() {
    try {
      return $this->pdoInstance->rollBack();
    } catch (\PDOException $e) {
      throw new DbException("Failed to rollback transaction. Reason:" . $e->getMessage());
    }
  }

  /**
   *
   * @return mixed
   */
  public function getStatementObj() {
    return $this->curStatementObj;
  }

  /**
   * Returns the last successfully executed statement
   *
   * @return <type>
   */
  public function getLastStatement() {
    return $this->lastStatement;
  }

  /**
   *
   * @param mixed $table
   * @return Mixed Array in the format Field=>("Type"=>str,"isPrimary"=>bool,"Default"=>str,"isNull"=>bool) or false;
   * @throws DbException
   */
  public function getSchema($table) {

    $typeId = DatabaseConnection::getDatabaseTypeId($this->type);

    switch ($typeId) {
      case self::CONNTYPE_MYSQL: $sql = "DESCRIBE `" . str_replace('`', '', $table) . "`";
        break;

      case self::CONNTYPE_POSTGRES:
        $rows = $this->queryStatement(['sqlWithParams' => self::PG_SCHEMA_SQL, 'values' => [$table]], true, false);
        if (!$rows) {
          throw new DbException("Database Error", "sqlGetSchema(..) could not retrieve field list for $table");
        }
        return $this->mapPostgresSchemaRows($rows);

      case self::CONNTYPE_SQLITE:
        // PRAGMA table_xinfo() (SQLite 3.26+) returns: cid, name, type, notnull, dflt_value, pk, hidden
        // hidden: 0 = normal, 1 = hidden (virtual tables), 2 = generated VIRTUAL, 3 = generated STORED
        $safe = str_replace("'", '', $table);
        $sql  = "PRAGMA table_xinfo('{$safe}')";
        break;

      case self::CONNTYPE_ORACLE:
      case self::CONNTYPE_DB2:
      case self::CONNTYPE_INFORMIX:
      case self::CONNTYPE_MSSQL:
      default: throw new DbException("Database Error", "sqlGetSchema(..) is not yet implemented for '{$this->type}'");
    }

    $schema = array();

    $fields = $this->query($sql, true, false);

    if ($fields) {
      if ($typeId === self::CONNTYPE_SQLITE) {
        // Map PRAGMA column names to the standard schema format
        foreach ($fields as $f) {
          $schema[$f['name']] = array(
              'type'      => $f['type'],
              'isPrimary' => (int) $f['pk'] > 0,   // 1-based position in the key: 1, 2, ... for a composite key
              'Default'   => $f['dflt_value'],
              'isNull'    => (int) $f['notnull'] === 0,
              'isGenerated' => in_array((int) ($f['hidden'] ?? 0), [2, 3], true),
          );
        }
      } else {
        foreach ($fields as $f) {
          $schema[$f['Field']] = array(
              'type'      => $f['Type'],
              'isPrimary' => $f['Key'] === 'PRI' || $f['Key'] === 't',
              'Default'   => $f['Default'],
              'isNull'    => isset($f['Null']) && $f['Null'],
              'isGenerated' => self::isMysqlGeneratedExtra((string) ($f['Extra'] ?? '')),
          );
        }
      }
      return $schema;
    }

    throw new DbException("Database Error", "sqlGetSchema(..) could not retrieve field list for $table");
  }

  /**
   * Map rows produced by PG_SCHEMA_SQL to Taphra's schema shape.
   * Public and side-effect free so it can be unit-tested without a server.
   *
   * @param  array $rows  Rows with keys field, type, is_null, default_value, is_primary, is_generated
   * @return array        Field => ['type','isPrimary','Default','isNull','isGenerated']
   */
  public function mapPostgresSchemaRows(array $rows): array {
    $schema = [];
    foreach ($rows as $f) {
      $schema[$f['field']] = [
        'type'        => $f['type'],
        'isPrimary'   => self::pgBool($f['is_primary']),
        'Default'     => $f['default_value'],
        'isNull'      => self::pgBool($f['is_null']),
        'isGenerated' => self::pgBool($f['is_generated']),
      ];
    }
    return $schema;
  }

  /**
   * Whether a MySQL DESCRIBE "Extra" value denotes a real generated column
   * ("STORED GENERATED" / "VIRTUAL GENERATED"). MySQL 8.0.13+ also reports
   * "DEFAULT_GENERATED" for expression defaults such as DEFAULT CURRENT_TIMESTAMP
   * or DEFAULT (uuid()); those columns accept explicit values and must NOT be
   * stripped from writes.
   */
  public static function isMysqlGeneratedExtra(string $extra): bool {
    return (bool) preg_match('/\b(STORED|VIRTUAL)\s+GENERATED\b/i', $extra);
  }

  /** pdo_pgsql returns native bools; other paths may hand back 't'/'f' strings. */
  private static function pgBool(mixed $v): bool {
    return $v === true || $v === 't' || $v === 'true' || $v === 1 || $v === '1';
  }

  /**
   *
   * @param mixed $database
   * @return mixed
   */
  public function selectDB($database) {
    $this->connect($this->type, $this->host, $this->port, $database,$this->charset , $this->username, $this->password, $this->type);
    return $this;
  }

  /** The PDO handle (null after close()). */
  function getRawConnection() {
    return $this->pdoInstance;
  }


  /**
   *
   * @param mixed $data
   */
  function _formatQueryResults($data,$multipleRows=null) {

    $ret = array();

    if (empty($data)) return $data;

    if (!isset($data[0])) {
      $data = array($data);
    }

    foreach($data as $i=>$d)  {
      $ret[$i] = array();

      foreach($d as $k=>$v) {
        $parts = explode(".",$k);

        //for queries like count(), PDO wouldn't return
        //an alias with table name.
        if (count($parts) === 1) {
          $table = 0;
          $field = $parts[0];
        } else {
          [$table, $field] = $parts;
          if (!$table) {
            $table = 0;
          }
        }

        if (!isset($ret[$i][$table])) {
          $ret[$i][$table] = array();
        }

        $ret[$i][$table][$field] = $v;
      }

    }

    return $multipleRows===null ? $ret : ($multipleRows ? $ret : (count($ret)==1 ? $ret[0] : $ret) ) ;
  }

  /**
   * Execute a multi-row INSERT for $rows into $table, optionally skipping
   * duplicate-key / constraint conflicts.
   *
   * Driver-specific conflict skipping:
   *   MySQL   → INSERT IGNORE INTO …
   *   SQLite  → INSERT OR IGNORE INTO …
   *   Postgres → … ON CONFLICT DO NOTHING
   *   MSSQL   → regular INSERT (conflict skipping not supported without a target)
   *
   * @param  array  $rows           Array of associative row arrays (all must share the same columns).
   * @param  string $table          Table name.
   * @param  bool   $skipConflicts  When true, conflicting rows are silently skipped.
   * @return int                    Number of rows accepted by the statement (driver-reported affected rows).
   */
  public function insertBatch(array $rows, string $table, bool $skipConflicts = false): int
  {
      if (empty($rows)) {
          return 0;
      }

      $addendum = '';
      if ($skipConflicts && $this->typeId === self::CONNTYPE_POSTGRES) {
          $addendum = 'ON CONFLICT DO NOTHING';
      }

      $queryObj = new SqlQuery($this);
      $queryObj->insert($table, $rows, $addendum);
      $stmt = $queryObj->toString();

      // MySQL and SQLite require the IGNORE / OR IGNORE keyword inside the INSERT verb.
      // We rewrite the generated SQL string after building it so the adapter quoting
      // and parameterised value list remain intact.
      if ($skipConflicts && is_array($stmt) && isset($stmt['sqlWithParams'])) {
          if ($this->typeId === self::CONNTYPE_MYSQL) {
              $stmt['sqlWithParams'] = preg_replace('/^INSERT INTO/', 'INSERT IGNORE INTO', $stmt['sqlWithParams'], 1);
          } elseif ($this->typeId === self::CONNTYPE_SQLITE) {
              $stmt['sqlWithParams'] = preg_replace('/^INSERT INTO/', 'INSERT OR IGNORE INTO', $stmt['sqlWithParams'], 1);
          }
      }

      // Execute the prepared statement directly so we get the exact rowCount()
      // without executeStatement()'s per-row affectedRows++ double-count.
      try {
          $stObj = $this->pdoInstance->prepare($stmt['sqlWithParams']);
          if ($stObj === false) {
              return 0;
          }
          $this->bindValues($stObj, $stmt['values']);
          $stObj->execute();
          $count = (int) $stObj->rowCount();
          $stObj->closeCursor();
          $this->affectedRows = $count;
          if (class_exists('\Taphra\QueryLog')) {
              \Taphra\QueryLog::record($stmt['sqlWithParams'], 0);
          }
          return $count;
      } catch (\PDOException $e) {
          throw new DbException('insertBatch failed: ' . $e->getMessage());
      }
  }

  /**
   * Upsert multiple rows into $table in a single parameterized statement
   * (MySQL/PG/SQLite) or as individual MERGE statements (MSSQL).
   *
   * Driver behaviour:
   *   MySQL   → INSERT … ON DUPLICATE KEY UPDATE (all unique/PK indexes trigger it)
   *   PG      → INSERT … ON CONFLICT (cols) DO UPDATE SET col = EXCLUDED.col
   *   SQLite  → same as PG
   *   MSSQL   → individual MERGE statements per row (USING SELECT is single-row only)
   *
   * Return value note: MySQL counts 1 for an insert and 2 for an update
   * (rowCount() semantics), so the total may exceed the number of input rows
   * when rows are updated rather than inserted.
   *
   * @param  array    $rows             Array of associative row arrays (same columns).
   * @param  string   $table            Table name.
   * @param  string[] $conflictColumns  Columns that identify uniqueness (PK or unique index).
   * @param  string[]|null $updateColumns  Columns to overwrite on conflict (default: all non-conflict columns).
   * @param  string|null   $conflictWhere  Partial unique index predicate (PG/SQLite: ON CONFLICT (cols) WHERE ...).
   * @return int                        Driver-reported affected-row count.
   */
  public function upsertBatch(array $rows, string $table, array $conflictColumns, ?array $updateColumns = null, ?string $conflictWhere = null): int
  {
      if (empty($rows)) {
          return 0;
      }

      // Resolve updateColumns from the first row so SqlQuery::upsert() gets
      // an explicit list even for multi-row arrays (array_keys($rows) = [0,1,…]).
      if ($updateColumns === null) {
          $updateColumns = array_values(array_diff(array_keys($rows[0]), $conflictColumns));
      }

      // MSSQL MERGE is single-row — execute one statement per row.
      if ($this->typeId === self::CONNTYPE_MSSQL) {
          $affected = 0;
          foreach ($rows as $row) {
              $queryObj = new SqlQuery($this);
              $queryObj->upsert($table, $row, $conflictColumns, $updateColumns);
              if ($conflictWhere !== null) { $queryObj->onConflictWhere($conflictWhere); }
              $stmt = $queryObj->toString();
              try {
                  $stObj = $this->pdoInstance->prepare($stmt['sqlWithParams']);
                  if ($stObj === false) {
                      continue;
                  }
                  $this->bindValues($stObj, $stmt['values']);
                  $stObj->execute();
                  $affected += (int) $stObj->rowCount();
                  $stObj->closeCursor();
              } catch (\PDOException $e) {
                  throw new DbException('upsertBatch failed: ' . $e->getMessage());
              }
          }
          $this->affectedRows = $affected;
          return $affected;
      }

      // MySQL / PG / SQLite — one multi-row parameterized statement per chunk.
      $queryObj = new SqlQuery($this);
      $queryObj->upsert($table, $rows, $conflictColumns, $updateColumns);
      if ($conflictWhere !== null) { $queryObj->onConflictWhere($conflictWhere); }
      $stmt = $queryObj->toString();

      try {
          $stObj = $this->pdoInstance->prepare($stmt['sqlWithParams']);
          if ($stObj === false) {
              return 0;
          }
          $this->bindValues($stObj, $stmt['values']);
          $stObj->execute();
          $count = (int) $stObj->rowCount();
          $stObj->closeCursor();
          $this->affectedRows = $count;
          if (class_exists('\Taphra\QueryLog')) {
              \Taphra\QueryLog::record($stmt['sqlWithParams'], 0);
          }
          return $count;
      } catch (\PDOException $e) {
          throw new DbException('upsertBatch failed: ' . $e->getMessage());
      }
  }

  /**
   * Drop the PDO handle, which closes the connection once nothing else holds
   * it. A persistent connection stays open in PDO's pool.
   */
  public function close() {
    $this->pdoInstance = null;
  }

  /**
   * Take a named lock, waiting up to $waitInSeconds for it (0: try once).
   *
   * - MySQL and MariaDB: GET_LOCK(), whole seconds of waiting.
   * - PostgreSQL: a session advisory lock, pg_try_advisory_lock() on
   *   advisoryLockKey($lockName), tried again until the wait is over.
   * - SQLite: a row in the LOCK_TABLE table (created on first use), inserted
   *   unless another connection holds the name. The row expires after
   *   $ttlSeconds, so a holder that crashed does not block the name for ever;
   *   keep the TTL longer than the work the lock protects.
   *
   * MySQL and PostgreSQL free the lock when the connection closes. The holder
   * can take a lock it already holds again; on SQLite that renews the expiry.
   *
   * @param string    $lockName
   * @param int|float $waitInSeconds  How long to wait for a held lock.
   * @param int       $ttlSeconds     SQLite only: how long the lock stays valid.
   * @return bool     true when this connection now holds the lock.
   * @throws DbException On a driver without named locks (only the four above have them).
   */
  public function getLock($lockName, $waitInSeconds = 0, int $ttlSeconds = 3600): bool {
    $lockName = (string) $lockName;
    $wait     = max(0.0, (float) $waitInSeconds);

    switch ($this->typeId) {
      case self::CONNTYPE_MYSQL:
        $st = $this->pdoInstance->prepare("SELECT GET_LOCK(?, ?) AS R");
        $st->execute([$lockName, (int) $wait]);
        return (int) $st->fetchColumn() === 1;

      case self::CONNTYPE_POSTGRES:
        $key = self::advisoryLockKey($lockName);
        return $this->retryLock($wait, function () use ($key) {
          $st = $this->pdoInstance->prepare(self::PG_TRY_LOCK_SQL);
          $st->execute([$key]);
          return self::pgBool($st->fetchColumn());
        });

      case self::CONNTYPE_SQLITE:
        if ($ttlSeconds < 1) {
          throw new DbException("Lock TTL must be at least 1 second, got $ttlSeconds.");
        }
        $this->ensureLockTable();
        return $this->retryLock($wait, function () use ($lockName, $ttlSeconds) {
          $now = time();
          $st  = $this->pdoInstance->prepare(self::SQLITE_TRY_LOCK_SQL);
          $st->execute([$lockName, $this->lockOwner(), $now + $ttlSeconds, $now]);
          return $st->rowCount() === 1;
        });
    }

    throw $this->namedLocksUnsupported();
  }

  /**
   * Release a lock taken with getLock().
   *
   * @param string $lockName
   * @return bool true when this connection held the lock and has released it.
   * @throws DbException On a driver without named locks.
   */
  public function releaseLock($lockName): bool {
    $lockName = (string) $lockName;

    switch ($this->typeId) {
      case self::CONNTYPE_MYSQL:
        $st = $this->pdoInstance->prepare("SELECT RELEASE_LOCK(?) AS R");
        $st->execute([$lockName]);
        return (int) $st->fetchColumn() === 1;

      case self::CONNTYPE_POSTGRES:
        $st = $this->pdoInstance->prepare(self::PG_UNLOCK_SQL);
        $st->execute([self::advisoryLockKey($lockName)]);
        return self::pgBool($st->fetchColumn());

      case self::CONNTYPE_SQLITE:
        $this->ensureLockTable();
        $st = $this->pdoInstance->prepare(self::SQLITE_UNLOCK_SQL);
        $st->execute([$lockName, $this->lockOwner()]);
        return $st->rowCount() === 1;
    }

    throw $this->namedLocksUnsupported();
  }

  /**
   * The PostgreSQL advisory lock key for a lock name: the first 8 bytes of
   * the name's SHA-256 hash, read as a signed big-endian 64-bit integer. It
   * is the same in every process and PHP version, so all connections agree.
   */
  public static function advisoryLockKey(string $lockName): int {
    return unpack('J', substr(hash('sha256', $lockName, true), 0, 8))[1];
  }

  /** Call $try until it returns true or $wait seconds have passed (one try when $wait is 0). */
  private function retryLock(float $wait, callable $try): bool {
    $deadline = microtime(true) + $wait;
    while (!$try()) {
      $left = $deadline - microtime(true);
      if ($left <= 0) {
        return false;
      }
      usleep((int) ceil(min(self::LOCK_RETRY_SECONDS, $left) * 1000000));
    }
    return true;
  }

  /** Create the SQLite lock table if needed, once per connection object. */
  private function ensureLockTable(): void {
    if (!$this->lockTableReady) {
      $this->pdoInstance->exec(self::SQLITE_LOCK_TABLE_SQL);
      $this->lockTableReady = true;
    }
  }

  /** A random token that marks the SQLite lock rows this connection holds. */
  private function lockOwner(): string {
    return $this->lockOwner ??= bin2hex(random_bytes(16));
  }

  /** The error getLock() and releaseLock() throw on drivers without named locks. */
  private function namedLocksUnsupported(): DbException {
    return new DbException(
      "Named locks are not supported on '{$this->type}' connections. "
      . "Use MySQL, MariaDB, PostgreSQL or SQLite, or a file lock."
    );
  }

}
