<?php
namespace Taphra\Database;

use Taphra\DbObject;
use Taphra\DatabaseConnection;
use Taphra\Criteria;
use Taphra\CriteriaGroup;
use Taphra\SqlQuery;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 *
 */
abstract class SqlAdapter extends DbObject  {

  protected $connection;

  /** @var \Taphra\TypeCaster|null */
  protected $typeCaster = null;

  /** Bind the adapter to the connection it builds SQL for. */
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

  /**
   * Build a parameterized SELECT statement.
   * Returns ['sqlWithParams' => string, 'values' => array]: every value,
   * including those of sub-queries, CTE bodies and set operations, is a
   * '?' placeholder; the values are listed in placeholder order.
   *
   * @param SqlQuery $queryObj
   * @return array{sqlWithParams: string, values: array}
   */
  public function getSelectStatement(&$queryObj) {
    $values = [];

    // CTE prefix comes first in the text, so its values come first too.
    $cte = $this->buildCteParams($queryObj);
    $values = array_merge($values, $cte['values']);

    // Fields: columns, sub-query columns, raw expressions, window functions
    $fields = [];
    foreach ($queryObj->getSelectFields() as $field) {
      if (!empty($field->query)) {
        $sub      = $this->subqueryParams($field->query);
        $fields[] = '(' . $sub['sql'] . ')' . ($field->as !== '' ? ' AS ' . $this->quoteIdentifier($field->as) : '');
        $values   = array_merge($values, $sub['values']);
      } else {
        $fields[] = $this->renderSelectField($field);
      }
    }
    foreach ($queryObj->getRawSelectFragments() as $frag) {
      $fields[] = $frag->sql;
      $values   = array_merge($values, array_values($frag->bindings));
    }
    foreach ($queryObj->getWindowSelects() as $w) {
      $fields[] = $w['expr'] . ' ' . $w['over']->toSql() . ' AS ' . $this->quoteIdentifier($w['alias']);
    }
    $fieldsSql = empty($fields) ? '*' : implode(',', $fields);

    // FROM (sub-queries bound) and joins
    $tables = [];
    foreach ($queryObj->getFromTables() as $table) {
      if (!empty($table->query)) {
        $sub      = $this->subqueryParams($table->query);
        $name     = '(' . $sub['sql'] . ')' . (($table->querySuffix ?? '') !== '' ? ' ' . $table->querySuffix : '');
        $values   = array_merge($values, $sub['values']);
        $tables[] = $this->_formTableStatement($name, $table->alias);
      } else {
        $tables[] = $this->_formTableStatement($table->name, $table->alias);
      }
    }
    $joins = $queryObj->getJoins();
    if (count($joins)) {
      $tableJoins = [];
      $firstJoin  = null;
      foreach ($joins as $join) {
        if ($firstJoin === null) { $firstJoin = $join; }
        $target = $join->table2;
        if ($target instanceof SqlQuery) {
          $sub    = $this->subqueryParams($target);
          $target = '(' . $sub['sql'] . ')';
          $values = array_merge($values, $sub['values']);
        }
        $tableJoins[] = $this->_formJoinStatement($target, $join->alias, $join->condition, $join->joinType);
      }
      if (empty($tables) && $firstJoin !== null) {
        $tables[] = $this->_formTableStatement($firstJoin->table1->name, $firstJoin->table1->alias);
      }
      $last = count($tables) - 1;
      $tables[$last] .= ' ' . implode("\n", $tableJoins);
    }
    $tableSql = implode(',', $tables);

    // WHERE: Criteria (bound) + raw fragments
    $whereSql = '';
    $where    = $queryObj->getWhereConditions();
    if (!empty($where) && count($where) > 0) {
      $wr       = $this->connection->criteriaToParams($where);
      $whereSql = $wr['sql'];
      $values   = array_merge($values, $wr['values']);
    }
    foreach ($queryObj->getRawWhereFragments() as $frag) {
      $whereSql = $whereSql !== '' ? $whereSql . ' AND ' . $frag->sql : $frag->sql;
      $values   = array_merge($values, array_values($frag->bindings));
    }

    $groupBySql = '';
    $groupBy    = $queryObj->getGroupByFields();
    if (!empty($groupBy) && count($groupBy) > 0) {
      $groupBySql = $this->_formGroupByStatement($groupBy);
    }

    $havingSql = '';
    $having    = $queryObj->getHavingExpressions();
    if (!empty($having) && count($having) > 0) {
      $hr        = $this->connection->criteriaToParams($having);
      $havingSql = $hr['sql'];
      $values    = array_merge($values, $hr['values']);
    }
    foreach ($queryObj->getRawHavingFragments() as $frag) {
      $havingSql = $havingSql !== '' ? $havingSql . ' AND ' . $frag->sql : $frag->sql;
      $values    = array_merge($values, array_values($frag->bindings));
    }

    $orderSql = '';
    $orderBy  = $queryObj->getOrderBy();
    if (!empty($orderBy) && count($orderBy) > 0) {
      $orderSql = $this->_formOrderStatement($orderBy);
    }
    foreach ($queryObj->getRawOrderFragments() as $frag) {
      $orderSql = $orderSql !== '' ? $orderSql . ', ' . $frag->sql : $frag->sql;
      $values   = array_merge($values, array_values($frag->bindings));
    }

    $statement = $this->selectKeyword($queryObj) . ' ' . $fieldsSql . ' FROM ' . $tableSql;
    if ($whereSql !== '')   $statement .= ' WHERE '    . $whereSql;
    if ($groupBySql !== '') $statement .= ' GROUP BY ' . $groupBySql;
    if ($havingSql !== '')  $statement .= ' HAVING '   . $havingSql;
    if ($orderSql !== '')   $statement .= ' ORDER BY ' . $orderSql;
    $statement .= $this->limitClause($queryObj, $orderSql !== '');

    // Set operations: operands bound, in order
    foreach ($queryObj->getUnions() as $u) {
      $keyword    = isset($u['type']) ? $u['type'] : ($u['all'] ? 'UNION ALL' : 'UNION');
      $op         = $this->setOperandParams($u['query']);
      $statement .= ' ' . $keyword . ' ' . $op['sql'];
      $values     = array_merge($values, $op['values']);
    }

    $lockSql = $this->getLockSql($queryObj->getLockMode());
    if ($lockSql !== '') $statement .= ' ' . $lockSql;

    if ($cte['sql'] !== '') $statement = $cte['sql'] . ' ' . $statement;

    return ['sqlWithParams' => $statement, 'values' => $values];
  }

  /** "SELECT" plus modifiers (DISTINCT; MySQL adds SQL_CALC_FOUND_ROWS). */
  protected function selectKeyword(SqlQuery $queryObj): string
  {
    return $queryObj->getDistinct() ? 'SELECT DISTINCT' : 'SELECT';
  }

  /** The LIMIT / OFFSET clause with its leading space, or ''. */
  protected function limitClause(SqlQuery $queryObj, bool $hasOrder): string
  {
    if (!$queryObj->getLimit()) {
      return '';
    }
    $sql = $this->_formLimitStatement($queryObj->getLimit(), $queryObj->getOffset());
    return $sql !== '' ? ' LIMIT ' . $sql : '';
  }

  /**
   * SQL with placeholders and the values of a sub-query.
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
      $st = $this->getSelectStatement($queryObj);
      if (!is_array($st)) {
          return (string) $st;
      }
      $sql    = $st['sqlWithParams'] ?? $st['sql'] ?? '';
      $values = $st['values'] ?? [];
      if (empty($values) || !is_array($values)) {
          return $sql;
      }
      // Inline the bound values with the driver's own literal quoting.
      return $this->connection->interpolate($sql, $values);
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
      $r = $this->buildCteParams($queryObj);
      return $r['values'] ? $this->connection->interpolate($r['sql'], $r['values']) : $r['sql'];
  }

  /**
   * The WITH clause with placeholders and the CTE bodies' values in order.
   *
   * @return array{sql: string, values: array}
   */
  protected function buildCteParams(SqlQuery $queryObj): array
  {
      $ctes = $queryObj->getCtes();
      if (empty($ctes)) {
          return ['sql' => '', 'values' => []];
      }

      $hasRecursive = false;
      $parts        = [];
      $values       = [];
      foreach ($ctes as $cte) {
          if ($cte['recursive']) {
              $hasRecursive = true;
          }
          $sub     = $this->subqueryParams($cte['query']);
          $parts[] = $this->quoteIdentifier($cte['name']) . ' AS (' . $sub['sql'] . ')';
          $values  = array_merge($values, $sub['values']);
      }

      return ['sql' => $this->cteKeyword($hasRecursive) . ' ' . implode(', ', $parts), 'values' => $values];
  }

  /** WITH or WITH RECURSIVE (MSSQL has no RECURSIVE keyword). */
  protected function cteKeyword(bool $recursive): string
  {
      return $recursive ? 'WITH RECURSIVE' : 'WITH';
  }

  /**
   * The right-hand query of UNION / INTERSECT / EXCEPT, with its values.
   * Parenthesised by default (keeps its own ORDER BY / LIMIT); SQLite does
   * not accept a parenthesised compound member and overrides this.
   *
   * @return array{sql: string, values: array}
   */
  protected function setOperandParams(SqlQuery $query): array
  {
      $sub = $this->subqueryParams($query);
      return ['sql' => '(' . $sub['sql'] . ')', 'values' => $sub['values']];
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

  /**
   * Values that reach a placeholder must be scalars: PHP arrays are stored as
   * JSON text (json/jsonb columns). Applied when the statement is built so that
   * SqlDatabaseConnection::executeStatement() can still tell "one row of values"
   * apart from "one array per row".
   */
  protected function normaliseValue(mixed $v): mixed
  {
      return is_array($v) ? json_encode($v) : $v;
  }

  /** @param array $row  associative or list; returns a positional list of normalised values */
  protected function normaliseRow(array $row): array
  {
      return array_map([$this, 'normaliseValue'], array_values($row));
  }

  /**
   * Build the INSERT for one row (a column => value map) or a list of rows,
   * with every value a '?' placeholder; $addendum is raw SQL appended to it.
   * Returns ['sqlWithParams' => string, 'values' => array]. The base class
   * returns null: each driver adapter overrides it.
   */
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
  public function getUpsertStatement($table, array $data, array $conflictColumns, array $updateColumns, ?string $conflictWhere = null) {
    throw new \Taphra\Db\DbException("Upsert is not supported for this database type.");
  }

  /**
   * Build the UPDATE that sets $data on the rows matching $selector (a
   * Criteria, a column => value array or a raw SQL string), with the values
   * bound. The base class returns null: each driver adapter overrides it.
   */
  public function getUpdateStatement($table,$data,$selector) {

  }

  /**
   * Build the DELETE for the rows matching $selector, with the values bound.
   * The base class returns null: each driver adapter overrides it.
   */
  public function getDeleteStatement($table,$selector) {

  }

  /**
   * Build the statement that switches database (USE on MySQL). The base class
   * returns null: each driver adapter overrides it.
   */
  public function getSelectDBStatement($databaseName) {

  }

  /**
   * Parameterized variant of selector2String — shared base implementation.
   * Returns ['sql' => string, 'values' => array].
   * Array and string selectors produce no bindings (embedded as-is).
   * Criteria selectors are parameterized via criteriaToParams().
   */
  protected function selector2Params($selector): array
  {
      if (is_array($selector)) {
          $selector = $this->criteriaFromArray($selector);
      }
      if (is_string($selector)) {
          // A string selector is raw SQL written by the developer.
          $r = ['sql' => trim($selector), 'values' => []];
      } elseif ($selector instanceof \Taphra\Criteria) {
          $r = $this->connection->criteriaToParams($selector);
      } else {
          $r = ['sql' => '', 'values' => []];
      }
      if (trim((string) $r['sql']) === '') {
          // Never render "UPDATE t SET ... WHERE " / "DELETE FROM t WHERE ".
          throw new \Taphra\Db\DbException('UPDATE/DELETE requires a WHERE condition.');
      }
      return $r;
  }

  /**
   * Turn an array selector into a bound Criteria.
   *
   *   ['id' => 5]               → "id" = ?            (5 bound)
   *   ['id' => '=5']            → "id" = ?            ('5' bound; the legacy "=value" form)
   *   ['status !=' => 'draft']  → "status" != ?
   *   ['id' => [1, 2]]          → "id" IN (?, ?)
   *   ['deleted_at' => null]    → "deleted_at" IS NULL
   *   [0 => new Criteria(...)]  → nested Criteria (other integer keys are rejected)
   *
   * Keys must be column names (table.column allowed); values are never SQL.
   */
  protected function criteriaFromArray(array $arr): Criteria
  {
      $c = new Criteria();
      foreach ($arr as $k => $v) {
          if (is_int($k)) {
              // Integer keys may only carry a nested Criteria (a string there
              // used to be raw SQL: update([0 => '1=1'], ...) rewrote every row).
              if ($v instanceof Criteria) {
                  $c->add($v);
                  continue;
              }
              throw new \Taphra\Db\DbException('Invalid condition', 'Condition arrays need column-name keys; pass raw SQL as a string condition or a Criteria');
          }

          $field = trim(preg_replace('/\s+/', ' ', (string) $k));
          $op    = null;
          if (preg_match('/^(.*?)\s*(<=>|!=|<>|>=|<=|==|=|>|<| NOT LIKE| LIKE| NOT IN| IN)$/i', $field, $m)
              && \Taphra\DatabaseConnection::isValidIdentifier(trim($m[1]))) {
              $field = trim($m[1]);
              $op    = strtoupper(trim($m[2]));
          }
          \Taphra\DatabaseConnection::assertIdentifier($field);

          if ($op === null) {
              if (is_string($v) && strlen($v) > 0 && $v[0] === '=') {
                  // Legacy "=value" form: equality only, the rest is a bound value.
                  $v = ltrim(substr($v, 1), ' ');
                  if (strlen($v) >= 2 && $v[0] === "'" && substr($v, -1) === "'") {
                      $v = str_replace("''", "'", substr($v, 1, -1));
                  }
              }
              $op = $v === null ? 'IS NULL' : (is_array($v) ? 'IN' : '=');
          }

          $c->add($this->quoteColumnRefStrict($field), $op, $v);
      }
      return $c;
  }

  /** Quote a validated column reference (table.column allowed), part by part. */
  protected function quoteColumnRefStrict(string $name): string
  {
      \Taphra\DatabaseConnection::assertIdentifier($name);
      return implode('.', array_map([$this, 'quoteIdentifier'], explode('.', $name)));
  }

  /**
   * Quote a column name used as an INSERT/UPDATE/upsert key. Any name the
   * driver can quote is accepted, but quote characters, control characters
   * and empty names are rejected so a data key can never carry SQL.
   */
  protected function quoteDataColumn($name): string
  {
      $name = (string) $name;
      if ($name === '' || preg_match('/[\x00-\x1f"`\[\]]/', $name)) {
          throw new \Taphra\Db\DbException('Invalid column name', "Invalid column name '" . addcslashes($name, "\0..\37") . "' in data");
      }
      return $this->quoteIdentifier($name);
  }

  /** Quote a table name (schema.table allowed), part by part. */
  protected function quoteTable($name): string
  {
      $parts = explode('.', (string) $name);
      foreach ($parts as $p) {
          if ($p === '' || preg_match('/[\x00-\x1f"`\[\]]/', $p)) {
              throw new \Taphra\Db\DbException('Invalid table name', "Invalid table name '{$name}'");
          }
      }
      return implode('.', array_map([$this, 'quoteIdentifier'], $parts));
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
    return max(0, (int) $offset) . "," . max(0, (int) $limit);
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
  /** Whether this dialect supports a RETURNING clause on writes. */
  public function supportsReturning(): bool { return false; }

  /**
   * Append RETURNING to a rendered write statement, or throw when the dialect
   * cannot honour it (so a caller never silently gets no rows back).
   */
  protected function applyReturning(mixed $stmt, SqlQuery $queryObj): mixed
  {
      $cols = $queryObj->getReturning();
      if (empty($cols)) {
          return $stmt;
      }
      if (!$this->supportsReturning()) {
          throw new \Taphra\Db\DbException('RETURNING is not supported by ' . static::class);
      }
      $list   = $cols === ['*'] ? '*' : implode(', ', array_map([$this, 'quoteIdentifier'], $cols));
      $clause = ' RETURNING ' . $list;
      if (is_array($stmt)) {
          $key = (isset($stmt['sqlWithParams']) && $stmt['sqlWithParams'] !== '') ? 'sqlWithParams' : 'sql';
          $stmt[$key] .= $clause;
          return $stmt;
      }
      return $stmt . $clause;
  }

  /**
   * Build the statement for the query's type: select database, SELECT,
   * INSERT, upsert, UPDATE or DELETE. Write statements get a RETURNING clause
   * when returning() was set. Returns ['sqlWithParams' => ..., 'values' => [...]]
   * for statements with bound values, a SQL string for the others, and '' for
   * an unknown query type.
   *
   * @throws \Taphra\Db\DbException  On an UPDATE or DELETE with neither a
   *                                 selector nor a where() condition, or when
   *                                 the driver cannot build the statement.
   */
  public function queryToString(SqlQuery &$queryObj) {

    switch($queryObj->getQueryType()) {
      case SqlQuery::QUERY_TYPE_SELECTDB :  $params = $queryObj->getSelectDatabaseParams();
                                        return $this->getSelectDBStatement($params['database']);

      case SqlQuery::QUERY_TYPE_SELECT   :  return $this->getSelectStatement($queryObj);

      case SqlQuery::QUERY_TYPE_INSERT   :  $params = $queryObj->getInsertParams();
                                        $stmt   = $this->getInsertStatement($params['table'], $params['data'],$params['addendum']);
                                        return $this->applyReturning($stmt, $queryObj);

      case SqlQuery::QUERY_TYPE_UPSERT   :  $params = $queryObj->getUpsertParams();
                                        $stmt   = $this->getUpsertStatement($params['table'], $params['data'], $params['conflictColumns'], $params['updateColumns'], $params['conflictWhere'] ?? null);
                                        return $this->applyReturning($stmt, $queryObj);

      case SqlQuery::QUERY_TYPE_UPDATE   :  $params   = $queryObj->getUpdateParams();
                                        $selector = $params['selector'];
                                        if ($selector === null) {
                                            $where = $queryObj->getWhereConditions();
                                            if (empty($where)) {
                                                throw new \Taphra\Db\DbException("UPDATE requires a WHERE condition — use where() or pass a selector.");
                                            }
                                            $selector = $where;
                                        }
                                        $stmt = $this->getUpdateStatement($params['table'], $params['data'], $selector);
                                        return $this->applyReturning($stmt, $queryObj);

      case SqlQuery::QUERY_TYPE_DELETE   :  $params   = $queryObj->getDeleteParams();
                                        $selector = $params['selector'];
                                        if ($selector === null) {
                                            $where = $queryObj->getWhereConditions();
                                            if (empty($where)) {
                                                throw new \Taphra\Db\DbException("DELETE requires a WHERE condition — use where() or pass a selector.");
                                            }
                                            $selector = $where;
                                        }
                                        $stmt = $this->getDeleteStatement($params['table'], $selector);
                                        return $this->applyReturning($stmt, $queryObj);
    }

    return "";
  }

}
