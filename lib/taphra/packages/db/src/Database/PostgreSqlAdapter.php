<?php
namespace Taphra\Database;

use Taphra\Db\DbException;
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
    /** PostgreSQL (and SQLite 3.35+, which inherits this adapter) support RETURNING. */
    public function supportsReturning(): bool { return true; }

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

        $sql = 'INSERT INTO ' . $this->quoteTable($table) . ' ';

        if (isset($data[0][0])) {
            // Multiple rows, no field list
            $valueList         = [];
            $numFields         = count($data[0]);
            $formattedValueList = [];
            foreach ($data as $row) {
                $formattedValueList[] = '(' . implode(',', array_fill(0, $numFields, '?')) . ')';
                $valueList = array_merge($valueList, $this->normaliseRow($row));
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
                $valueList = array_merge($valueList, $this->normaliseRow($row));
            }
            $fields       = '(' . implode(',', array_map([$this, 'quoteDataColumn'], $fieldList)) . ')';
            $valueSqlPart = implode(',', $formattedValueList);

        } elseif (!isset($data[0])) {
            // Single row, field list
            $valueList    = $this->normaliseRow($data);
            $fields       = '(' . implode(',', array_map([$this, 'quoteDataColumn'], array_keys($data))) . ')';
            $valueSqlPart = '(' . implode(',', array_fill(0, count($data), '?')) . ')';

        } else {
            // Single row, no field list
            $valueList    = array_map([$this, 'normaliseValue'], $data);
            $valueSqlPart = '(' . implode(',', array_fill(0, count($data), '?')) . ')';
        }

        $sql .= $fields ? $fields : '';

        if ($valueSqlPart) {
            $ret['sqlWithParams'] = $sql . ' VALUES ' . $valueSqlPart . ($addendum ? ' ' . $addendum : '');
            $ret['values']        = $valueList;
        } else {
            throw new DbException('Database Error', 'No values to insert');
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
     * @param string|null $conflictWhere  Partial-index predicate for the conflict target
     * @return array{sqlWithParams: string, values: array}
     */
    public function getUpsertStatement($table, array $data, array $conflictColumns, array $updateColumns, ?string $conflictWhere = null) {
        $insert = $this->getInsertStatement($table, $data, '');

        $conflict = implode(', ', array_map([$this, 'quoteDataColumn'], $conflictColumns));
        $sets     = [];
        foreach ($updateColumns as $col) {
            $qc     = $this->quoteDataColumn($col);
            $sets[] = $qc . ' = EXCLUDED.' . $qc;
        }
        // A WHERE on the conflict target selects a partial unique index.
        $target   = 'ON CONFLICT (' . $conflict . ')' . ($conflictWhere !== null ? ' WHERE ' . $conflictWhere : '');
        $insert['sqlWithParams'] .= ' ' . $target . ' DO UPDATE SET ' . implode(', ', $sets);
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
        $sql = 'UPDATE ' . $this->quoteTable($table) . ' SET ';

        if (isset($data[0])) {
            if (isset($data[0][0])) {
                throw new DbException('Database Error', 'Could not find fields to update in supplied data');
            }
            // Multiple statements
            $valueList  = [];
            $lastRow    = null;
            foreach ($data as $row) {
                $valueList[] = $this->normaliseRow($row);
                $lastRow = $row;
            }
            $updateLine = [];
            foreach ($lastRow as $k => $v) {
                $updateLine[] = $this->quoteDataColumn($k) . '=?';
            }
            $ret['sqlWithParams'] = $sql . implode(',', $updateLine) . ' WHERE ' . $sr['sql'];
            $ret['values']        = $valueList;  // multi-row: where values appended per-execution
            $ret['multi']         = true;        // one value-list per row
            return $ret;
        }

        // Single statement
        $updateLine = [];
        $valueList  = [];
        foreach ($data as $k => $v) {
            $updateLine[] = $this->quoteDataColumn($k) . '=?';
            $valueList[]  = $this->normaliseValue($v);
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
        return ['sqlWithParams' => 'DELETE FROM ' . $this->quoteTable($table) . ' WHERE ' . $sr['sql'], 'values' => $sr['values']];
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
        $limit  = max(0, (int) $limit);
        $offset = max(0, (int) $offset);
        return $limit . ($offset ? ' OFFSET ' . $offset : '');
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

    /**
     * Render an array selector (see criteriaFromArray()) as SQL with the values
     * inlined and quoted for this driver. Statements that run use
     * selector2Params(), which binds the values instead.
     */
    protected function criteriaArray2String($arr)
    {
        // Rendered from a bound Criteria (values inlined with driver quoting);
        // execution paths use selector2Params() and bind the values instead.
        return $this->connection->criteriaToString($this->criteriaFromArray($arr));
    }
}
