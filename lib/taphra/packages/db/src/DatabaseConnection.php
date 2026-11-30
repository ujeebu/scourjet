<?php
namespace Taphra;

use Taphra\Db\DbException;
use Taphra\CriteriaGroup;

/*

Taphra (https://github.com/taphra/taphra)

*/

abstract class DatabaseConnection extends DbObject {

  protected $type = null;
  protected $typeId = null;
  protected $name = null;
  protected $host = null;
  protected $port = null;
  protected $username = null;
  protected $password = null;
  protected $driver = null;
  protected $persistent = null;
  protected $extraParams = null;
  protected $charset = null;

  protected $lastExecutionTime = 0;
  protected $connectionTime = 0;

  /** @var array<string, callable[]> */
  protected $listeners = [];

  /**
   * Register a listener for a connection-level event.
   * @param string   $event   One of: connect, before_query, after_query, before_execute, after_execute, query_error
   * @param callable $handler fn(array $payload): void
   * @return $this
   */
  public function on($event, callable $handler)
  {
      $this->listeners[$event][] = $handler;
      return $this;
  }

  /**
   * Fire all listeners for an event.
   * @param string $event
   * @param array  $payload
   */
  protected function emit($event, array $payload = [])
  {
      foreach ($this->listeners[$event] ?? [] as $handler) {
          $handler($payload);
      }
  }

  const CONNTYPE_UNKNOWN    = 0;
  const CONNTYPE_MYSQL      = 1;
  const CONNTYPE_POSTGRES   = 2;
  const CONNTYPE_ORACLE     = 3;
  const CONNTYPE_MSSQL      = 4;
  const CONNTYPE_SQLITE     = 5;
  const CONNTYPE_INFORMIX   = 6;
  const CONNTYPE_DB2        = 7;
  const CONNTYPE_MONGODB    = 8;
  // CONNTYPE_COUCHDB (9), CONNTYPE_TTYRANT (10), CONNTYPE_CASSANDRA (11) removed — no implementations existed
  const CONNTYPE_REDIS      = 12;

  const ARCHETYPE_UNKNOWN    = 0;
  const ARCHETYPE_RELATIONAL = 1; //Relational Databases
  const ARCHETYPE_DOCUMENT   = 2; //Document DBs
  const ARCHETYPE_KEYVAL     = 3; //Key value pairs Databases

  /**
   * Optional callable that resolves a named DB config to an array.
   * Signature: function(string $name): array
   * When null, load() falls back to Config::get().
   *
   * @var callable|null
   */
  static private $configResolver = null;

  /**
   * Provide a custom config resolver so DatabaseConnection can be used
   * without a dependency on the framework Config class.
   *
   * @param callable $fn  fn(string $name): array
   */
  static public function setConfigResolver(callable $fn)
  {
      self::$configResolver = $fn;
  }

  static public $TYPES_STRINGS =  array(
                                self::CONNTYPE_DB2=>"db2",
                                self::CONNTYPE_INFORMIX=>"informix",
                                self::CONNTYPE_MSSQL=>"mssql",
                                self::CONNTYPE_MYSQL=>"mysql",
                                self::CONNTYPE_ORACLE=>"oracle",
                                self::CONNTYPE_POSTGRES=>"postgres",
                                self::CONNTYPE_SQLITE=>"sqlite",
                                self::CONNTYPE_MONGODB=>"mongodb",
                                self::CONNTYPE_REDIS=>"redis"
                               );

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
   */
  function __construct($type='',$host=false,$port=false,$name='',$charset='utf8',$username='',$password='',$driver="", $persistent=true,$extraParams=[]) {

    $this->type = $type;
    $this->name = $name;
    $this->charset = $charset;
    $this->host = $host;
    $this->port = $port;
    $this->username = $username;
    $this->password = $password;
    $this->driver = $driver;
    $this->persistent = $persistent;
    $this->extraParams = $extraParams;

    // SQLite (and any file-based driver) has no host — connect whenever $type and $name are provided.
    // All other drivers also require $host.
    $hostlessType = ($type === 'sqlite');
    if ($type && ($host || ($hostlessType && $name))) {
      $this->connectionTime = time();
      $this->connect($type,$host,$port,$name,$charset,$username,$password,$driver,$persistent, $extraParams);
    }
  }

  //////////////////////////////////////////////////////////////////////////////
  // START Overridable
  //////////////////////////////////////////////////////////////////////////////

  abstract public function connect($type,$host,$port,$name,$charset="utf8",$username="",$password="",$driver="", $persistent=true,$extraParams=[]);
  /**
   * Insert $data (a column => value map, or a list of rows) into the table or
   * collection $object. $addendum is raw SQL appended to the statement on SQL
   * drivers (for example MySQL's ON DUPLICATE KEY UPDATE): never user input.
   */
  abstract public function insert($data,$object,$addendum='',$links=array());
  /**
   * Set the columns in $data on the records of $object that match $criteria (a
   * Criteria, a column => value array, or a raw SQL string on SQL drivers).
   */
  abstract public function update($criteria,$data,$object,$links=array());
  /** Delete the records of $object that match $criteria. */
  abstract public function delete($criteria,$object);
  /**
   * The records of $object that match $criteria: at most $limit of them (0: no
   * limit) from $offset, sorted by $orderField in $order (ASC or DESC; false:
   * no sort). $links describes related records; SQL connections ignore it.
   */
  abstract public function find($criteria,$object,$links=array(),$limit=0,$offset=0,$orderField=false,$order=false);
  /** Number of records of $object that match $criteria. */
  abstract public function findCount($criteria,$object,$links=array());
  /** Switch this connection to the database $database. */
  abstract public function selectDB($database);
//  abstract public function createDB($database);
//  abstract public function dropDB($database);
  abstract public function getRawConnection();
  /**
   * Take the named lock $lockName, waiting up to $waitInSeconds for it (0: try
   * once). True when this connection now holds it.
   */
  abstract public function getLock($lockName,$waitInSeconds=0);
  /** Release a lock taken with getLock(). */
  abstract public function releaseLock($lockName);


  //////////////////////////////////////////////////////////////////////////////
  // END Overridable
  //////////////////////////////////////////////////////////////////////////////

  /**
   *
   * @return mixed
   */
  public function getConnectionTime() {
    return $this->connectionTime;
  }

  /**
   *
   * @param mixed $type
   * @return string
   * @throws DbException
   */
  static protected function classNameFromDatabaseType($typeStr) {
    $dbTypes = array_flip(self::$TYPES_STRINGS);
    $type = $dbTypes[$typeStr];
    $archeType = self::dbArcheType($type);

    switch ($archeType) {
      case DatabaseConnection::ARCHETYPE_RELATIONAL: return "Taphra\\SqlDatabaseConnection";
      case DatabaseConnection::ARCHETYPE_DOCUMENT: return "Taphra\\DocDatabaseConnection";
      case DatabaseConnection::ARCHETYPE_KEYVAL: return "Taphra\\KeyValDatabaseConnection";
    }

    throw new DbException("Unknown Database Archetype: '$archeType' for type '{$typeStr}'");
  }

  /**
   * Loads a connection by name as defined in databases.yml
   *
   * @param mixed $dbConfigName
   * @return DatabaseConnection
   */
  static public function load($dbConfigName) {
    if (self::$configResolver !== null) {
      $dbInfo = (self::$configResolver)($dbConfigName);
    } elseif (class_exists('\Taphra\Config')) {
      $dbInfo = \Taphra\Config::get("databases.{$dbConfigName}");
    } elseif (($dsResolver = DataStore::getConfigResolver()) !== null) {
      // Standalone: the connections given to DataStore::configure().
      $dbInfo = $dsResolver($dbConfigName);
    } else {
      throw new DbException(
        "No database configuration for '{$dbConfigName}': call DataStore::configure() "
        . "(or DatabaseConnection::setConfigResolver()) first."
      );
    }
    if (!is_array($dbInfo) || !isset($dbInfo['type'])) {
      throw new DbException("No database configuration found for connection '{$dbConfigName}'.");
    }
    $dbInfo['persistent'] = isset($dbInfo['persistent']) ? $dbInfo['persistent'] : true;
    $dbInfo['charset'] = isset($dbInfo['charset']) ? $dbInfo['charset'] : "utf8";
    $dbInfo['extra'] = isset($dbInfo['extra']) ? $dbInfo['extra'] : [];
    $driver = "";
    $className = self::classNameFromDatabaseType($dbInfo['type']);
    return new $className(
              $dbInfo['type'], $dbInfo['host'],$dbInfo['port'],$dbInfo['name'],$dbInfo['charset'],
              $dbInfo['user'], $dbInfo['password'],$driver,$dbInfo['persistent'],$dbInfo['extra']
           );
  }

  /**
   *
   * @return integer
   */
  public function getLastExecutionTime() {
    return $this->lastExecutionTime;
  }

  /**
   *
   * @param mixed $val
   */
  protected function setLastExecutionTime($val) {
    $this->lastExecutionTime = $val;
  }


  /**
   *
   * @return string
   */
  public function getDatabaseDriver($type=false) {
    $dbTypes = self::$TYPES_STRINGS;
    return $type ? $dbTypes[$type] : $dbTypes[$this->type];
  }

  /**
   *
   * @param mixed $typeStr
   * @return mixed
   */
  static public function getDatabaseTypeId($typeStr) {
    $types = array_flip(self::$TYPES_STRINGS);
    return $types[$typeStr];
  }

  /**
   *
   * @param mixed $obj
   * @return mixed
   */
  protected function _objectToArray($obj) {

    $columns = array();
    $values  = array();

    foreach($obj as $k=>$v) {
      $columns[] = $k;
      $values[] = $v;
    }

    return array_combine($columns,$values);
  }


  /**
   *
   * @param mixed $type
   * @return mixed
   */
  public static function dbArcheType($type) {
    switch ($type) {
      case self::CONNTYPE_MYSQL      : return self::ARCHETYPE_RELATIONAL;
      case self::CONNTYPE_POSTGRES   : return self::ARCHETYPE_RELATIONAL;
      case self::CONNTYPE_ORACLE     : return self::ARCHETYPE_RELATIONAL;
      case self::CONNTYPE_MSSQL      : return self::ARCHETYPE_RELATIONAL;
      case self::CONNTYPE_SQLITE     : return self::ARCHETYPE_RELATIONAL;
      case self::CONNTYPE_INFORMIX   : return self::ARCHETYPE_RELATIONAL;
      case self::CONNTYPE_DB2        : return self::ARCHETYPE_RELATIONAL;
      case self::CONNTYPE_MONGODB    : return self::ARCHETYPE_DOCUMENT;
      case self::CONNTYPE_REDIS      : return self::ARCHETYPE_KEYVAL;
    }

    return self::ARCHETYPE_UNKNOWN;
  }

  /**
   *
   * @param mixed $typeStr
   * @return mixed
   */
  public static function getArcheTypeByType($typeStr) {
    return self::dbArcheType(self::getDatabaseTypeId($typeStr));
  }

  // ── Identifiers, operators and literals ─────────────────────────────────────

  /**
   * Comparison operators a Criteria / where() condition may use. Anything else
   * is rejected so an operator can never carry SQL. '' means "raw expression"
   * (a field string with no operator and no bound value).
   */
  public const ALLOWED_OPERATORS = [
    '', '=', '==', '!=', '<>', '<', '>', '<=', '>=', '<=>',
    'LIKE', 'NOT LIKE', 'ILIKE', 'NOT ILIKE',
    'IN', 'NOT IN', 'BETWEEN', 'NOT BETWEEN',
    'IS', 'IS NOT', 'IS NULL', 'IS NOT NULL',
    'EXISTS', 'NOT EXISTS',
    'REGEXP', 'NOT REGEXP', 'RLIKE', 'GLOB', 'SIMILAR TO', 'NOT SIMILAR TO',
    '~', '~*', '!~', '!~*', '@>', '<@', '&&',
  ];

  /** Pattern for one unquoted identifier part (column, table or schema name). */
  public const IDENTIFIER_PATTERN = '/^[A-Za-z_][A-Za-z0-9_$]*$/';

  /**
   * Upper-case, whitespace-normalised operator, or a DbException when the
   * operator is not in ALLOWED_OPERATORS.
   *
   * @throws DbException
   */
  public static function normalizeOperator($operator): string
  {
    if ($operator === null || $operator === false) {
      return '';
    }
    if (!is_string($operator)) {
      throw new DbException('Invalid SQL operator', 'SQL operator must be a string, ' . gettype($operator) . ' given');
    }
    $op = strtoupper(trim(preg_replace('/\s+/', ' ', $operator)));
    if (!in_array($op, self::ALLOWED_OPERATORS, true)) {
      throw new DbException('Invalid SQL operator', "SQL operator '{$operator}' is not allowed");
    }
    return $op;
  }

  /**
   * True when $name is a plain identifier, optionally qualified with up to
   * two dots (column, table.column, schema.table.column).
   */
  public static function isValidIdentifier($name): bool
  {
    if (!is_string($name) || $name === '') {
      return false;
    }
    $parts = explode('.', $name);
    if (count($parts) > 3) {
      return false;
    }
    foreach ($parts as $p) {
      if (!preg_match(self::IDENTIFIER_PATTERN, $p)) {
        return false;
      }
    }
    return true;
  }

  /**
   * Validate an identifier (table.column allowed) and throw a DbException when
   * it is not one. Returns the identifier unchanged.
   *
   * @throws DbException
   */
  public static function assertIdentifier($name, string $what = 'column'): string
  {
    if (!self::isValidIdentifier($name)) {
      $shown = is_scalar($name) ? (string) $name : gettype($name);
      throw new DbException("Invalid {$what} name", "Invalid {$what} name '{$shown}': only letters, digits, _ and table.column are allowed");
    }
    return $name;
  }

  /**
   * Render a PHP value as an SQL literal for this connection's dialect.
   * Only used where a statement must carry its values inline (toSql()
   * output, embedded sub-queries); execution paths bind values instead.
   */
  public function quoteValue($value): string
  {
    if ($value === null) {
      return 'NULL';
    }
    if (is_bool($value)) {
      if ($this->typeId === self::CONNTYPE_POSTGRES) {
        return $value ? 'TRUE' : 'FALSE';
      }
      return $value ? '1' : '0';
    }
    if (is_int($value)) {
      return (string) $value;
    }
    if (is_float($value)) {
      return is_finite($value) ? var_export($value, true) : $this->quoteString((string) $value);
    }
    if ($value instanceof \DateTimeInterface) {
      return $this->quoteString($value->format('Y-m-d H:i:s'));
    }
    if (is_array($value)) {
      return $this->quoteString((string) json_encode($value));
    }
    return $this->quoteString((string) $value);
  }

  /**
   * Quote a string literal. Standard SQL doubles the single quote; MySQL also
   * treats the backslash as an escape character, so it is doubled there too.
   * SqlDatabaseConnection prefers the driver's own PDO::quote().
   */
  protected function quoteString(string $value): string
  {
    $value = str_replace("\0", '', $value);
    if ($this->typeId === self::CONNTYPE_MYSQL) {
      $value = str_replace('\\', '\\\\', $value);
    }
    return "'" . str_replace("'", "''", $value) . "'";
  }

  /**
   * Replace each '?' placeholder in $sql with the matching value from $values
   * as an inline literal (quoteValue()). Placeholders inside quoted strings,
   * quoted identifiers and comments are left alone; '??' (PDO's escaped '?')
   * is kept.
   */
  public function interpolate(string $sql, array $values): string
  {
    if (empty($values)) {
      return $sql;
    }
    $values = array_values($values);
    $out    = '';
    $len    = strlen($sql);
    $vi     = 0;
    for ($i = 0; $i < $len; $i++) {
      $c = $sql[$i];
      if ($c === "'" || $c === '"' || $c === '`') {
        $end = $i + 1;
        while ($end < $len) {
          if ($c === "'" && $sql[$end] === '\\' && $this->typeId === self::CONNTYPE_MYSQL) {
            $end += 2;
            continue;
          }
          if ($sql[$end] === $c) {
            if ($end + 1 < $len && $sql[$end + 1] === $c) {
              $end += 2;
              continue;
            }
            break;
          }
          $end++;
        }
        $out .= substr($sql, $i, $end - $i + 1);
        $i = $end;
        continue;
      }
      if ($c === '[' && $this->typeId === self::CONNTYPE_MSSQL) {
        $end = strpos($sql, ']', $i);
        $end = $end === false ? $len - 1 : $end;
        $out .= substr($sql, $i, $end - $i + 1);
        $i = $end;
        continue;
      }
      if ($c === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
        $end = strpos($sql, "\n", $i);
        $end = $end === false ? $len - 1 : $end;
        $out .= substr($sql, $i, $end - $i + 1);
        $i = $end;
        continue;
      }
      if ($c === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
        $end = strpos($sql, '*/', $i + 2);
        $end = $end === false ? $len - 1 : $end + 1;
        $out .= substr($sql, $i, $end - $i + 1);
        $i = $end;
        continue;
      }
      if ($c === '?') {
        if ($i + 1 < $len && $sql[$i + 1] === '?') {
          $out .= '??';
          $i++;
          continue;
        }
        if (!array_key_exists($vi, $values)) {
          throw new DbException('Database Error', 'Not enough values for the placeholders in the statement');
        }
        $out .= $this->quoteValue($values[$vi++]);
        continue;
      }
      $out .= $c;
    }
    return $out;
  }

  // ── Condition rendering ─────────────────────────────────────────────────────

  /**
   * Render a Criteria with its values inline (see interpolate()).
   * Execution paths use criteriaToParams() and bind the values instead.
   *
   * @param Criteria $criteria
   * @return string
   */
  public function criteriaToString(Criteria $criteria) {
    $r = $this->criteriaToParams($criteria);
    return $this->interpolate($r['sql'], $r['values']);
  }

  /**
   * Render a CriteriaGroup to a parenthesised SQL fragment with inline values.
   *
   * @param CriteriaGroup $group
   * @return string
   */
  protected function criteriaGroupToString(CriteriaGroup $group)
  {
      $r = $this->criteriaGroupToParams($group);
      return $this->interpolate($r['sql'], $r['values']);
  }

  // ── Parameterized condition builders (PDO ? placeholders) ──────────────────

  /**
   * Render one condition as SQL with '?' placeholders.
   * Returns ['sql' => string, 'values' => array].
   *
   * - The operator must be in ALLOWED_OPERATORS ('' = raw field expression).
   * - Values are always bound; SqlRawExpr values are emitted verbatim and
   *   SqlQuery values become a bound sub-query.
   * - A SqlRawFragment field is a raw expression with its own bindings,
   *   emitted in parentheses.
   *
   * @throws DbException on an operator that is not allowed
   */
  public function formConditionParam($field, $operator, $value): array
  {
      if ($field instanceof SqlRawFragment) {
          return ['sql' => '(' . $field->sql . ')', 'values' => array_values($field->bindings)];
      }

      $operator = self::normalizeOperator($operator);

      switch ($operator) {
          case 'IN':
          case 'NOT IN':
              if (is_array($value)) {
                  if (empty($value)) {
                      // "x IN ()" is a syntax error; an empty list matches nothing.
                      return ['sql' => $operator === 'IN' ? '1 = 0' : '1 = 1', 'values' => []];
                  }
                  $ph = implode(',', array_fill(0, count($value), '?'));
                  return ['sql' => "$field $operator ($ph)", 'values' => array_values($value)];
              }
              if ($value instanceof SqlQuery) {
                  $sub = $this->subqueryParams($value);
                  return ['sql' => "$field $operator (" . $sub['sql'] . ")", 'values' => $sub['values']];
              }
              if ($value instanceof SqlRawExpr) {
                  return ['sql' => "$field $operator (" . $value->sql . ")", 'values' => []];
              }
              // A scalar is bound as a one-element list (never spliced as SQL).
              return ['sql' => "$field $operator (?)", 'values' => [$value]];

          case 'BETWEEN':
          case 'NOT BETWEEN':
              if (!is_array($value) || count($value) !== 2) {
                  throw new DbException("BETWEEN operator needs two values");
              }
              return ['sql' => "$field $operator ? AND ?", 'values' => array_values($value)];

          case 'IS NULL':
          case 'IS NOT NULL':
              return ['sql' => "$field $operator", 'values' => []];

          case 'EXISTS':
          case 'NOT EXISTS':
              if ($value instanceof SqlQuery) {
                  $sub = $this->subqueryParams($value);
                  return ['sql' => trim("$field $operator") . " (" . $sub['sql'] . ")", 'values' => $sub['values']];
              }
              if ($value instanceof SqlRawExpr) {
                  return ['sql' => trim("$field $operator") . " (" . $value->sql . ")", 'values' => []];
              }
              throw new DbException("$operator needs a sub-query");
      }

      if ($operator === '') {
          // Raw expression (trusted code: "deleted_at IS NULL", "a = b").
          return ['sql' => (string) $field, 'values' => []];
      }

      if ($value === null) {
          if ($operator === '=' || $operator === '==' || $operator === 'IS') {
              return ['sql' => "$field IS NULL", 'values' => []];
          }
          if ($operator === '!=' || $operator === '<>' || $operator === 'IS NOT') {
              return ['sql' => "$field IS NOT NULL", 'values' => []];
          }
      }

      $sql = "$field $operator";
      if ($value instanceof SqlRawExpr) {
          return ['sql' => "$sql " . $value->sql, 'values' => []];
      }
      if ($value instanceof SqlQuery) {
          $sub = $this->subqueryParams($value);
          return ['sql' => "$sql (" . $sub['sql'] . ")", 'values' => $sub['values']];
      }
      return ['sql' => "$sql ?", 'values' => [$value]];
  }

  /**
   * SQL and bindings for a SqlQuery used inside a condition.
   *
   * @return array{sql: string, values: array}
   */
  protected function subqueryParams(SqlQuery $query): array
  {
      $st = $query->toString();
      if (is_array($st)) {
          return ['sql' => $st['sqlWithParams'] ?? $st['sql'] ?? '', 'values' => array_values($st['values'] ?? [])];
      }
      return ['sql' => (string) $st, 'values' => []];
  }

  /**
   * Parameterized variant of criteriaGroupToString.
   */
  protected function criteriaGroupToParams(CriteriaGroup $group): array
  {
      $inner  = $group->criteria;
      $parts  = [];
      $values = [];
      $connector = $group->innerConnector === 'OR' ? 'OR' : 'AND';

      if (!empty($inner->field)) {
          foreach ($inner->field as $i => $f) {
              if ($f instanceof CriteriaGroup) {
                  $r      = $this->criteriaGroupToParams($f);
              } elseif ($f instanceof Criteria) {
                  $r      = $this->criteriaToParams($f);
                  $r['sql'] = '(' . $r['sql'] . ')';
              } else {
                  $r      = $this->formConditionParam($f, $inner->operator[$i], $inner->value[$i]);
              }
              if ($r['sql'] === '') {
                  continue;
              }
              $parts[]  = $r['sql'];
              $values   = array_merge($values, $r['values']);
          }
      }

      if (empty($parts)) {
          return ['sql' => '', 'values' => []];
      }
      return ['sql' => '(' . implode(' ' . $connector . ' ', $parts) . ')', 'values' => $values];
  }

  /**
   * Parameterized variant of criteriaToString.
   * Returns ['sql' => string, 'values' => array] — values bind to '?' placeholders in sql.
   */
  public function criteriaToParams(Criteria $criteria): array
  {
      $critArr = $criteria->toArray();
      $sql     = '';
      $values  = [];

      foreach ($critArr as $i => $criterion) {
          if (isset($criterion['group']) && $criterion['group'] instanceof CriteriaGroup) {
              $group = $criterion['group'];
              $r     = $this->criteriaGroupToParams($group);
              if ($r['sql'] === '') {
                  continue;
              }
              if ($sql !== '') {
                  $sql .= ' ' . ($group->outerConnector === 'OR' ? 'OR' : 'AND') . ' ';
              }
              $sql   .= $r['sql'];
              $values = array_merge($values, $r['values']);
          } elseif ($criterion['field'] instanceof Criteria) {
              $r = $this->criteriaToParams($criterion['field']);
              if ($r['sql'] === '') {
                  continue;
              }
              if ($sql !== '') {
                  $sql .= ' ' . $this->criteriaConnectorToString($criteria->connector) . ' ';
              }
              $sql   .= '(' . $r['sql'] . ')';
              $values = array_merge($values, $r['values']);
          } else {
              $r = $this->formConditionParam($criterion['field'], $criterion['operator'], $criterion['value']);
              if ($r['sql'] === '') {
                  continue;
              }
              if ($sql !== '') {
                  $sql .= ' ' . $this->criteriaConnectorToString($criteria->connector) . ' ';
              }
              $sql   .= $r['sql'];
              $values = array_merge($values, $r['values']);
          }
      }

      return ['sql' => $sql, 'values' => $values];
  }

  // ── End parameterized builders ──────────────────────────────────────────────

  /**
   * Render one condition with its value inline (see interpolate()).
   *
   * @param mixed $field
   * @param mixed $operator
   * @param mixed $value
   * @return string
   * @throws DbException
   */
  public function formCondition($field, $operator, $value) {
    $r = $this->formConditionParam($field, $operator, $value);
    return $this->interpolate($r['sql'], $r['values']);
  }

  /**
   *
   * @param mixed $connector
   * @return string
   */
  protected function criteriaConnectorToString($connector) {
    switch($connector) {
      case Criteria::CONNECTOR_AND: return "AND";
      case Criteria::CONNECTOR_OR: return "OR";
      case Criteria::CONNECTOR_XOR: return "XOR";
    }
    return "AND";
  }


  /**
   * Escape a string for use between single quotes.
   *
   * @deprecated Bind values with '?' placeholders, or use quoteValue() when a
   *             literal is unavoidable. This is kept for backward compatibility
   *             only and is no longer used by Taphra itself.
   */
  public function escapeValue($value) {
    if (is_array($value)) {
      return array_map([$this, 'escapeValue'], $value);
    }

    if (!empty($value) && is_string($value)) {
      if ($this->typeId !== null && $this->typeId !== self::CONNTYPE_MYSQL) {
        // Standard SQL (PostgreSQL, SQLite, MSSQL): the backslash is not an
        // escape character; only the single quote has to be doubled.
        return str_replace(["\0", "'"], ['', "''"], $value);
      }
      return str_replace(array('\\', "\0", "\n", "\r", "'", '"', "\x1a"), array('\\\\', '\\0', '\\n', '\\r', "\\'", '\\"', '\\Z'), $value);
    }

    return $value;
  }

  /**
   * MySQL-style escaping without a connection.
   *
   * @deprecated Bind values instead; this is only correct for MySQL.
   */
  static public function escape($value) {
    if (is_array($value)) {
      return array_map(array(__CLASS__,__METHOD__), $value);
    }

    if (!empty($value) && is_string($value)) {
      return str_replace(array('\\', "\0", "\n", "\r", "'", '"', "\x1a"), array('\\\\', '\\0', '\\n', '\\r', "\\'", '\\"', '\\Z'), $value);
    }

    return $value;
  }


  /**
   * The database type, a CONNTYPE_* constant. Null until a driver sets it when
   * it connects (SQL connections do).
   */
  public function getTypeId() {
    return $this->typeId;
  }

  /**
   * Wrap an identifier (table or column name) in the appropriate quote
   * characters for this connection's database type. Dotted names
   * (table.column) are quoted part by part; quote characters are removed.
   *
   * MySQL/SQLite/unknown → `backtick`
   * PostgreSQL            → "double quote"
   * MSSQL                 → [square bracket]
   *
   * @param  string $name
   * @return string
   */
  public function quoteIdentifier($name) {
    $parts = explode('.', (string) $name);
    foreach ($parts as &$part) {
      $clean = str_replace(['`', '"', '[', ']', "\0"], '', $part);
      switch ($this->typeId) {
        case self::CONNTYPE_POSTGRES:
          $part = '"' . $clean . '"';
          break;
        case self::CONNTYPE_MSSQL:
          $part = '[' . $clean . ']';
          break;
        default:
          $part = '`' . $clean . '`';
      }
    }
    unset($part);
    return implode('.', $parts);
  }

  /** Not implemented: does nothing and returns null. */
  public function chunk($size,$callback) {
    // Not implemented.
  }

  /**
   * Close the connection. Does nothing here; drivers that hold a handle
   * override it.
   */
  public function close() {

  }

}
