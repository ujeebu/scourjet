<?php
namespace Taphra;

use Taphra\Database\SqlAdapter;
use Taphra\Database\MysqlAdapter;
use Taphra\Db\DbException;

/*

Taphra (http://www.taphra.com)

*/

class SqlDatabaseConnection extends DatabaseConnection {

  protected $pdoInstance = null;
  protected $curStatementObj = null;
  protected $affectedRows = 0;
//  protected $sqlAdapter = null;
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
   * SQLite uses doubled single-quotes for escaping ('o''neil'), not MySQL-style
   * backslash escaping ('o\'neil'). Override escapeValue() for SQLite connections.
   *
   * @param mixed $value
   * @return mixed
   */
  public function escapeValue($value)
  {
      if ($this->getTypeId() !== self::CONNTYPE_SQLITE) {
          return parent::escapeValue($value);
      }
      if (is_array($value)) {
          return array_map([$this, 'escapeValue'], $value);
      }
      if (!empty($value) && is_string($value)) {
          return str_replace("'", "''", $value);
      }
      return $value;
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
      if (!isset($this->typeCastMaps[$table]) || !$this->sqlAdapter) {
          return $row;
      }
      $caster = $this->sqlAdapter->getTypeCaster();
      if (!$caster) {
          $caster = new TypeCaster();
          $this->sqlAdapter->setTypeCaster($caster);
      }
      return $caster->castRow($row, $this->typeCastMaps[$table]);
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

    $extra = "";
    if (!empty($extraParams)) {
      foreach($extraParams as $k=>$v) {
        if (stripos($k,"param.")===0) {
          $extra[] = substr($k,6)."=$v";
        }
      }
      if (!empty($extra)) {
        $extra = ";".implode(";",$extra);
      }
    }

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
      $valRows = !is_array($st["values"][0]) ? array($st["values"]) : $st["values"];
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
   * Generates a SQL insert query based on the data provided.
   *
   * @param mixed $data  array or object
   * @param mixed $object
   * @param mixed $addendum any sql to append to the insert statement (useful for Mysql ON DUPLICATE for instance...)
   * @param mixed $links
   * @return mixed
   */
  public function insert($data, $object,$addendum='',$links=array()) {
    //Don't remember why I have this
//    $data = $this->_prepareData($data);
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
    //Don't remember why I have this
//    $data = $this->_prepareData($data);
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
   * @param bool $returnAll false if you want to return one or true (default) for all
   * @return boolean
   * @throws DbException
   */
  public function query($sqlStatement, $returnAll = true, $withAliases=true) {
    $timerKey = 'sqlQuery' . $sqlStatement;
    $hasTimer = class_exists('\TaphraTimer');
    if ($hasTimer) { \TaphraTimer::start($timerKey); }

    if ($withAliases) {
      $this->pdoInstance->setAttribute(\PDO::ATTR_FETCH_TABLE_NAMES, 1);
    } else {
      $this->pdoInstance->setAttribute(\PDO::ATTR_FETCH_TABLE_NAMES, 0);
    }

    $this->emit('before_query', ['sql' => $sqlStatement, 'connection' => $this]);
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
      //$this->sqlPdoInstance->setFetchMode(\PDO::FETCH_ASSOC);
//      $this->log($sqlStatement);
      if ($statement) {

        if ($returnAll) {
          $fetched = $statement->fetchAll();
        } else {
          $fetched = $statement->fetch();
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
          'values'        => [$params],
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

    //TODO: incorporate links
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
   *
   * @param mixed $conditions String, Array of Strings/Criteria or Criteria
   * @param mixed $object
   * @param mixed $links
   * @param mixed $limit
   * @param mixed $offset
   * @param mixed $sort
   */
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
          $statement->execute($values);
          if ($hasTimer) {
              \TaphraTimer::stop($timerKey);
              $this->lastExecutionTime = \TaphraTimer::get($timerKey);
          }
          if (class_exists('\Taphra\QueryLog')) {
              \Taphra\QueryLog::record($sql, $this->lastExecutionTime * 1000);
          }
          $this->emit('after_query', ['sql' => $sql, 'time_ms' => $this->lastExecutionTime * 1000, 'connection' => $this]);

          $fetched = $returnAll ? $statement->fetchAll() : $statement->fetch();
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

  public function find($conditions,$object,$links=array(),$limit=0,$offset=0,$orderField=false,$order=false) {
    $queryObj = new SqlQuery($this);

    //TODO: incorporate links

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
      $this->curStatementObj = $this->pdoInstance->prepare($sqlStatement, array(\PDO::ATTR_CURSOR => \PDO::CURSOR_SCROLL));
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
      $ret = $statement->execute($params);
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
   * Returns an array of formatted data ready to
   * be inserted in a sql statement according to the format:
   * tableName.column
   *
   * @param <type> $data
   */
  protected function _prepareData($data) {
    $ret = new \stdClass();
    $ret->columns = $ret->values = array();

    if (is_array($data)) {
      $objectArray = $multipleRows = $associative = false;
      //what type of array format are we dealing with?
      if (isset($data[0]))
        if (is_array($data[0])) {
          $multipleRows = true;
          $associative = !isset($data[0][0]);
        } elseif (is_object($data[0])) {
          $objectArray = true;
        }else
          $associative = true;

      //extract values
      if ($associative) {
        if ($multipleRows) {
          $colVal = each($data[0]);
          if (is_array($colVal[1])) {
            //associative, multiple rows WITH table name
            foreach ($data as $tableName => $colsAndValues) {
              $tableLessColumns = array_keys($colsAndValues);
              foreach ($tableLessColumns as $tlCol) {
                $ret->columns[] = "$tableName.$tlCol";
              }
              foreach ($colsAndValues as $col => $val) {
                $ret->values[] = array("$tableName.$col" => $val);
              }
            }
          } else {
            //Associative, multiple rows withOUT table name
            $ret->columns = array_keys($data[0]);
            $ret->values = $data;
          }
        } else {
          //Associative, one row only
          $ret->columns = array_keys($data);
          $ret->values = $data;
        }
      } else {
        //array of objects
        //@IMPORTANT: Objects in array are expected to belong to the same table
        if ($objectArray) {
          $dataToArray = array();
          foreach ($objectArray as $obj) {
            $dataToArray[] = $this->_objectToArray($obj);
          }
          return $this->_prepareData($dataToArray);
        }
        //simple non associative
        $ret->columns = false;
        $ret->values = $data;
      }
    } elseif (is_object($data)) {
      return $this->_prepareData($this->_objectToArray($data));
    } else {
      throw new DbException("_sqlPrepareData expects an array or a generic object");
    }

    return $ret;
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

      case self::CONNTYPE_POSTGRES: $sql = "SELECT
                                                a.attnum,
                                                a.attname AS Field,
                                                t.typname AS Type,
                                                format_type(a.atttypid, a.atttypmod) AS complete_type,
                                                a.attnotnull AS Null,
                                                (SELECT 't'
                                                  FROM pg_index
                                                  WHERE c.oid = pg_index.indrelid
                                                  AND a.attnum = ANY (pg_index.indkey)
                                                  AND pg_index.indisprimary = 't'
                                                ) AS Key,
                                                (SELECT pg_attrdef.adsrc
                                                  FROM pg_attrdef
                                                  WHERE c.oid = pg_attrdef.adrelid
                                                  AND pg_attrdef.adnum=a.attnum
                                                ) AS Default
                                            FROM pg_attribute a, pg_class c, pg_type t
                                            WHERE c.relname = $table
                                                  AND a.attnum > 0
                                                  AND a.attrelid = c.oid
                                                  AND a.atttypid = t.oid
                                            ORDER BY a.attnum";
        break;

      case self::CONNTYPE_SQLITE:
        // PRAGMA table_info() returns: cid, name, type, notnull, dflt_value, pk
        $safe = str_replace("'", '', $table);
        $sql  = "PRAGMA table_info('{$safe}')";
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
              'isPrimary' => (int) $f['pk'] === 1,
              'Default'   => $f['dflt_value'],
              'isNull'    => (int) $f['notnull'] === 0,
          );
        }
      } else {
        foreach ($fields as $f) {
          $schema[$f['Field']] = array(
              'type'      => $f['Type'],
              'isPrimary' => $f['Key'] === 'PRI' || $f['Key'] === 't',
              'Default'   => $f['Default'],
              'isNull'    => isset($f['Null']) && $f['Null'],
          );
        }
      }
      return $schema;
    }

    throw new DbException("Database Error", "sqlGetSchema(..) could not retrieve field list for $table");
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
          $stObj->execute($stmt['values']);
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
   * @return int                        Driver-reported affected-row count.
   */
  public function upsertBatch(array $rows, string $table, array $conflictColumns, ?array $updateColumns = null): int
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
              $stmt = $queryObj->toString();
              try {
                  $stObj = $this->pdoInstance->prepare($stmt['sqlWithParams']);
                  if ($stObj === false) {
                      continue;
                  }
                  $stObj->execute($stmt['values']);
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
      $stmt = $queryObj->toString();

      try {
          $stObj = $this->pdoInstance->prepare($stmt['sqlWithParams']);
          if ($stObj === false) {
              return 0;
          }
          $stObj->execute($stmt['values']);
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

  public function close() {
    $this->pdoInstance = null;
  }

  /**
   *
   * @param mixed $lockName
   * @param mixed $waitInSeconds
   * @return boolean
   */
  public function getLock($lockName,$waitInSeconds=0) {
    if ($this->typeId==self::CONNTYPE_MYSQL) {
      $st = $this->pdoInstance->prepare("SELECT GET_LOCK(?, ?) AS R");
      $st->execute([$lockName, (int)$waitInSeconds]);
      $r = $st->fetch(\PDO::FETCH_ASSOC);
      return !empty($r) ? $r['R'] : false;
    }

    return false;
  }

  /**
   *
   * @param mixed $lockName
   * @return boolean
   */
  public function releaseLock($lockName) {
    if ($this->typeId==self::CONNTYPE_MYSQL) {
      $st = $this->pdoInstance->prepare("SELECT RELEASE_LOCK(?) AS R");
      $st->execute([$lockName]);
      $r = $st->fetch(\PDO::FETCH_ASSOC);
      return !empty($r) ? $r['R'] : false;
    }

    return false;
  }

}
