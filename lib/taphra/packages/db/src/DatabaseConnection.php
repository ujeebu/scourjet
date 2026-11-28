<?php
namespace Taphra;

use Taphra\Db\DbException;
use Taphra\CriteriaGroup;

/*

Taphra (http://www.taphra.com)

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
  abstract public function insert($data,$object,$addendum='',$links=array());
  abstract public function update($criteria,$data,$object,$links=array());
  abstract public function delete($criteria,$object);
  abstract public function find($criteria,$object,$links=array(),$limit=0,$offset=0,$orderField=false,$order=false);
  abstract public function findCount($criteria,$object,$links=array());
  abstract public function selectDB($database);
//  abstract public function createDB($database);
//  abstract public function dropDB($database);
  abstract public function getRawConnection();
  abstract public function getLock($lockName,$waitInSeconds=0);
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
    } else {
      $dbInfo = Config::get("databases.{$dbConfigName}");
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

  /**
   *
   * @param Criteria $c
   * @return string
   */
  public function criteriaToString(Criteria $criteria) {
    $critArr = $criteria->toArray();
    $critCount = count($critArr);
    $sql = "";
    foreach ($critArr as $i=>$criterion) {
      if (isset($criterion['group']) && $criterion['group'] instanceof CriteriaGroup) {
        $group = $criterion['group'];
        // Use the group's outerConnector to join to previous condition
        if ($i > 0) {
          $sql .= " " . $group->outerConnector . " ";
        }
        $sql .= $this->criteriaGroupToString($group);
      } elseif ($criterion['field'] instanceof Criteria) {
        if ($i > 0) {
          $conditionConnector = $this->criteriaConnectorToString($criteria->connector);
          $sql .= " $conditionConnector ";
        }
        $sql .= "(". $this->criteriaToString($criterion['field']) .")";
      } else {
        if ($i > 0) {
          $conditionConnector = $this->criteriaConnectorToString($criteria->connector);
          $sql .= " $conditionConnector ";
        }
        $sql .= $this->formCondition($criterion['field'],$criterion['operator'],$criterion['value']);
      }
    }

    return $sql;
  }

  /**
   * Render a CriteriaGroup to a parenthesised SQL fragment.
   *
   * @param CriteriaGroup $group
   * @return string
   */
  protected function criteriaGroupToString(CriteriaGroup $group)
  {
      $inner = $group->criteria;
      $parts = [];
      if (!empty($inner->field)) {
          foreach ($inner->field as $i => $f) {
              if ($f instanceof CriteriaGroup) {
                  $parts[] = $this->criteriaGroupToString($f);
              } elseif ($f instanceof Criteria) {
                  $parts[] = $this->criteriaToString($f);
              } else {
                  $parts[] = $this->formCondition($f, $inner->operator[$i], $inner->value[$i]);
              }
          }
      }
      if (empty($parts)) return '';
      return '(' . implode(' ' . $group->innerConnector . ' ', $parts) . ')';
  }

  // ── Parameterized condition builders (PDO ? placeholders) ──────────────────

  /**
   * Parameterized variant of formCondition.
   * Returns ['sql' => string, 'values' => array].
   * SqlQuery and SqlRawExpr values fall back to embedded SQL (no binding).
   */
  public function formConditionParam($field, $operator, $value): array
  {
      $operator = strtoupper($operator);

      switch ($operator) {
          case 'IN':
              if (is_array($value)) {
                  $ph = implode(',', array_fill(0, count($value), '?'));
                  return ['sql' => "$field IN ($ph)", 'values' => array_values($value)];
              }
              if ($value instanceof SqlQuery) {
                  return ['sql' => "$field IN (" . $value->toSqlString() . ")", 'values' => []];
              }
              return ['sql' => "$field IN ($value)", 'values' => []];

          case 'NOT IN':
              if (is_array($value)) {
                  $ph = implode(',', array_fill(0, count($value), '?'));
                  return ['sql' => "$field NOT IN ($ph)", 'values' => array_values($value)];
              }
              if ($value instanceof SqlQuery) {
                  return ['sql' => "$field NOT IN (" . $value->toSqlString() . ")", 'values' => []];
              }
              return ['sql' => "$field NOT IN ($value)", 'values' => []];

          case 'BETWEEN':
              if (!is_array($value) || count($value) !== 2) {
                  throw new \Taphra\Db\DbException("BETWEEN operator needs two values");
              }
              return ['sql' => "$field BETWEEN ? AND ?", 'values' => array_values($value)];
      }

      $sql = $operator ? "$field $operator" : $field;
      if ($value !== null) {
          if ($value instanceof SqlRawExpr) {
              return ['sql' => "$sql " . $value->sql, 'values' => []];
          }
          if ($value instanceof SqlQuery) {
              return ['sql' => "$sql (" . $value->toSqlString() . ")", 'values' => []];
          }
          if ($operator) {
              return ['sql' => "$sql ?", 'values' => [$value]];
          }
      }
      return ['sql' => $sql, 'values' => []];
  }

  /**
   * Parameterized variant of criteriaGroupToString.
   */
  protected function criteriaGroupToParams(CriteriaGroup $group): array
  {
      $inner  = $group->criteria;
      $parts  = [];
      $values = [];

      if (!empty($inner->field)) {
          foreach ($inner->field as $i => $f) {
              if ($f instanceof CriteriaGroup) {
                  $r      = $this->criteriaGroupToParams($f);
              } elseif ($f instanceof Criteria) {
                  $r      = $this->criteriaToParams($f);
              } else {
                  $r      = $this->formConditionParam($f, $inner->operator[$i], $inner->value[$i]);
              }
              $parts[]  = $r['sql'];
              $values   = array_merge($values, $r['values']);
          }
      }

      if (empty($parts)) {
          return ['sql' => '', 'values' => []];
      }
      return ['sql' => '(' . implode(' ' . $group->innerConnector . ' ', $parts) . ')', 'values' => $values];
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
              if ($i > 0) {
                  $sql .= ' ' . $group->outerConnector . ' ';
              }
              $r      = $this->criteriaGroupToParams($group);
              $sql   .= $r['sql'];
              $values = array_merge($values, $r['values']);
          } elseif ($criterion['field'] instanceof Criteria) {
              if ($i > 0) {
                  $sql .= ' ' . $this->criteriaConnectorToString($criteria->connector) . ' ';
              }
              $r      = $this->criteriaToParams($criterion['field']);
              $sql   .= '(' . $r['sql'] . ')';
              $values = array_merge($values, $r['values']);
          } else {
              if ($i > 0) {
                  $sql .= ' ' . $this->criteriaConnectorToString($criteria->connector) . ' ';
              }
              $r      = $this->formConditionParam($criterion['field'], $criterion['operator'], $criterion['value']);
              $sql   .= $r['sql'];
              $values = array_merge($values, $r['values']);
          }
      }

      return ['sql' => $sql, 'values' => $values];
  }

  // ── End parameterized builders ──────────────────────────────────────────────

  /**
   *
   * @param mixed $field
   * @param mixed $operator
   * @param mixed $value
   * @return mixed
   * @throws DbException
   */
  public function formCondition($field, $operator, $value) {

    $operator = strtoupper($operator);

    switch ($operator) {
        case "IN"   :
                      if (is_array($value))
                        return "$field IN ('" . implode("','", array_map(array($this,"escapeValue"),$value)) . "')";
                      elseif (!($value instanceof SqlQuery))
                        return "$field IN (" . $value . ")";
                      break;
      case "NOT IN" :
                      if (is_array($value))
                        return "$field NOT IN ('" . implode("','", array_map(array($this,"escapeValue"),$value)) . "')";
                      elseif (!($value instanceof SqlQuery))
                        return "$field NOT IN (" . $value . ")";
                      break;
      case "BETWEEN":
                      if (!is_array($value) || count($value) != 2) {
                        throw new DbException("BETWEEN operator needs two values");
                      } else {
												$value = array_map(function ($v) {
													return is_string($v) ? "'$v'" : $v;
												}, $value);
                        return ("$field $operator " . $value[0] . " AND " . $value[1]);
                      }
    }

    $return = $operator ?  "$field $operator" : $field;
    if ($value!==null) {
      if ($value instanceof SqlRawExpr) {
        $return .= ' ' . $value->sql;
      } elseif ($value instanceof SqlQuery) {
        $return .= (' ('. $value->toSqlString() .')');
      } else {
        $return .= $operator ? ( " '" . ($value ? $this->escapeValue($value) : '') . "'") : "";
      }
    }

    return $return;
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
    return "";
  }


  public function escapeValue($value) {
    if (is_array($value)) {
      return array_map(array(__CLASS__,__METHOD__), $value);
    }

    if (!empty($value) && is_string($value)) {
      return str_replace(array('\\', "\0", "\n", "\r", "'", '"', "\x1a"), array('\\\\', '\\0', '\\n', '\\r', "\\'", '\\"', '\\Z'), $value);
    }

    return $value;
  }

  /**
    * Redundant but to avoid instantiating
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


  public function getTypeId() {
    return $this->typeId;
  }

  /**
   * Wrap an identifier (table or column name) in the appropriate quote
   * characters for this connection's database type.
   *
   * MySQL/SQLite/unknown → `backtick`
   * PostgreSQL            → "double quote"
   * MSSQL                 → [square bracket]
   *
   * @param  string $name
   * @return string
   */
  public function quoteIdentifier($name) {
    $clean = str_replace(['`', '"', '[', ']'], '', $name);
    switch ($this->typeId) {
      case self::CONNTYPE_POSTGRES:
        return '"' . $clean . '"';
      case self::CONNTYPE_MSSQL:
        return '[' . $clean . ']';
      default:
        return '`' . $clean . '`';
    }
  }

  public function chunk($size,$callback) {
    // Not implemented.
  }

  public function close() {

  }

}
