<?php
namespace Taphra;

use Taphra\Database\SqlAdapter;
use Taphra\Database\MysqlAdapter;
use Taphra\Database\PostgreSqlAdapter;
use Taphra\Database\SqliteAdapter;
use Taphra\Database\MssqlAdapter;
use Taphra\Db\DbException;

/*

Taphra (http://www.taphra.com)

*/

#[\AllowDynamicProperties]
class SqlQuery {

  const QUERY_TYPE_RAW      = 1;
  const QUERY_TYPE_SELECT   = 2;
  const QUERY_TYPE_INSERT   = 3;
  const QUERY_TYPE_UPDATE   = 4;
  const QUERY_TYPE_DELETE   = 5;
  const QUERY_TYPE_SELECTDB = 6;
  const QUERY_TYPE_UPSERT   = 7;


  const LEFT_JOIN       = 13;
  const RIGHT_JOIN      = 14;
  const INNER_JOIN      = 15;
  const CROSS_JOIN      = 16;
  const FULL_OUTER_JOIN = 17;


  protected $connection = null;

  /** @var bool */
  protected $distinct = false;

  /**
   * Set operations: UNION, UNION ALL, INTERSECT, EXCEPT.
   * Each entry: ['type' => string, 'all' => bool, 'query' => SqlQuery]
   * The 'all' key is kept for backward compatibility with external readers.
   *
   * @var array[]
   */
  protected $unions = [];

  /** @var \Taphra\SqlRawFragment[]  Raw SELECT expressions with bound parameters */
  protected $rawSelectFragments = [];

  /** @var \Taphra\SqlRawFragment[]  Raw WHERE fragments with bound parameters */
  protected $rawWhereFragments = [];

  /** @var \Taphra\SqlRawFragment[]  Raw HAVING fragments with bound parameters */
  protected $rawHavingFragments = [];

  /**
   * Window function SELECT columns.
   * Each entry: ['expr' => string, 'over' => WindowSpec, 'alias' => string]
   *
   * @var array[]
   */
  protected $windowSelects = [];

  /**
   * Common Table Expressions.
   * Each entry: ['name' => string, 'query' => SqlQuery, 'recursive' => bool]
   *
   * @var array[]
   */
  protected $ctes = [];

  /**
   * Row-level lock mode.  '' = none, 'FOR UPDATE' = exclusive, 'SHARED' = shared.
   *
   * @var string
   */
  protected $lockMode = '';

  /**
   * Array containing database engine specific SQL options. For instance
   * mysql has the `with_num_rows` extension which allows the query to also
   * return the total number of results.
   *
   * @var <type>
   */
  protected $options = array();

  protected $selectFields;

  protected $joins;

  protected $whereConditions;

  protected $fromTables;

  protected $queryType;

  protected $orderBy;

  protected $limit;

  protected $offset;

  protected $groupByFields;

  protected $havingExpressions;

  protected $updateParams;

  protected $insertParams;

  protected $upsertParams;

  protected $deleteParams;

  protected $selectDatabaseParams;

  /**
   *
   * @var type
   */
  protected $sqlAdapter = null;

  /**
   * When instance is created using raw this contains the sql and
   * the rest of the query components are not used
   *
   * @var string
   */
  public $rawQuery = '';


  /**
   *
   * @param mixed $connection DatabaseConnectionn or ConnectionManager
   * @param mixed $options
   */
  function __construct($connection=false,$options="") {

    if ($connection!==false && !is_object($connection)) {
      throw new DbException("connection needs to be an instance of DatabaseConnection or ConnectionManager");
    }

    if ($connection && $connection instanceof ConnectionManager) {
      $this->connection = $connection->getConnection();
    } else {
      $this->connection = $connection;
    }

    if ($this->connection) {
      $this->sqlAdapter = $this->makeSqlAdapter($this->connection);
    }

    $this->selectFields = array();
    $this->joins = array();
    $this->whereConditions = array();
    $this->fromTables = array();
    $this->orderBy = array();
    $this->limit = 0;
    $this->offset = 0;
    $this->groupByFields = array();
    $this->havingExpressions = array();
    $this->options = $options;


  }

  /**
   *
   * @param DatabaseConnection $connection
   * @return \MysqlAdapter
   * @throws DbException
   */
  protected function makeSqlAdapter(DatabaseConnection $connection) {
    $sqlAdapter =  null;

    switch($connection->getTypeId()) {
      case DatabaseConnection::CONNTYPE_MYSQL:    $sqlAdapter = new MysqlAdapter($connection);      break;
      case DatabaseConnection::CONNTYPE_POSTGRES: $sqlAdapter = new PostgreSqlAdapter($connection); break;
      case DatabaseConnection::CONNTYPE_SQLITE:   $sqlAdapter = new SqliteAdapter($connection);     break;
      case DatabaseConnection::CONNTYPE_ORACLE:   throw new DbException("Oracle is not yet supported");
      case DatabaseConnection::CONNTYPE_DB2:      throw new DbException("DB2 is not yet supported");
      case DatabaseConnection::CONNTYPE_INFORMIX: throw new DbException("Informix is not yet supported");
      case DatabaseConnection::CONNTYPE_MSSQL:    $sqlAdapter = new MssqlAdapter($connection);       break;
      default:                                    throw new DbException("Database type is unsupported");
    }

    return $sqlAdapter;
  }

  /**
   * Creates an instance with raw sql
   *
   * @param mixed $query
   */
  static public function raw($query) {
    $instance = new SqlQuery();
    $instance->rawQuery = $query;

    return $instance;
  }

  /**
   *
   * @param mixed $field
   * @param mixed $operator
   * @param mixed $value
   * @return \SqlQuery
   */
  public function &where($criteria) {

//    pr($criteria);

    if (!$this->whereConditions) {
      $critObj = new Criteria();
      $this->whereConditions = &$critObj;
    } else {
      $critObj = &$this->whereConditions;
    }

    $critObj = $this->toCriteriaObject($criteria);

//    pr($critObj);

    return $this;
  }


  /**
   *
   * @param string|SqlQuery $tableOrBuiltQuery
   * @param string $tableAlias
   * @return \SqlQuery
   */
  public function &from($tableOrBuiltQuery, $tableAlias="") {
    $table = new \stdClass();
    $table->name = $this->_getNameOrSQL($tableOrBuiltQuery, $isObj);
    $table->alias = $tableAlias;

    $this->fromTables[] = $table;

    return $this;
  }

  /**
   *
   * @param mixed $table
   * @param mixed $condition
   * @param mixed $alias
   * @return mixed
   */
  public function &leftJoin($table,$condition,$alias='') {
    return $this->join($table,$condition,$alias,self::LEFT_JOIN);
  }

  /**
   *
   * @param mixed $table
   * @param mixed $condition
   * @param mixed $alias
   * @return mixed
   */
  public function &rightJoin($table,$condition,$alias='') {
    return $this->join($table,$condition,$alias,self::RIGHT_JOIN);
  }


  /**
   *
   * @param string|SqlQuery $table
   * @param string $condition
   * @param string $alias
   * @param string $joinType
   * @return \SqlQuery
   * @throws DbException
   */
  public function &join($table,$condition, $alias='',$joinType=self::INNER_JOIN) {
    $join = new \stdClass();
    $this->joins[] = &$join;

    $join->joinType = $joinType;
    $join->alias = $alias;
    if (!empty($this->fromTables))
      $join->table1 =  $this->fromTables[count($this->fromTables)-1];
    else
       throw new DbException ("You have to specify a 'from' table in order to do a 'join'");
    $join->table2 = $table;
    $join->condition = $condition;

    return $this;
  }

  /**
   *
   */
  protected function _addField($fieldOrBuiltQuery, $as="") {
    $selectField = new \stdClass();
    $this->selectFields[] = &$selectField;

    $selectField->name = $this->_getNameOrSQL($fieldOrBuiltQuery, $isObj);
    $selectField->as = trim($as);

    //Create property for each field
    if (!$isObj) {
      $varName = str_replace(".", "__", $selectField->name);
    } else {
      $varName = $selectField->as;
    }

    if ($varName != "") {
      $varName = strtoupper($varName);
      $this->{$varName} = $varName;
    }

  }

  /**
   *
   */
  public function &select($fieldsOrBuiltQuery, $as="") {

    $this->queryType = self::QUERY_TYPE_SELECT;

    $this->rawQuery = '';
    if (is_array($fieldsOrBuiltQuery)) {
      $i = 0;
      foreach ($fieldsOrBuiltQuery as $fieldOrObj) {
        $this->_addField($fieldOrObj, isset($as[$i]) ? $as[$i] : '');
        $i++;
      }
    } else {
      $this->_addField($fieldsOrBuiltQuery, $as);
    }

    return $this;
  }

  /**
   *
   */
  public function &groupBy($fields) {
    $this->groupByFields = $fields;
    return $this;
  }

  /**
   *
   * @param mixed $conditions
   * @return \SqlQuery
   */
  public function &having($conditions) {
    $this->havingExpressions = $this->toCriteriaObject($conditions);
    return $this;
  }

  /**
   *
   * @param mixed $offset
   * @return \SqlQuery
   */
  public function &offset($offset) {
    $this->offset = $offset;
    return $this;
  }

  /**
   *
   * @param mixed $limit
   * @param mixed $offset
   * @return \SqlQuery
   */
  public function &limit($limit, $offset=0) {
    $this->limit = $limit;
    $this->offset = $offset;

    return $this;
  }

  /**
   *
   * @param mixed $orderField
   * @param mixed $order
   * @return \SqlQuery
   */
  public function &orderBy($orderField,$order) {
    if ($orderField) {
      $this->orderBy[] = "$orderField $order";
    }
    return $this;
  }

  /**
   * Set DISTINCT mode.
   * @param bool $distinct
   * @return $this
   */
  public function &distinct($distinct = true) {
    $this->distinct = (bool)$distinct;
    return $this;
  }

  /**
   * @return bool
   */
  public function getDistinct() {
    return $this->distinct;
  }

  /**
   * Append a UNION query.
   * @param SqlQuery $query
   * @return $this
   */
  public function &union(SqlQuery $query) {
    $this->unions[] = ['query' => $query, 'all' => false, 'type' => 'UNION'];
    return $this;
  }

  /**
   * Append a UNION ALL query.
   * @param SqlQuery $query
   * @return $this
   */
  public function &unionAll(SqlQuery $query) {
    $this->unions[] = ['query' => $query, 'all' => true, 'type' => 'UNION ALL'];
    return $this;
  }

  /**
   * Append an INTERSECT query (rows present in both result sets).
   * @param SqlQuery $query
   * @return $this
   */
  public function &intersect(SqlQuery $query) {
    $this->unions[] = ['query' => $query, 'all' => false, 'type' => 'INTERSECT'];
    return $this;
  }

  /**
   * Append an EXCEPT query (rows in this query but not in $query).
   * @param SqlQuery $query
   * @return $this
   */
  public function &except(SqlQuery $query) {
    $this->unions[] = ['query' => $query, 'all' => false, 'type' => 'EXCEPT'];
    return $this;
  }

  /**
   * Add a raw SQL expression to the SELECT list.
   *
   * The expression is placed verbatim; any '?' placeholders must have matching
   * values in $bindings.  Collect all bindings via getBindings().
   *
   * @param string $sql      e.g. 'SUM(amount) AS total' or 'price * ? AS discounted'
   * @param array  $bindings Values for '?' placeholders in $sql
   * @return $this
   */
  public function &selectRaw(string $sql, array $bindings = []) {
    $this->rawSelectFragments[] = new SqlRawFragment($sql, $bindings);
    $this->queryType = self::QUERY_TYPE_SELECT;
    return $this;
  }

  /**
   * Add a raw SQL fragment to the WHERE clause (ANDed with existing conditions).
   *
   * @param string $sql      e.g. 'age > ? AND active = 1'
   * @param array  $bindings Values for '?' placeholders in $sql
   * @return $this
   */
  public function &whereRaw(string $sql, array $bindings = []) {
    $this->rawWhereFragments[] = new SqlRawFragment($sql, $bindings);
    return $this;
  }

  /**
   * Add a raw SQL fragment to the HAVING clause (ANDed with existing conditions).
   *
   * @param string $sql      e.g. 'COUNT(*) > ?'
   * @param array  $bindings Values for '?' placeholders in $sql
   * @return $this
   */
  public function &havingRaw(string $sql, array $bindings = []) {
    $this->rawHavingFragments[] = new SqlRawFragment($sql, $bindings);
    return $this;
  }

  /**
   * Add a window function expression to the SELECT list.
   *
   * Example:
   *   $spec = (new WindowSpec())->partitionBy('dept_id')->orderBy('salary', 'DESC');
   *   $q->selectWindow('RANK()', $spec, 'rnk');
   *   // → RANK() OVER (PARTITION BY dept_id ORDER BY salary DESC) AS `rnk`
   *
   * @param string     $expr    Window function expression, e.g. 'ROW_NUMBER()' or 'SUM(amount)'
   * @param WindowSpec $window  OVER() specification
   * @param string     $alias   Column alias in the result set
   * @return $this
   */
  public function &selectWindow(string $expr, WindowSpec $window, string $alias) {
    $this->windowSelects[] = ['expr' => $expr, 'over' => $window, 'alias' => $alias];
    $this->queryType = self::QUERY_TYPE_SELECT;
    return $this;
  }

  /**
   * Define a Common Table Expression (non-recursive).
   *
   * Example:
   *   $recent = (new SqlQuery($conn))->select('*')->from('events')->whereRaw('ts > ?', [$ts]);
   *   $q->with('recent_events', $recent)->select('*')->from('recent_events');
   *
   * @param string   $name     CTE name referenced in the main query
   * @param SqlQuery $subquery The CTE body
   * @return $this
   */
  public function &with(string $name, SqlQuery $subquery) {
    $this->ctes[] = ['name' => $name, 'query' => $subquery, 'recursive' => false];
    return $this;
  }

  /**
   * Define a recursive Common Table Expression.
   *
   * @param string   $name     CTE name
   * @param SqlQuery $subquery The CTE body (must contain a UNION ALL anchor + recursive term)
   * @return $this
   */
  public function &withRecursive(string $name, SqlQuery $subquery) {
    $this->ctes[] = ['name' => $name, 'query' => $subquery, 'recursive' => true];
    return $this;
  }

  /**
   * Request an exclusive row lock (SELECT … FOR UPDATE).
   *
   * Supported: MySQL, PostgreSQL.
   * Not supported: SQLite (throws DbException), MSSQL (throws DbException — use table hints).
   *
   * @return $this
   */
  public function &lockForUpdate() {
    $this->lockMode = 'FOR UPDATE';
    return $this;
  }

  /**
   * Request a shared row lock.
   *
   * MySQL renders LOCK IN SHARE MODE; PostgreSQL renders FOR SHARE.
   * SQLite and MSSQL throw DbException.
   *
   * @return $this
   */
  public function &sharedLock() {
    $this->lockMode = 'SHARED';
    return $this;
  }

  /**
   * Collect all bound parameter values for raw SQL fragments in clause order.
   *
   * Order matches the order '?' placeholders appear in the generated SQL:
   * 1. Raw SELECT expressions  2. Raw WHERE fragments  3. Raw HAVING fragments
   *
   * Note: bindings inside CTE sub-queries or set-operation sub-queries are
   * not included — collect those via the sub-query's own getBindings() call.
   *
   * @return array  Flat list of scalar values matching '?' placeholders in order.
   */
  public function getBindings(): array {
    $bindings = [];
    foreach ($this->rawSelectFragments as $frag) {
      foreach ($frag->bindings as $b) { $bindings[] = $b; }
    }
    foreach ($this->rawWhereFragments as $frag) {
      foreach ($frag->bindings as $b) { $bindings[] = $b; }
    }
    foreach ($this->rawHavingFragments as $frag) {
      foreach ($frag->bindings as $b) { $bindings[] = $b; }
    }
    return $bindings;
  }

  /**
   * @return array
   */
  public function getUnions() {
    return $this->unions;
  }

  /**
   * Add a CROSS JOIN.
   * @param string $table
   * @param string $alias
   * @return $this
   * @throws DbException
   */
  public function &crossJoin($table, $alias = '') {
    $join = new \stdClass();
    $this->joins[] = &$join;
    $join->joinType = self::CROSS_JOIN;
    $join->alias = $alias;
    if (!empty($this->fromTables)) {
      $join->table1 = $this->fromTables[count($this->fromTables) - 1];
    } else {
      throw new DbException("You have to specify a 'from' table before a 'crossJoin'");
    }
    $join->table2 = $table;
    $join->condition = '';
    return $this;
  }

  /**
   * Add a FULL OUTER JOIN.
   * @param string $table
   * @param string $condition
   * @param string $alias
   * @return $this
   */
  public function &fullOuterJoin($table, $condition, $alias = '') {
    return $this->join($table, $condition, $alias, self::FULL_OUTER_JOIN);
  }

  /**
   * Add a WHERE field IN (subquery) / NOT IN (subquery) condition.
   * @param string   $field
   * @param string   $operator 'IN' or 'NOT IN'
   * @param SqlQuery $subquery
   * @return $this
   */
  public function &whereSubquery($field, $operator, SqlQuery $subquery) {
    if (!$this->whereConditions) {
      $this->whereConditions = new Criteria();
    }
    $this->whereConditions->add($field, strtoupper($operator), $subquery);
    return $this;
  }

  /**
   * Add a WHERE EXISTS (subquery) condition.
   * @param SqlQuery $subquery
   * @return $this
   */
  public function &whereExists(SqlQuery $subquery) {
    if (!$this->whereConditions) {
      $this->whereConditions = new Criteria();
    }
    $this->whereConditions->add('', 'EXISTS', $subquery);
    return $this;
  }

  /**
   *
   * @param DatabaseConnection $connection
   * @return mixed
   * @throws DbException
   */
  public function toString(?DatabaseConnection $connection=null) {

    if ($this->rawQuery) {
      return $this->rawQuery;
    }

    if ($connection) {
      $stAdapter = $this->makeSqlAdapter($connection);
    } else {
      $stAdapter = $this->sqlAdapter;
    }

    if (!$stAdapter) {
      throw new DbException("A proper database connection needs to be provided");
    }

    return $stAdapter->queryToString($this);

  }

  /**
   *
   * @param mixed $key
   * @return mixed
   */
  public function options($key) {
    return isset($this->options[$key]) ? $this->options[$key] : false;
  }

  /**
   *
   * @return mixed
   */
  public function getSelectFields() {
    return $this->selectFields;
  }

  /**
   *
   * @return mixed
   */
  public function getJoins() {
    return $this->joins;
  }

  /**
   *
   * @return mixed
   */
  public function getWhereConditions() {
    return $this->whereConditions;
  }

  /**
   *
   * @return mixed
   */
  public function getFromTables() {
    return $this->fromTables;
  }

  /**
   *
   */
  public function getQueryType() {
    return $this->queryType;
  }

  /**
   *
   */
  public function getOrderBy() {
    return $this->orderBy;
  }

  /**
   *
   */
  public function getLimit() {
    return $this->limit;
  }

  /**
   *
   */
  public function getOffset() {
    return $this->offset;
  }

  /**
   *
   */
  public function getGroupByFields() {
    return $this->groupByFields;
  }

  /**
   *
   */
  public function getHavingExpressions() {
    return $this->havingExpressions;
  }

  /** @return \Taphra\SqlRawFragment[] */
  public function getRawSelectFragments(): array { return $this->rawSelectFragments; }

  /** @return \Taphra\SqlRawFragment[] */
  public function getRawWhereFragments(): array  { return $this->rawWhereFragments; }

  /** @return \Taphra\SqlRawFragment[] */
  public function getRawHavingFragments(): array { return $this->rawHavingFragments; }

  /** @return array[]  Window select entries: ['expr', 'over', 'alias'] */
  public function getWindowSelects(): array      { return $this->windowSelects; }

  /** @return array[]  CTE entries: ['name', 'query', 'recursive'] */
  public function getCtes(): array               { return $this->ctes; }

  /** @return string  '' | 'FOR UPDATE' | 'SHARED' */
  public function getLockMode(): string          { return $this->lockMode; }

  /**
   *
   * @return mixed
   */
  public function getInsertParams() {
    return $this->insertParams;
  }

  public function getUpsertParams() {
    return $this->upsertParams;
  }

  /**
   *
   * @return mixed
   */
  function getUpdateParams() {
    return $this->updateParams;
  }

  /**
   *
   * @return mixed
   */
  public function getDeleteParams() {
    return $this->deleteParams;
  }

  /**
   *
   * @return mixed
   */
  public function getSelectDatabaseParams() {
    return $this->selectDatabaseParams;
  }



  /**
   *
   * @param mixed $name String or SqlQuery
   * @param mixed $isObj
   * @return string
   */
  protected function _getNameOrSQL($name, &$isObj) {
    if (!is_object($name)) {
      $isObj = false;
      return $name;
    } else {
      $className = get_class($name);
      if ($className == __CLASS__) {
        $isObj = true;
        $name = "(" . $name->toSqlString() . ")" . " " . $name->_getTableAlias();
      }
    }
    return $name;
  }

  /**
   *
   */
  protected function _getTableAlias() {
    $alias = "";
    $nbJoins = count($this->joins);
    if (empty($this->joins)) {
      $nbChars = count($this->fromTables);
      for ($i = 0; $i < $nbChars; $i+=2) {
        $alias .= $this->fromTables[$i]->name;
      }
    } else {
      //Alias = <first char in table name 1>_<first char in table name 2>...
      $alias .= $this->fromTables[0]->name;
      for ($i = 0; $i < $nbJoins; $i++) {
        $alias .= "_";
        if ($this->joins[$i]->alias) {
          $alias .= $this->joins[$i]->alias;
        } else {
          $joinedTable = $this->joins[$i]->table;
          $alias .= $joinedTable[0];
        }
      }
    }

    return $alias;
  }


  /**
   *
   * @param mixed $conditionOrField could be any combination of string, array of strings/criteria obj
   * @return \Criteria
   */
  protected function toCriteriaObject($conditionOrField) {

//    pr($conditionOrField);
//    echo "============cond===========";

    if ($conditionOrField instanceof Criteria) {
      return $conditionOrField;
    }

    if (is_string($conditionOrField)) {
      return new Criteria($conditionOrField);
    }

    if (is_array($conditionOrField)) {
      $obj = new Criteria();
      foreach($conditionOrField as $f=>$v) {

        if (is_int($f)) {
          $field = $v;
          $singleExpression = true;
          $val = '';
        } else {
          $field = $f;
          $singleExpression = false;
          $val = $v;
        }

        if ($field instanceof Criteria) {
          $c = $this->toCriteriaObject($field);
          $obj->add($c);
        } else {
          $op = $this->extractOperator($field, $val,$singleExpression);
          $obj->add($field,$op,$val);
        }
      }

      return $obj;
    }
  }


  /**
   * given a field and a value extracts the operator from
   * either the field of the value. If no operator is present and both
   * field and value are non empty it returns '='.
   *
   * @param string $field
   * @param string $value
   * @return string
   */
  protected function extractOperator(&$field,&$value,$singleExpression=false) {

    $operators = array('!=','==','>=','<=','=','>','<',' like',' in',' not in',' between',' exists',' not exists');
    $operatorsUC = array('!=','==','>=','<=','=','>','<',' LIKE',' IN',' NOT IN',' BETWEEN',' EXISTS',' NOT EXISTS');
    $operatorsLen = array('2','2','2','2','1','1','1','5','3','7','8');

    if ($field) {
      $field = TaphraString::normalize(trim($field));
      foreach($operators as $i=>$o) {
        if (TaphraString::endsWith(strtolower($field), $o)) {
          $field = substr($field,0,strlen($field)-$operatorsLen[$i]);
          return trim($operatorsUC[$i]);
        }
      }
    }

    //No op in either value or field, return '='
    if (!$singleExpression) {

      if ($field && $value===null) {
        $value = null;
        return 'IS NULL';
      }

      if ($value!==null) {
        return "=";
      }
    }

    // $singleExpression = true means the field is a raw SQL expression (e.g. "deleted_at IS NULL").
    // Return empty string so formConditionParam treats it as a self-contained fragment — no operator,
    // no bound value — rather than passing null to strtoupper().
    return '';
  }

  /**
   *
   * @param mixed $table
   * @param mixed $data
   * @param mixed $addendum any extra, Sql server specific options/sql to be interpreted by the adapter
   * @return \SqlQuery
   */
  public function &insert($table,$data,$addendum = []) {
    $this->queryType = self::QUERY_TYPE_INSERT;
    $this->insertParams['table']=$table;
    $this->insertParams['data']=$data;
    $this->insertParams['addendum']=$addendum;
    return $this;
  }

  /**
   * Insert a row or update it if a conflict on $conflictColumns is detected.
   *
   * $conflictColumns identifies the unique/primary-key column(s) that define
   * a conflict.  Required for PostgreSQL and SQLite; ignored by MySQL (which
   * detects conflicts via any unique index) and by the MSSQL MERGE.
   *
   * $updateColumns lists the columns to overwrite on conflict.  Defaults to
   * every key in $data that is NOT in $conflictColumns.
   *
   * Example:
   *   (new SqlQuery($conn))
   *       ->upsert('sessions', ['id' => $id, 'data' => $d, 'expires' => $e], ['id'])
   *       ->execute();
   *
   * @param  string   $table
   * @param  array    $data             Associative column => value map.
   * @param  string[] $conflictColumns  Columns that define uniqueness.
   * @param  string[]|null $updateColumns  Columns to update on conflict (default: all non-conflict columns).
   * @return $this
   */
  public function &upsert($table, array $data, array $conflictColumns = [], ?array $updateColumns = null) {
    if ($updateColumns === null) {
      $updateColumns = array_values(array_diff(array_keys($data), $conflictColumns));
    }
    $this->queryType = self::QUERY_TYPE_UPSERT;
    $this->upsertParams = [
      'table'           => $table,
      'data'            => $data,
      'conflictColumns' => $conflictColumns,
      'updateColumns'   => $updateColumns,
    ];
    return $this;
  }

  /**
   *
   * @param mixed $table
   * @param mixed $data
   * @param mixed $selector
   */
  public function &update($table,$data,$selector=null) {
    $this->queryType = self::QUERY_TYPE_UPDATE;
    $this->updateParams['table'] = $table;
    $this->updateParams['data'] = $data;
    $this->updateParams['selector'] = $selector;
    return $this;
  }

  /**
   *
   * @param mixed $table
   * @param mixed $selector
   */
  public function &delete($table,$selector=null) {
    $this->queryType = self::QUERY_TYPE_DELETE;
    $this->deleteParams['table'] = $table;
    $this->deleteParams['selector'] = $selector;
    return $this;
  }

  /**
   *
   * @param mixed $database
   */
  public  function &selectDatabase($database) {
    $this->queryType = self::QUERY_TYPE_SELECTDB;
    $this->selectDatabaseParams['database'] = $database;
    return $this;
  }

  function __toString() {
    if ($this->connection) {
      $result = $this->toString();
      // When toString() returns a parameterized array, extract the SQL string
      if (is_array($result)) {
        return $result['sqlWithParams'] ?? $result['sql'] ?? '';
      }
      return (string)$result;
    }
    throw new DbException("No connection provided. SqlQuery needs a connection provided to generate the sql.");
  }

  /**
   * Returns the SQL as a plain embedded string (values inlined, not parameterized).
   * Used when embedding this query as a subquery, CTE body, or union component.
   * For execution, use fetch() or execute() instead.
   *
   * @return string
   * @throws DbException
   */
  public function toSqlString(): string {
    if ($this->rawQuery) {
      return $this->rawQuery;
    }

    $stAdapter = $this->sqlAdapter;
    if (!$stAdapter) {
      throw new DbException("A proper database connection needs to be provided");
    }

    if ($this->queryType === self::QUERY_TYPE_SELECT) {
      return $stAdapter->getSelectStatementEmbedded($this);
    }

    // For non-SELECT types, extract the SQL string from the array result
    $result = $stAdapter->queryToString($this);
    if (is_array($result)) {
      return $result['sqlWithParams'] ?? $result['sql'] ?? '';
    }
    return (string)$result;
  }

  /**
   *
   * @param mixed $fetchAll
   * @param mixed $withAliases
   * @return mixed
   * @throws DbException
   */
  function fetch($fetchAll = true, $withAliases=true) {
    if ($this->connection) {
      $st = $this->toString();
      if (is_array($st)) {
        return $this->connection->queryStatement($st, $fetchAll, $withAliases);
      }
      return $this->connection->query($st, $fetchAll, $withAliases);
    }
    throw new DbException("No connection provided. SqlQuery needs a connection provided to convert to sql.");
  }

  /**
   *
   * @return mixed
   * @throws DbException
   */
  function execute() {
    if ($this->connection) {
      $sql = $this->toString();
      if (is_array($sql)) {
        return $this->connection->executeStatement($sql);
      } else {
        return $this->connection->execute($sql);
      }
    }
    throw new DbException("No connection provided. SqlQuery needs a connection provided to convert to sql.");
  }


}
