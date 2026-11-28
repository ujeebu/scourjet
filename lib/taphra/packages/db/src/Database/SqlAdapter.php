<?php
namespace Taphra\Database;

use Taphra\DbObject;
use Taphra\DatabaseConnection;
use Taphra\Criteria;
use Taphra\CriteriaGroup;
use Taphra\SqlQuery;

/*

Taphra (http://www.taphra.com)

*/

/**
 *
 */
abstract class SqlAdapter extends DbObject  {

  protected $connection;

  /** @var \Taphra\TypeCaster|null */
  protected $typeCaster = null;

  function  __construct(DatabaseConnection $connection) {
    $this->connection = $connection;
  }

  /**
   * Attach a TypeCaster. When set, castRow() is available to the connection layer.
   * @param \Taphra\TypeCaster $caster
   * @return $this
   */
  public function setTypeCaster(\Taphra\TypeCaster $caster)
  {
      $this->typeCaster = $caster;
      return $this;
  }

  /**
   * @return \Taphra\TypeCaster|null
   */
  public function getTypeCaster()
  {
      return $this->typeCaster;
  }

  public function getSelectStatement(&$queryObj) {

  }

  /**
   * Build a SELECT SQL string with embedded values (no ? placeholders).
   * Used when embedding a query as a CTE body, union component, or subquery.
   *
   * The base implementation returns an empty string; concrete adapters override.
   *
   * @param mixed $queryObj
   * @return string
   */
  public function getSelectStatementEmbedded(&$queryObj): string
  {
      return '';
  }

  // ── Advanced query features ─────────────────────────────────────────────────

  /**
   * Build the WITH [RECURSIVE] … clause from the query's CTEs.
   *
   * Returns an empty string when the query has no CTEs.
   * Subclasses may override to change dialect (e.g. MSSQL omits RECURSIVE).
   *
   * @param  SqlQuery $queryObj
   * @return string   e.g. "WITH RECURSIVE cte AS (...), other AS (...)"
   */
  protected function buildCteClause(SqlQuery $queryObj): string
  {
      $ctes = $queryObj->getCtes();
      if (empty($ctes)) {
          return '';
      }

      $hasRecursive = false;
      $parts        = [];
      foreach ($ctes as $cte) {
          if ($cte['recursive']) {
              $hasRecursive = true;
          }
          $parts[] = $this->quoteIdentifier($cte['name']) . ' AS (' . $cte['query']->toSqlString() . ')';
      }

      $keyword = $hasRecursive ? 'WITH RECURSIVE' : 'WITH';
      return $keyword . ' ' . implode(', ', $parts);
  }

  /**
   * Return the driver-specific row-locking clause to append after ORDER BY / LIMIT.
   *
   * The base implementation returns '' (no locking), which is correct for drivers
   * that do not support row-level locks.  Override in concrete adapters.
   *
   * @param  string $mode  '' (none), 'FOR UPDATE' (exclusive), or 'SHARED'
   * @return string        e.g. 'FOR UPDATE', 'LOCK IN SHARE MODE', ''
   * @throws \Taphra\Db\DbException  When the driver does not support row-level locking.
   */
  protected function getLockSql(string $mode): string
  {
      return '';
  }

  public function getInsertStatement($table,$data,$addendum) {

  }

  /**
   * Generate an INSERT … ON CONFLICT / MERGE statement for this driver.
   *
   * @param  string   $table
   * @param  array    $data             column => value map
   * @param  string[] $conflictColumns  columns that define the unique constraint
   * @param  string[] $updateColumns    columns to overwrite on conflict
   * @return array{sqlWithParams: string, values: array}
   * @throws \Taphra\Db\DbException  When upsert is not supported by this driver.
   */
  public function getUpsertStatement($table, array $data, array $conflictColumns, array $updateColumns) {
    throw new \Taphra\Db\DbException("Upsert is not supported for this database type.");
  }

  public function getUpdateStatement($table,$data,$selector) {

  }

  public function getDeleteStatement($table,$selector) {

  }

  public function getSelectDBStatement($databaseName) {

  }

  /**
   *
   * @param <type> $field
   * @param <type> $operator
   * @param <type> $value
   */
  public function conditionToString($field,$operator,$value) {
    return $this->connection->criteriaToString(new Criteria($field, $operator, $value));
  }

  /**
   * Parameterized variant of selector2String — shared base implementation.
   * Returns ['sql' => string, 'values' => array].
   * Array and string selectors produce no bindings (embedded as-is).
   * Criteria selectors are parameterized via criteriaToParams().
   */
  protected function selector2Params($selector): array
  {
      if (is_string($selector)) {
          return ['sql' => $selector, 'values' => []];
      }
      if (is_array($selector)) {
          // Array selectors use the embedded-value path; subclasses implement criteriaArray2String.
          return ['sql' => method_exists($this, 'criteriaArray2String') ? $this->criteriaArray2String($selector) : '', 'values' => []];
      }
      if ($selector instanceof \Taphra\Criteria) {
          return $this->connection->criteriaToParams($selector);
      }
      return ['sql' => '', 'values' => []];
  }

  /**
   *
   * @param <type> $fields
   * @return <type>
   */
  protected function _formGroupByStatement($fields) {
    return is_array($fields) ? implode(",",$fields) : $fields;
  }

  /**
   *
   * @param <type> $limit
   * @param <type> $offset
   * @return <type>
   */
  protected function _formLimitStatement($limit, $offset) {
    return $offset . "," . $limit;
  }

  /**
   *
   * @param <type> $orderFields
   * @param <type> $order
   * @return <type>
   */
  protected function _formOrderStatement($orderFields) {
    $count = count($orderFields);
    $stmts = array();
    for ($i = 0; $i < $count; $i++) {
      $stmts[] = $orderFields[$i];
    }
    return implode(",", $stmts);
  }

  /**
   *
   * @param <type> $table
   * @param <type> $condition
   * @param <type> $joinType
   * @return <type>
   */
  protected function _formJoinStatement($table,$alias, $condition, $joinType) {
    $join = "";
    switch ($joinType) {
      case SqlQuery::LEFT_JOIN       : $join = "LEFT JOIN";       break;
      case SqlQuery::INNER_JOIN      : $join = "INNER JOIN";      break;
      case SqlQuery::RIGHT_JOIN      : $join = "RIGHT JOIN";      break;
      case SqlQuery::CROSS_JOIN      : $join = "CROSS JOIN";      break;
      case SqlQuery::FULL_OUTER_JOIN : $join = "FULL OUTER JOIN"; break;
    }
    if ($alias) {
      $table = "$table $alias";
    }
    // CROSS JOIN has no ON condition
    if ($joinType === SqlQuery::CROSS_JOIN) {
      return "{$join} $table";
    }
    return "{$join} $table ON $condition";
  }

  /**
   *
   * @param <type> $name
   * @param <type> $alias
   * @return <type>
   */
  protected function _formTableStatement($name, $alias) {
    return "$name $alias";
  }

  // ── Identifier quoting ──────────────────────────────────────────────────────

  /**
   * Quote a single bare identifier using the driver's quoting character.
   *
   * Subclasses override this to provide the correct character:
   *   MySQL        → backtick  `name`
   *   PostgreSQL   → double-quote  "name"
   *   SQLite       → double-quote  "name"
   *   MSSQL        → square brackets  [name]  (overridden in MssqlAdapter)
   *
   * The default (ANSI SQL) uses double-quotes.
   *
   * @param string $name A bare identifier — do NOT pass dotted or expression strings here.
   * @return string
   */
  protected function quoteIdentifier(string $name): string
  {
      return '"' . str_replace('"', '""', $name) . '"';
  }

  /**
   * Returns true when $s is a plain SQL identifier (letters, digits, underscores,
   * must start with a letter or underscore). Expressions, wildcards, and dotted
   * references all return false and should be passed through unchanged or handled
   * by quoteColumnRef().
   */
  private function isSimpleIdentifier(string $s): bool
  {
      return (bool) preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $s);
  }

  /**
   * Quote a column reference for use in a SELECT list.
   *
   * Handles three cases:
   *   - Wildcard `*`               → returned as-is
   *   - Expressions with `(` or `)` → returned as-is (COUNT(*), COALESCE(a,b), subqueries)
   *   - `table.column` notation    → each part quoted independently; `table.*` supported
   *   - Simple bare identifier     → quoted via quoteIdentifier()
   *   - Anything else              → returned as-is (CASE WHEN …, raw SQL fragments)
   *
   * @param string $name Column name or expression as received from SqlQuery::select().
   * @return string
   */
  protected function quoteColumnRef(string $name): string
  {
      if ($name === '*') {
          return '*';
      }

      // Expressions: anything containing parentheses (functions, subqueries, CASE WHEN, etc.)
      if (strpbrk($name, '()') !== false) {
          return $name;
      }

      // Dotted notation: table.column or table.*
      if (strpos($name, '.') !== false) {
          $parts = explode('.', $name, 2);
          $left  = $this->isSimpleIdentifier($parts[0]) ? $this->quoteIdentifier($parts[0]) : $parts[0];
          $right = $parts[1] === '*'
              ? '*'
              : ($this->isSimpleIdentifier($parts[1]) ? $this->quoteIdentifier($parts[1]) : $parts[1]);
          return $left . '.' . $right;
      }

      // Simple bare identifier
      if ($this->isSimpleIdentifier($name)) {
          return $this->quoteIdentifier($name);
      }

      // Raw expression without parens (CASE WHEN …, casts, etc.) — pass through
      return $name;
  }

  /**
   * Render one SELECT field (name + optional alias) for the SELECT list.
   *
   * Uses quoteColumnRef() for the column name and quoteIdentifier() for the alias
   * when the alias is a simple identifier. Non-identifier aliases (rare raw fragments)
   * are passed through unchanged.
   *
   * @param \stdClass $field Object with `name` (string) and `as` (string) properties.
   * @return string  e.g. `users`.`name` AS `author`
   */
  protected function renderSelectField(\stdClass $field): string
  {
      $name = $this->quoteColumnRef($field->name);

      if ($field->as === '') {
          return $name;
      }

      $alias = $this->isSimpleIdentifier($field->as)
          ? $this->quoteIdentifier($field->as)
          : $field->as;

      return $name . ' AS ' . $alias;
  }

  /**
   *
   * @param SqlQuery $queryObj
   */
  public function queryToString(SqlQuery &$queryObj) {

    switch($queryObj->getQueryType()) {
      case SqlQuery::QUERY_TYPE_SELECTDB :  $params = $queryObj->getSelectDatabaseParams();
                                        return $this->getSelectDBStatement($params['database']);

      case SqlQuery::QUERY_TYPE_SELECT   :  return $this->getSelectStatement($queryObj);

      case SqlQuery::QUERY_TYPE_INSERT   :  $params = $queryObj->getInsertParams();
                                        return $this->getInsertStatement($params['table'], $params['data'],$params['addendum']);

      case SqlQuery::QUERY_TYPE_UPSERT   :  $params = $queryObj->getUpsertParams();
                                        return $this->getUpsertStatement($params['table'], $params['data'], $params['conflictColumns'], $params['updateColumns']);

      case SqlQuery::QUERY_TYPE_UPDATE   :  $params   = $queryObj->getUpdateParams();
                                        $selector = $params['selector'];
                                        if ($selector === null) {
                                            $where = $queryObj->getWhereConditions();
                                            if (empty($where)) {
                                                throw new \Taphra\Db\DbException("UPDATE requires a WHERE condition — use where() or pass a selector.");
                                            }
                                            $selector = $where;
                                        }
                                        return $this->getUpdateStatement($params['table'], $params['data'], $selector);

      case SqlQuery::QUERY_TYPE_DELETE   :  $params   = $queryObj->getDeleteParams();
                                        $selector = $params['selector'];
                                        if ($selector === null) {
                                            $where = $queryObj->getWhereConditions();
                                            if (empty($where)) {
                                                throw new \Taphra\Db\DbException("DELETE requires a WHERE condition — use where() or pass a selector.");
                                            }
                                            $selector = $where;
                                        }
                                        return $this->getDeleteStatement($params['table'], $selector);
    }

    return "";
  }

}
