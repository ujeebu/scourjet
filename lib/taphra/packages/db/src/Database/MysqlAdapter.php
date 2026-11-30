<?php
namespace Taphra\Database;

use Taphra\Db\DbException;
use Taphra\Criteria;

/*

Taphra (https://github.com/taphra/taphra)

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

    $sql = "INSERT INTO " . $this->quoteTable($table) . " ";

    $fields = false;
    $valueSqlPart = "";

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
				$valueList = array_merge($valueList,$this->normaliseRow($row));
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
//        $valueList[] = $this->normaliseRow($row);
				$valueList = array_merge($valueList,$this->normaliseRow($row));
      }
      $fields = "(" . implode(",", array_map([$this, 'quoteDataColumn'], $fieldList)) . ")";
      $valueSqlPart = implode(",",$formattedValueList);
    } elseif (!isset($data[0])) {
      //single row, field list
      $valueList = $this->normaliseRow($data);
      $fields = "(" . implode(",", array_map([$this, 'quoteDataColumn'], array_keys($data))) . ")";
      $rowData = array_fill(0, count($data), '?');
      $valueSqlPart = "(" . implode(",",$rowData) . ")";
    } else {
      //single row, no field list
      $valueList = array_map([$this, 'normaliseValue'], $data);
      $rowData = array_fill(0, count($data), '?');
      $valueSqlPart = "(" . implode(",",$rowData) . ")";
    }

    $sql .= $fields ? $fields : "";
    if ($valueSqlPart) {
      $sql .= (" VALUES " . $valueSqlPart);
      $ret["sqlWithParams"] = $sql . ($addendum ? " $addendum" : "");
      $ret["values"] = $valueList;
    } else {
      throw new DbException("Database Error", "No values to insert");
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
  public function getUpsertStatement($table, array $data, array $conflictColumns, array $updateColumns, ?string $conflictWhere = null) {
    // $conflictWhere is ignored: ON DUPLICATE KEY UPDATE has no conflict target.
    $insert = $this->getInsertStatement($table, $data, '');
    $sets   = [];
    foreach ($updateColumns as $col) {
      $qc     = $this->quoteDataColumn($col);
      $sets[] = "{$qc} = VALUES({$qc})";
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
    $fieldList = $valueList = [];

    $sr  = $this->selector2Params($selector);
    $sql = "UPDATE " . $this->quoteTable($table) . " SET ";

    if (isset($data[0])) {
      if (isset($data[0][0])) {
        throw new DbException("Database Error", "Could not find fields to update in supplied data");
      } else {
        //multiple statements
        $ret = array();
        $fieldList = array_keys($data[0]);
        foreach ($data as $row) {
          $valueList[] = $this->normaliseRow($row);
        }
        $updateLine = array();
        foreach ($row as $k=>$v) {
          $updateLine[] = $this->quoteDataColumn($k) . "=?";
        }
        $ret["sqlWithParams"] = $sql . implode(",",$updateLine) . " WHERE " . $sr['sql'];
        $ret["values"] = $valueList;  // multi-row: where values appended per-execution by executeStatement
        $ret["multi"]  = true;  // one value-list per row
        return $ret;
      }
    }

    //single statement
    foreach ($data as $k=>$v) {
      $updateLine[] = $this->quoteDataColumn($k) . "=?";
      $valueList[] = $this->normaliseValue($v);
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
    $sql = "DELETE FROM " . $this->quoteTable($table) . " WHERE " . $sr['sql'];
    return ['sqlWithParams' => $sql, 'values' => $sr['values']];
  }


  /** SELECT [SQL_CALC_FOUND_ROWS] [DISTINCT] */
  protected function selectKeyword(\Taphra\SqlQuery $queryObj): string
  {
    $kw = 'SELECT';
    if ($queryObj->options("with_num_row")) {
      $kw .= ' SQL_CALC_FOUND_ROWS';
    }
    return $queryObj->getDistinct() ? $kw . ' DISTINCT' : $kw;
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

  /** USE statement for $databaseName, quoted (backticks in the name are removed). */
  public function getSelectDBStatement($databaseName){
    return "USE " . $this->quoteIdentifier(str_replace('`', '', (string) $databaseName));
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
    // Rendered from a bound Criteria (values inlined with driver quoting);
    // execution paths use selector2Params() and bind the values instead.
    return $this->connection->criteriaToString($this->criteriaFromArray($arr));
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

}
