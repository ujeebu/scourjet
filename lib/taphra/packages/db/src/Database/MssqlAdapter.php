<?php
namespace Taphra\Database;

use Taphra\DatabaseConnection;
use Taphra\Db\DbException;
use Taphra\CriteriaGroup;
use Taphra\Criteria;
use Taphra\SqlQuery;

/**
 * SQL Server adapter for SqlQuery.
 *
 * Differences from MySQL:
 * - Identifiers quoted with [square brackets]
 * - No LIMIT/OFFSET — uses TOP n or OFFSET x ROWS FETCH NEXT n ROWS ONLY (SQL Server 2012+)
 * - No SQL_CALC_FOUND_ROWS
 * - NVARCHAR for string types in schema builder
 * - SELECT DB uses USE [dbname]
 */
class MssqlAdapter extends MysqlAdapter
{
    /**
     * Quote an identifier with square brackets.
     * @param string $name
     * @return string
     */
    protected function quoteIdentifier(string $name): string
    {
        // Already a single, well-formed bracket-quoted identifier
        if (preg_match('/^\[(?:[^\]]|\]\])*\]$/', $name)) {
            return $name;
        }
        return '[' . str_replace(']', ']]', $name) . ']';
    }

    /**
     * MSSQL uses OFFSET x ROWS FETCH NEXT n ROWS ONLY for pagination.
     * TOP n is injected by getSelectStatement() for non-offset queries.
     *
     * @param int $limit
     * @param int $offset
     * @return string
     */
    protected function _formLimitStatement($limit, $offset)
    {
        $limit  = max(0, (int) $limit);
        $offset = max(0, (int) $offset);
        if (!$limit) {
            return '';
        }
        if ($offset) {
            // SQL Server 2012+ pagination (requires ORDER BY)
            return "OFFSET {$offset} ROWS FETCH NEXT {$limit} ROWS ONLY";
        }
        // TOP n is injected into SELECT clause by getSelectStatement()
        return '';
    }

    /**
     * No LIMIT keyword on SQL Server. With an offset: OFFSET ... ROWS FETCH
     * NEXT ... ROWS ONLY, which needs an ORDER BY (ORDER BY (SELECT NULL)
     * when the query has none). Without one: '' (TOP n is injected instead).
     * An offset alone becomes OFFSET ... ROWS.
     */
    protected function limitClause(\Taphra\SqlQuery $queryObj, bool $hasOrder): string
    {
        $limit  = max(0, (int) $queryObj->getLimit());
        $offset = max(0, (int) $queryObj->getOffset());
        if (!$offset) {
            return '';
        }
        $order = $hasOrder ? '' : ' ORDER BY (SELECT NULL)';
        return $order . ' OFFSET ' . $offset . ' ROWS' . ($limit ? ' FETCH NEXT ' . $limit . ' ROWS ONLY' : '');
    }

    /**
     * SELECT [DISTINCT] [TOP n]: TOP carries the limit when there is no
     * offset (with an offset, limitClause() writes OFFSET / FETCH NEXT).
     */
    protected function selectKeyword(\Taphra\SqlQuery $queryObj): string
    {
        $kw     = $queryObj->getDistinct() ? 'SELECT DISTINCT' : 'SELECT';
        $limit  = max(0, (int) $queryObj->getLimit());
        $offset = max(0, (int) $queryObj->getOffset());
        return ($limit && !$offset) ? $kw . ' TOP ' . $limit : $kw;
    }

    /**
     * @param string $databaseName
     * @return string
     */
    public function getSelectDBStatement($databaseName)
    {
        return 'USE ' . $this->quoteIdentifier($databaseName);
    }

    /**
     * Override getInsertStatement to use square-bracket-quoted table name.
     *
     * @param string $table
     * @param array  $data
     * @param string $addendum
     * @return array
     */
    public function getInsertStatement($table, $data, $addendum)
    {
        // Call parent then replace backtick-quoted table with bracket-quoted
        // Actually override the sql generation directly
        $ret          = [];
        $ret['sqlWithParams'] = $ret['values'] = '';
        $fieldList    = $valueList = false;
        $multiple     = false;

        $qt = $this->quoteTable($table);
        $sql = "INSERT INTO {$qt} ";

        $fields       = false;
        $valueSqlPart = '';

        if (isset($data[0][0])) {
            $multiple  = true;
            $fields    = false;
            $valueList = [];
            $numFields = count($data[0]);
            $formattedValueList = [];
            foreach ($data as $row) {
                $formattedValueList[] = '(' . implode(',', array_fill(0, $numFields, '?')) . ')';
                $valueList = array_merge($valueList, $this->normaliseRow($row));
            }
            $valueSqlPart = implode(',', $formattedValueList);
        } elseif (isset($data[0]) && is_array($data[0])) {
            $multiple  = true;
            $fieldList = array_keys($data[0]);
            $valueList = [];
            $numFields = count($data[0]);
            $formattedValueList = [];
            foreach ($data as $row) {
                $formattedValueList[] = '(' . implode(',', array_fill(0, $numFields, '?')) . ')';
                $valueList = array_merge($valueList, $this->normaliseRow($row));
            }
            $qFields      = array_map([$this, 'quoteDataColumn'], $fieldList);
            $fields       = '(' . implode(',', $qFields) . ')';
            $valueSqlPart = implode(',', $formattedValueList);
        } elseif (!isset($data[0])) {
            $valueList    = $this->normaliseRow($data);
            $qFields      = array_map([$this, 'quoteDataColumn'], array_keys($data));
            $fields       = '(' . implode(',', $qFields) . ')';
            $valueSqlPart = '(' . implode(',', array_fill(0, count($data), '?')) . ')';
        } else {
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
     * MSSQL upsert via MERGE … USING … ON … WHEN MATCHED … WHEN NOT MATCHED.
     *
     * The USING clause is a single-row SELECT with one ? placeholder per column,
     * so $values contains all column values once (same length as a plain INSERT).
     *
     * @param string   $table
     * @param array    $data
     * @param string[] $conflictColumns
     * @param string[] $updateColumns
     * @return array{sqlWithParams: string, values: array}
     */
    public function getUpsertStatement($table, array $data, array $conflictColumns, array $updateColumns, ?string $conflictWhere = null) {
        if ($conflictWhere !== null) {
            throw new \Taphra\Db\DbException('MSSQL MERGE has no partial-index conflict target (onConflictWhere).');
        }
        $qt      = $this->quoteTable($table);
        $cols    = array_keys($data);
        $values  = $this->normaliseRow($data);

        // USING (SELECT ? AS [col], ...) AS source ([col], ...)
        $sourceCols   = implode(', ', array_map(function ($c) { return '? AS ' . $this->quoteDataColumn($c); }, $cols));
        $sourceAlias  = implode(', ', array_map([$this, 'quoteDataColumn'], $cols));

        // ON target.[id] = source.[id] AND ...
        $onParts = array_map(function ($c) {
            $qc = $this->quoteDataColumn($c);
            return "target.{$qc} = source.{$qc}";
        }, $conflictColumns);

        // WHEN MATCHED THEN UPDATE SET target.[col] = source.[col], ...
        $updateParts = array_map(function ($c) {
            $qc = $this->quoteDataColumn($c);
            return "target.{$qc} = source.{$qc}";
        }, $updateColumns);

        // WHEN NOT MATCHED THEN INSERT ([cols]) VALUES (source.[col], ...)
        $insertCols   = implode(', ', array_map([$this, 'quoteDataColumn'], $cols));
        $insertVals   = implode(', ', array_map(function ($c) { return 'source.' . $this->quoteDataColumn($c); }, $cols));

        $sql = "MERGE INTO {$qt} AS target"
             . " USING (SELECT {$sourceCols}) AS source ({$sourceAlias})"
             . " ON "    . implode(' AND ', $onParts)
             . " WHEN MATCHED THEN UPDATE SET " . implode(', ', $updateParts)
             . " WHEN NOT MATCHED THEN INSERT ({$insertCols}) VALUES ({$insertVals});";

        return ['sqlWithParams' => $sql, 'values' => $values];
    }

    /**
     * MSSQL uses GETDATE() for the current timestamp.
     * @return string
     */
    public function now()
    {
        return 'GETDATE()';
    }

    /** MSSQL does not use RECURSIVE: recursion is implied by the CTE body. */
    protected function cteKeyword(bool $recursive): string
    {
        return 'WITH';
    }

    /**
     * MSSQL row-level locking uses table hints in the FROM clause
     * (e.g. FROM orders WITH (UPDLOCK, ROWLOCK)) rather than an end-of-query
     * clause, which cannot be injected cleanly by the query builder.
     *
     * @throws \Taphra\Db\DbException  Always, when a lock mode is requested.
     */
    protected function getLockSql(string $mode): string
    {
        if ($mode !== '') {
            throw new \Taphra\Db\DbException(
                'MSSQL row-level locking requires table hints in the FROM clause ' .
                '(e.g. FROM orders WITH (UPDLOCK, ROWLOCK)). ' .
                'Use whereRaw() or a raw query instead of lockForUpdate() / sharedLock().'
            );
        }
        return '';
    }

    /**
     * @param string $table
     * @param array  $data
     * @param mixed  $selector
     * @return array
     */
    public function getUpdateStatement($table, $data, $selector)
    {
        $ret = ['sql' => '', 'fields' => '', 'values' => ''];
        $sr  = $this->selector2Params($selector);
        $qt  = $this->quoteTable($table);
        $sql = "UPDATE {$qt} SET ";

        if (isset($data[0])) {
            if (isset($data[0][0])) {
                throw new DbException('Database Error', 'Could not find fields to update in supplied data');
            }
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
            $ret['multi']  = true;  // one value-list per row
            return $ret;
        }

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
     * @param string $table
     * @param mixed  $selector
     * @return array{sqlWithParams: string, values: array}
     */
    public function getDeleteStatement($table, $selector)
    {
        $sr = $this->selector2Params($selector);
        return ['sqlWithParams' => 'DELETE FROM ' . $this->quoteTable($table) . ' WHERE ' . $sr['sql'], 'values' => $sr['values']];
    }
}
