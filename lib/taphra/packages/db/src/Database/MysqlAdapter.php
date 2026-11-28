<?php
namespace Taphra\Database;

use Taphra\TaphraException;
use Taphra\Criteria;
use Taphra\Logger;

/*

Taphra (http://www.taphra.com)

*/

class MysqlAdapter extends SqlAdapter {

  /**
   * MySQL quotes identifiers with backticks.
   */
  protected function quoteIdentifier(string $name): string
  {
      return '`' . str_replace('`', '``', $name) . '`';
  }

  /**
   * the mysql implementation of getInsertStatement..
   *
   * Returns parameterized sql in "sqlWithParams" in case of multiple rows
   * and in "sql" in the case of one row.
   *
   * @param <type> $table
   * @param <type> $data
   * @param <type> $addendum
   */
  function getInsertStatement($table,$data,$addendum) {

    $ret = array();
    $ret["sqlWithParams"] = $ret["values"] = "";
    $fieldList = $valueList = false;
    $multiple = false;

    $sql = "INSERT INTO `$table` ";

    $fields = false;
    $valueSqlPart = "";

//    $data = isset($data[0]) ? $data : array($data);

    //multiple rows, no field list
    if (isset($data[0][0])) {
      $multiple = true;
      $fields = false;
      $valueList = array();
      $numFields = count($data[0]);
      foreach ($data as $row) {
        $rowData = array();
        $rowData = array_fill(0, $numFields, '?');
        $formattedValueList[] = "(" . implode(",",$rowData) . ")";
				$valueList = array_merge($valueList,array_values($row));
      }
      $valueSqlPart = implode(",",$formattedValueList);
    } elseif (isset($data[0]) && is_array($data[0])) {
      //multiple rows,field list
      $multiple = true;
      $fieldList = array_keys($data[0]);
			$valueList = array();
			$numFields = count($data[0]);
      foreach($data as $row){
        $rowData = array();
        $rowData = array_fill(0, $numFields, '?');
        $formattedValueList[] = "(" . implode(",",$rowData) . ")";
//        $valueList[] = array_values($row);
				$valueList = array_merge($valueList,array_values($row));
      }
      $fields = "(`" . implode("`,`",$fieldList) . "`)";
      $valueSqlPart = implode(",",$formattedValueList);
    } elseif (!isset($data[0])) {
      //single row, field list
      $valueList = array_values($data);
      $fields = "(`" . implode("`,`",array_keys($data)) . "`)";
      $rowData = array_fill(0, count($data), '?');
      $valueSqlPart = "(" . implode(",",$rowData) . ")";
    } else {
      //single row, no field list
      $valueList = $data;
      $rowData = array_fill(0, count($data), '?');
      $valueSqlPart = "(" . implode(",",$rowData) . ")";
    }

    $sql .= $fields ? $fields : "";
    if ($valueSqlPart) {
      $sql .= (" VALUES " . $valueSqlPart);
      $ret["sqlWithParams"] = $sql . ($addendum ? " $addendum" : "");
      $ret["values"] = $valueList;
    } else {
      throw new TaphraException("database Error","No values to insert");
    }

    return $ret;
  }

  /**
   * MySQL upsert via INSERT … ON DUPLICATE KEY UPDATE.
   *
   * MySQL resolves conflicts via any unique or primary-key index on the table,
   * so $conflictColumns is not needed in the SQL.  The VALUES() function
   * references the value that was attempted in the INSERT.
   *
   * @param string   $table
   * @param array    $data
   * @param string[] $conflictColumns  (unused for MySQL)
   * @param string[] $updateColumns
   * @return array{sqlWithParams: string, values: array}
   */
  public function getUpsertStatement($table, array $data, array $conflictColumns, array $updateColumns) {
    $insert = $this->getInsertStatement($table, $data, '');
    $sets   = [];
    foreach ($updateColumns as $col) {
      $sets[] = "`{$col}` = VALUES(`{$col}`)";
    }
    $addendum = 'ON DUPLICATE KEY UPDATE ' . implode(', ', $sets);
    $insert['sqlWithParams'] .= ' ' . $addendum;
    return $insert;
  }

  /**
   *
   * the mysql implementation of getUpdateStatement..
   *
   * Returns parameterized sql in "sqlWithParams" in case of multiple rows
   * and in "sql" in the case of one row.
   *
   * @param string $table
   * @param array $data
   * @param Mixed $selector (Criteria object | string | array)
   *
   */
  function getUpdateStatement($table,$data,$selector) {
    $ret = array();
    $ret["sql"] = $ret["fields"] = $ret["values"] = "";
    $fieldList = $valueList = false;

    $sr  = $this->selector2Params($selector);
    $sql = "UPDATE `$table` SET ";

    if (isset($data[0])) {
      if (isset($data[0][0])) {
        throw new TaphraException("Could not find fields to update in supplied data");
      } else {
        //multiple statements
        $ret = array();
        $fieldList = array_keys($data[0]);
        foreach ($data as $row) {
          $valueList[] = array_values($row);
        }
        $updateLine = array();
        foreach ($row as $k=>$v) {
          $updateLine[] = "`$k`=?";
        }
        $ret["sqlWithParams"] = $sql . implode(",",$updateLine) . " WHERE " . $sr['sql'];
        $ret["values"] = $valueList;  // multi-row: where values appended per-execution by executeStatement
        return $ret;
      }
    }

    //single statement
    foreach ($data as $k=>$v) {
      $updateLine[] = "`$k`=?";
      $valueList[] = $v;
    }
    $sql .= implode(",",$updateLine) . " WHERE " . $sr['sql'];
    $ret["sqlWithParams"] = $sql;
    $ret["values"] = array_merge($valueList, $sr['values']);

    return $ret;
  }

  /**
   *
   * @param <type> $table
   * @param <type> $selector
   */
  function getDeleteStatement($table,$selector) {
    $sr  = $this->selector2Params($selector);
    $sql = "DELETE FROM `$table` WHERE " . $sr['sql'];
    return ['sqlWithParams' => $sql, 'values' => $sr['values']];
  }


  /**
   * Build a SELECT statement with embedded values (used for subquery/CTE/union embedding).
   * Returns a plain SQL string — values from Criteria conditions are escaped and inlined.
   *
   * @param mixed $queryObj
   * @return string
   */
  public function getSelectStatementEmbedded(&$queryObj): string {
    $querySql = "SELECT";

    if ($queryObj->options("with_num_row")) {
      $querySql .= " SQL_CALC_FOUND_ROWS";
    }
    if ($queryObj->getDistinct()) {
      $querySql .= " DISTINCT";
    }

    $fields = [];
    foreach ($queryObj->getSelectFields() as $field) {
      $fields[] = $this->renderSelectField($field);
    }
    foreach ($queryObj->getRawSelectFragments() as $frag) {
      $fields[] = $frag->sql;
    }
    foreach ($queryObj->getWindowSelects() as $w) {
      $fields[] = $w['expr'] . ' ' . $w['over']->toSql() . ' AS ' . $this->quoteIdentifier($w['alias']);
    }
    $fieldsSql = empty($fields) ? '*' : implode(',', $fields);

    $tables = [];
    foreach ($queryObj->getFromTables() as $table) {
      $tables[] = $this->_formTableStatement($table->name, $table->alias);
    }
    if (count($queryObj->getJoins())) {
      $tableJoins = [];
      $_joins = $queryObj->getJoins();
      foreach ($_joins as $join) {
        $tableJoins[] = $this->_formJoinStatement($join->table2, $join->alias, $join->condition, $join->joinType);
      }
      if (empty($tables)) {
        $tables[] = $this->_formTableStatement($join->table1->name, $join->table1->alias);
      }
      $last = count($tables) - 1;
      $tables[$last] .= ' ' . implode("\n", $tableJoins);
    }
    $tableSql = implode(",", $tables);

    $whereSql = "";
    $_whereConditions = $queryObj->getWhereConditions();
    if (count($_whereConditions) > 0) {
      $whereSql = $this->connection->criteriaToString($_whereConditions);
    }
    foreach ($queryObj->getRawWhereFragments() as $frag) {
      $whereSql = $whereSql !== '' ? $whereSql . ' AND ' . $frag->sql : $frag->sql;
    }

    $groupBySql = "";
    $_groupByFields = $queryObj->getGroupByFields();
    if (count($_groupByFields) > 0) {
      $groupBySql = $this->_formGroupByStatement($_groupByFields);
    }

    $havingSql = "";
    $_havingExpressions = $queryObj->getHavingExpressions();
    if (count($_havingExpressions) > 0) {
      $havingSql = $this->connection->criteriaToString($_havingExpressions);
    }
    foreach ($queryObj->getRawHavingFragments() as $frag) {
      $havingSql = $havingSql !== '' ? $havingSql . ' AND ' . $frag->sql : $frag->sql;
    }

    $orderSql = "";
    if (count($queryObj->getOrderBy()) > 0) {
      $orderSql = $this->_formOrderStatement($queryObj->getOrderBy());
    }

    $limitSql = "";
    if ($queryObj->getLimit()) {
      $limitSql = $this->_formLimitStatement($queryObj->getLimit(), $queryObj->getOffset());
    }

    $statement = $querySql . " " . $fieldsSql . " FROM " . $tableSql;
    if ($whereSql != "")    $statement .= " WHERE "    . $whereSql;
    if ($groupBySql != "")  $statement .= " GROUP BY " . $groupBySql;
    if ($havingSql != "")   $statement .= " HAVING "   . $havingSql;
    if ($orderSql != "")    $statement .= " ORDER BY " . $orderSql;
    if ($limitSql != "")    $statement .= " LIMIT "    . $limitSql;

    foreach ($queryObj->getUnions() as $u) {
      $keyword   = isset($u['type']) ? $u['type'] : ($u['all'] ? 'UNION ALL' : 'UNION');
      $statement .= ' ' . $keyword . ' (' . $u['query']->toSqlString() . ')';
    }

    $lockSql = $this->getLockSql($queryObj->getLockMode());
    if ($lockSql !== '') $statement .= ' ' . $lockSql;

    $cteSql = $this->buildCteClause($queryObj);
    if ($cteSql !== '') $statement = $cteSql . ' ' . $statement;

    return $statement;
  }

  /**
   * Build a parameterized SELECT statement.
   * Returns ['sqlWithParams' => string, 'values' => array].
   *
   * @param mixed $queryObj
   * @return array{sqlWithParams: string, values: array}
   */
  public function getSelectStatement(&$queryObj) {
    $querySql = "SELECT";

    if ($queryObj->options("with_num_row")) {
      $querySql .= " SQL_CALC_FOUND_ROWS";
    }
    if ($queryObj->getDistinct()) {
      $querySql .= " DISTINCT";
    }

    // FIELDS — regular, raw, and window selects
    $fields       = [];
    $selectValues = [];
    foreach ($queryObj->getSelectFields() as $field) {
      $fields[] = $this->renderSelectField($field);
    }
    foreach ($queryObj->getRawSelectFragments() as $frag) {
      $fields[]       = $frag->sql;
      $selectValues   = array_merge($selectValues, $frag->bindings);
    }
    foreach ($queryObj->getWindowSelects() as $w) {
      $fields[] = $w['expr'] . ' ' . $w['over']->toSql() . ' AS ' . $this->quoteIdentifier($w['alias']);
    }
    $fieldsSql = empty($fields) ? '*' : implode(',', $fields);

    // FROM and Joins
    $tables = [];
    foreach ($queryObj->getFromTables() as $table) {
      $tables[] = $this->_formTableStatement($table->name, $table->alias);
    }
    if (count($queryObj->getJoins())) {
      $tableJoins = [];
      $_joins = $queryObj->getJoins();
      foreach ($_joins as $join) {
        $tableJoins[] = $this->_formJoinStatement($join->table2, $join->alias, $join->condition, $join->joinType);
      }
      if (empty($tables)) {
        $tables[] = $this->_formTableStatement($join->table1->name, $join->table1->alias);
      }
      $last = count($tables) - 1;
      $tables[$last] .= ' ' . implode("\n", $tableJoins);
    }
    $tableSql = implode(",", $tables);

    // WHERE — Criteria params + raw fragments
    $whereSql    = "";
    $whereValues = [];
    $_whereConditions = $queryObj->getWhereConditions();
    if (count($_whereConditions) > 0) {
      $wr          = $this->connection->criteriaToParams($_whereConditions);
      $whereSql    = $wr['sql'];
      $whereValues = $wr['values'];
    }
    foreach ($queryObj->getRawWhereFragments() as $frag) {
      $whereSql    = $whereSql !== '' ? $whereSql . ' AND ' . $frag->sql : $frag->sql;
      $whereValues = array_merge($whereValues, $frag->bindings);
    }

    // GROUP BY
    $groupBySql = "";
    if (count($queryObj->getGroupByFields()) > 0) {
      $groupBySql = $this->_formGroupByStatement($queryObj->getGroupByFields());
    }

    // HAVING — Criteria params + raw fragments
    $havingSql    = "";
    $havingValues = [];
    $_havingExpressions = $queryObj->getHavingExpressions();
    if (count($_havingExpressions) > 0) {
      $hr           = $this->connection->criteriaToParams($_havingExpressions);
      $havingSql    = $hr['sql'];
      $havingValues = $hr['values'];
    }
    foreach ($queryObj->getRawHavingFragments() as $frag) {
      $havingSql    = $havingSql !== '' ? $havingSql . ' AND ' . $frag->sql : $frag->sql;
      $havingValues = array_merge($havingValues, $frag->bindings);
    }

    // ORDER BY
    $orderSql = "";
    if (count($queryObj->getOrderBy()) > 0) {
      $orderSql = $this->_formOrderStatement($queryObj->getOrderBy());
    }

    // LIMIT
    $limitSql = "";
    if ($queryObj->getLimit()) {
      $limitSql = $this->_formLimitStatement($queryObj->getLimit(), $queryObj->getOffset());
    }

    // Assemble
    $statement = $querySql . " " . $fieldsSql . " FROM " . $tableSql;
    if ($whereSql != "")    $statement .= " WHERE "    . $whereSql;
    if ($groupBySql != "")  $statement .= " GROUP BY " . $groupBySql;
    if ($havingSql != "")   $statement .= " HAVING "   . $havingSql;
    if ($orderSql != "")    $statement .= " ORDER BY " . $orderSql;
    if ($limitSql != "")    $statement .= " LIMIT "    . $limitSql;

    // Set operations — subqueries embedded as strings
    foreach ($queryObj->getUnions() as $u) {
      $keyword   = isset($u['type']) ? $u['type'] : ($u['all'] ? 'UNION ALL' : 'UNION');
      $statement .= ' ' . $keyword . ' (' . $u['query']->toSqlString() . ')';
    }

    // Row-level lock
    $lockSql = $this->getLockSql($queryObj->getLockMode());
    if ($lockSql !== '') $statement .= ' ' . $lockSql;

    // CTE prefix
    $cteSql = $this->buildCteClause($queryObj);
    if ($cteSql !== '') $statement = $cteSql . ' ' . $statement;

    $allValues = array_merge($selectValues, $whereValues, $havingValues);
    return ['sqlWithParams' => $statement, 'values' => $allValues];
  }

  /**
   * MySQL row locking.
   * @param  string $mode  '' | 'FOR UPDATE' | 'SHARED'
   * @return string
   */
  protected function getLockSql(string $mode): string
  {
    if ($mode === 'FOR UPDATE') { return 'FOR UPDATE'; }
    if ($mode === 'SHARED')     { return 'LOCK IN SHARE MODE'; }
    return '';
  }

  public function getSelectDBStatement($databaseName){
    return "USE `$databaseName`";
  }

  /**
   * Converts an array of conditions to a
   * where clause. Operator is expected
   *
   * expects ("col"=>"<op> value") OR  ("col <op>"=>"value")
   *
   * @param mixed $arr
   */
  protected function criteriaArray2String($arr) {
    $text = "";
    foreach($arr as $k=>$a) {
      $text .= "{$k}{$a}";
    }
    return $text;
  }

  /**
   *
   * @param mixed $selector
   */
  protected function selector2String($selector) {
    if (is_string($selector)) {
      return $selector;
    }

    if (is_array($selector)) {
      return $this->criteriaArray2String($selector);
    } elseif($selector instanceof Criteria) {
      return $this->connection->criteriaToString($selector);
    }

    $ser = serialize($selector);
    $this->log('selector object given [' . $ser . '] is invalid.', 'error', 'db');

    return "";
  }

  /**
   *
   * @param <type> $field
   * @param <type> $operator
   * @param <type> $value
   * @return string
   */
  public function conditionToString($field,$operator,$value) {
    $fieldParts = explode(".", $field);
    foreach($fieldParts as &$fp) {
      $fp = "`$fp`";
    }
    $field = implode(".",$fieldParts);

    return "$field $operator $value";
  }



}
