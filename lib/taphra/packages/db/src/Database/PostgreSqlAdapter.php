<?php
namespace Taphra\Database;

use Taphra\TaphraException;
use Taphra\Criteria;

/**
 * PostgreSQL SQL generation adapter.
 *
 * Differences from MysqlAdapter:
 *  - Identifiers quoted with double-quotes ("table"."field") not backticks
 *  - LIMIT uses standard SQL syntax: LIMIT n OFFSET m
 *  - No SQL_CALC_FOUND_ROWS (MySQL-only hint)
 *  - getSelectDBStatement() emits SET search_path instead of USE
 */
class PostgreSqlAdapter extends SqlAdapter
{
    /**
     * @param string $table
     * @param array  $data
     * @param string $addendum  e.g. 'ON CONFLICT (id) DO UPDATE SET ...'
     * @return array{sqlWithParams: string, values: array}
     */
    public function getInsertStatement($table, $data, $addendum)
    {
        $ret          = ['sqlWithParams' => '', 'values' => ''];
        $fields       = false;
        $valueList    = false;
        $valueSqlPart = '';

        $sql = 'INSERT INTO "' . $table . '" ';

        if (isset($data[0][0])) {
            // Multiple rows, no field list
            $valueList         = [];
            $numFields         = count($data[0]);
            $formattedValueList = [];
            foreach ($data as $row) {
                $formattedValueList[] = '(' . implode(',', array_fill(0, $numFields, '?')) . ')';
                $valueList = array_merge($valueList, array_values($row));
            }
            $valueSqlPart = implode(',', $formattedValueList);

        } elseif (isset($data[0]) && is_array($data[0])) {
            // Multiple rows, field list
            $fieldList          = array_keys($data[0]);
            $valueList          = [];
            $numFields          = count($data[0]);
            $formattedValueList = [];
            foreach ($data as $row) {
                $formattedValueList[] = '(' . implode(',', array_fill(0, $numFields, '?')) . ')';
                $valueList = array_merge($valueList, array_values($row));
            }
            $fields       = '("' . implode('","', $fieldList) . '")';
            $valueSqlPart = implode(',', $formattedValueList);

        } elseif (!isset($data[0])) {
            // Single row, field list
            $valueList    = array_values($data);
            $fields       = '("' . implode('","', array_keys($data)) . '")';
            $valueSqlPart = '(' . implode(',', array_fill(0, count($data), '?')) . ')';

        } else {
            // Single row, no field list
            $valueList    = $data;
            $valueSqlPart = '(' . implode(',', array_fill(0, count($data), '?')) . ')';
        }

        $sql .= $fields ? $fields : '';

        if ($valueSqlPart) {
            $ret['sqlWithParams'] = $sql . ' VALUES ' . $valueSqlPart . ($addendum ? ' ' . $addendum : '');
            $ret['values']        = $valueList;
        } else {
            throw new TaphraException('database Error', 'No values to insert');
        }

        return $ret;
    }

    /**
     * PostgreSQL / SQLite upsert via INSERT … ON CONFLICT … DO UPDATE SET.
     *
     * Requires at least one conflict column (the unique/PK column(s)).
     * Uses the EXCLUDED pseudo-table to reference the attempted insert values.
     *
     * @param string   $table
     * @param array    $data
     * @param string[] $conflictColumns
     * @param string[] $updateColumns
     * @return array{sqlWithParams: string, values: array}
     */
    public function getUpsertStatement($table, array $data, array $conflictColumns, array $updateColumns) {
        $insert = $this->getInsertStatement($table, $data, '');

        $conflict = implode(', ', array_map(function ($c) { return '"' . $c . '"'; }, $conflictColumns));
        $sets     = [];
        foreach ($updateColumns as $col) {
            $sets[] = '"' . $col . '" = EXCLUDED."' . $col . '"';
        }
        $addendum = 'ON CONFLICT (' . $conflict . ') DO UPDATE SET ' . implode(', ', $sets);
        $insert['sqlWithParams'] .= ' ' . $addendum;
        return $insert;
    }

    /**
     * @param string       $table
     * @param array        $data
     * @param string|array|Criteria $selector
     * @return array{sqlWithParams: string, values: array}
     */
    public function getUpdateStatement($table, $data, $selector)
    {
        $ret = ['sql' => '', 'fields' => '', 'values' => ''];
        $sr  = $this->selector2Params($selector);
        $sql = 'UPDATE "' . $table . '" SET ';

        if (isset($data[0])) {
            if (isset($data[0][0])) {
                throw new \Taphra\TaphraException('Could not find fields to update in supplied data');
            }
            // Multiple statements
            $valueList  = [];
            $lastRow    = null;
            foreach ($data as $row) {
                $valueList[] = array_values($row);
                $lastRow = $row;
            }
            $updateLine = [];
            foreach ($lastRow as $k => $v) {
                $updateLine[] = '"' . $k . '"=?';
            }
            $ret['sqlWithParams'] = $sql . implode(',', $updateLine) . ' WHERE ' . $sr['sql'];
            $ret['values']        = $valueList;  // multi-row: where values appended per-execution
            return $ret;
        }

        // Single statement
        $updateLine = [];
        $valueList  = [];
        foreach ($data as $k => $v) {
            $updateLine[] = '"' . $k . '"=?';
            $valueList[]  = $v;
        }
        $ret['sqlWithParams'] = $sql . implode(',', $updateLine) . ' WHERE ' . $sr['sql'];
        $ret['values']        = array_merge($valueList, $sr['values']);

        return $ret;
    }

    /**
     * @param string                $table
     * @param string|array|Criteria $selector
     * @return array{sqlWithParams: string, values: array}
     */
    public function getDeleteStatement($table, $selector)
    {
        $sr = $this->selector2Params($selector);
        return ['sqlWithParams' => 'DELETE FROM "' . $table . '" WHERE ' . $sr['sql'], 'values' => $sr['values']];
    }

    /**
     * Build a SELECT statement with embedded values (used for subquery/CTE/union embedding).
     * Returns a plain SQL string — values from Criteria conditions are escaped and inlined.
     *
     * @param mixed $queryObj
     * @return string
     */
    public function getSelectStatementEmbedded(&$queryObj): string
    {
        $distinctSql = $queryObj->getDistinct() ? 'DISTINCT ' : '';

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
        $joins = $queryObj->getJoins();
        if (count($joins)) {
            $tableJoins = [];
            $firstJoin  = null;
            foreach ($joins as $join) {
                if ($firstJoin === null) { $firstJoin = $join; }
                $tableJoins[] = $this->_formJoinStatement($join->table2, $join->alias, $join->condition, $join->joinType);
            }
            if (empty($tables) && $firstJoin !== null) {
                $tables[] = $this->_formTableStatement($firstJoin->table1->name, $firstJoin->table1->alias);
            }
            $last = count($tables) - 1;
            $tables[$last] .= ' ' . implode("\n", $tableJoins);
        }
        $tableSql = implode(',', $tables);

        $whereSql = '';
        if (count($queryObj->getWhereConditions()) > 0) {
            $whereSql = $this->connection->criteriaToString($queryObj->getWhereConditions());
        }
        foreach ($queryObj->getRawWhereFragments() as $frag) {
            $whereSql = $whereSql !== '' ? $whereSql . ' AND ' . $frag->sql : $frag->sql;
        }

        $groupBySql = '';
        if (count($queryObj->getGroupByFields()) > 0) {
            $groupBySql = $this->_formGroupByStatement($queryObj->getGroupByFields());
        }

        $havingSql = '';
        if (count($queryObj->getHavingExpressions()) > 0) {
            $havingSql = $this->connection->criteriaToString($queryObj->getHavingExpressions());
        }
        foreach ($queryObj->getRawHavingFragments() as $frag) {
            $havingSql = $havingSql !== '' ? $havingSql . ' AND ' . $frag->sql : $frag->sql;
        }

        $orderSql = '';
        if (count($queryObj->getOrderBy()) > 0) {
            $orderSql = $this->_formOrderStatement($queryObj->getOrderBy());
        }

        $limitSql = '';
        if ($queryObj->getLimit()) {
            $limitSql = $this->_formLimitStatement($queryObj->getLimit(), $queryObj->getOffset());
        }

        $statement = 'SELECT ' . $distinctSql . $fieldsSql . ' FROM ' . $tableSql;
        if ($whereSql !== '')   $statement .= ' WHERE '    . $whereSql;
        if ($groupBySql !== '') $statement .= ' GROUP BY ' . $groupBySql;
        if ($havingSql !== '')  $statement .= ' HAVING '   . $havingSql;
        if ($orderSql !== '')   $statement .= ' ORDER BY ' . $orderSql;
        if ($limitSql !== '')   $statement .= ' LIMIT '    . $limitSql;

        foreach ($queryObj->getUnions() as $u) {
            $keyword    = isset($u['type']) ? $u['type'] : ($u['all'] ? 'UNION ALL' : 'UNION');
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
    public function getSelectStatement(&$queryObj)
    {
        $distinctSql = $queryObj->getDistinct() ? 'DISTINCT ' : '';

        // FIELDS — regular, raw, and window selects
        $fields       = [];
        $selectValues = [];
        foreach ($queryObj->getSelectFields() as $field) {
            $fields[] = $this->renderSelectField($field);
        }
        foreach ($queryObj->getRawSelectFragments() as $frag) {
            $fields[]     = $frag->sql;
            $selectValues = array_merge($selectValues, $frag->bindings);
        }
        foreach ($queryObj->getWindowSelects() as $w) {
            $fields[] = $w['expr'] . ' ' . $w['over']->toSql() . ' AS ' . $this->quoteIdentifier($w['alias']);
        }
        $fieldsSql = empty($fields) ? '*' : implode(',', $fields);

        $tables = [];
        foreach ($queryObj->getFromTables() as $table) {
            $tables[] = $this->_formTableStatement($table->name, $table->alias);
        }
        $joins = $queryObj->getJoins();
        if (count($joins)) {
            $tableJoins = [];
            $firstJoin  = null;
            foreach ($joins as $join) {
                if ($firstJoin === null) { $firstJoin = $join; }
                $tableJoins[] = $this->_formJoinStatement($join->table2, $join->alias, $join->condition, $join->joinType);
            }
            if (empty($tables) && $firstJoin !== null) {
                $tables[] = $this->_formTableStatement($firstJoin->table1->name, $firstJoin->table1->alias);
            }
            $last = count($tables) - 1;
            $tables[$last] .= ' ' . implode("\n", $tableJoins);
        }
        $tableSql = implode(',', $tables);

        // WHERE — Criteria params + raw fragments
        $whereSql    = '';
        $whereValues = [];
        if (count($queryObj->getWhereConditions()) > 0) {
            $wr          = $this->connection->criteriaToParams($queryObj->getWhereConditions());
            $whereSql    = $wr['sql'];
            $whereValues = $wr['values'];
        }
        foreach ($queryObj->getRawWhereFragments() as $frag) {
            $whereSql    = $whereSql !== '' ? $whereSql . ' AND ' . $frag->sql : $frag->sql;
            $whereValues = array_merge($whereValues, $frag->bindings);
        }

        $groupBySql = '';
        if (count($queryObj->getGroupByFields()) > 0) {
            $groupBySql = $this->_formGroupByStatement($queryObj->getGroupByFields());
        }

        // HAVING — Criteria params + raw fragments
        $havingSql    = '';
        $havingValues = [];
        if (count($queryObj->getHavingExpressions()) > 0) {
            $hr           = $this->connection->criteriaToParams($queryObj->getHavingExpressions());
            $havingSql    = $hr['sql'];
            $havingValues = $hr['values'];
        }
        foreach ($queryObj->getRawHavingFragments() as $frag) {
            $havingSql    = $havingSql !== '' ? $havingSql . ' AND ' . $frag->sql : $frag->sql;
            $havingValues = array_merge($havingValues, $frag->bindings);
        }

        $orderSql = '';
        if (count($queryObj->getOrderBy()) > 0) {
            $orderSql = $this->_formOrderStatement($queryObj->getOrderBy());
        }

        // Use strict check: 0 means "no limit" (the SqlQuery default).
        $limitSql = '';
        if ($queryObj->getLimit()) {
            $limitSql = $this->_formLimitStatement($queryObj->getLimit(), $queryObj->getOffset());
        }

        $statement = 'SELECT ' . $distinctSql . $fieldsSql . ' FROM ' . $tableSql;
        if ($whereSql !== '')   $statement .= ' WHERE '    . $whereSql;
        if ($groupBySql !== '') $statement .= ' GROUP BY ' . $groupBySql;
        if ($havingSql !== '')  $statement .= ' HAVING '   . $havingSql;
        if ($orderSql !== '')   $statement .= ' ORDER BY ' . $orderSql;
        if ($limitSql !== '')   $statement .= ' LIMIT '    . $limitSql;

        // Set operations — subqueries embedded as strings
        foreach ($queryObj->getUnions() as $u) {
            $keyword    = isset($u['type']) ? $u['type'] : ($u['all'] ? 'UNION ALL' : 'UNION');
            $statement .= ' ' . $keyword . ' (' . $u['query']->toSqlString() . ')';
        }

        $lockSql = $this->getLockSql($queryObj->getLockMode());
        if ($lockSql !== '') $statement .= ' ' . $lockSql;

        $cteSql = $this->buildCteClause($queryObj);
        if ($cteSql !== '') $statement = $cteSql . ' ' . $statement;

        $allValues = array_merge($selectValues, $whereValues, $havingValues);
        return ['sqlWithParams' => $statement, 'values' => $allValues];
    }

    /**
     * PostgreSQL row locking.
     * @param  string $mode  '' | 'FOR UPDATE' | 'SHARED'
     * @return string
     */
    protected function getLockSql(string $mode): string
    {
        if ($mode === 'FOR UPDATE') { return 'FOR UPDATE'; }
        if ($mode === 'SHARED')     { return 'FOR SHARE'; }
        return '';
    }

    /**
     * PostgreSQL does not support USE; switch the active schema instead.
     *
     * @param string $databaseName
     * @return string
     */
    public function getSelectDBStatement($databaseName)
    {
        $safe = str_replace('"', '', $databaseName);
        return 'SET search_path TO "' . $safe . '"';
    }

    /**
     * Standard SQL LIMIT syntax: LIMIT n OFFSET m.
     *
     * @param int $limit
     * @param int $offset
     * @return string
     */
    protected function _formLimitStatement($limit, $offset)
    {
        return $limit . ($offset ? ' OFFSET ' . $offset : '');
    }

    /**
     * Quote field parts with double-quotes instead of backticks.
     *
     * @param string $field
     * @param string $operator
     * @param mixed  $value
     * @return string
     */
    public function conditionToString($field, $operator, $value)
    {
        $fieldParts = explode('.', $field);
        foreach ($fieldParts as &$fp) {
            $fp = '"' . $fp . '"';
        }
        return implode('.', $fieldParts) . ' ' . $operator . ' ' . $value;
    }

    // -------------------------------------------------------------------------
    // Helpers shared with SqliteAdapter
    // -------------------------------------------------------------------------

    protected function selector2String($selector)
    {
        if (is_string($selector)) {
            return $selector;
        }
        if (is_array($selector)) {
            return $this->criteriaArray2String($selector);
        }
        if ($selector instanceof Criteria) {
            return $this->connection->criteriaToString($selector);
        }
        $this->log('selector object [' . serialize($selector) . '] is invalid.', 'error', 'db');
        return '';
    }

    protected function criteriaArray2String($arr)
    {
        $text = '';
        foreach ($arr as $k => $a) {
            $text .= "{$k}{$a}";
        }
        return $text;
    }
}
