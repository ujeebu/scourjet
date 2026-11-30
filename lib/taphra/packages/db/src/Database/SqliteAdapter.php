<?php
namespace Taphra\Database;

/**
 * SQLite SQL generation adapter.
 *
 * SQLite speaks standard SQL with double-quote identifier quoting and
 * LIMIT n OFFSET m syntax — identical to PostgreSQL for the queries we
 * generate — so this class inherits everything from PostgreSqlAdapter and
 * overrides only the one method that differs: database selection
 * (SQLite has no USE / SET search_path concept; each connection is already
 * bound to a single file).
 */
class SqliteAdapter extends PostgreSqlAdapter
{
    /**
     * SQLite connections are file-bound; there is no runtime database switch.
     * Return an empty string so callers that call getSelectDBStatement() get a
     * no-op rather than an error.
     *
     * @param string $databaseName  Ignored.
     * @return string
     */
    public function getSelectDBStatement($databaseName)
    {
        return '';
    }

    /**
     * SQLite uses datetime('now') rather than NOW().
     * @return string
     */
    public function now()
    {
        return "datetime('now')";
    }

    /**
     * SQLite rejects "UNION (SELECT ...)". A plain operand is written bare
     * (which recursive CTEs need); one with its own ORDER BY / LIMIT or set
     * operations becomes a derived table.
     */
    protected function setOperandParams(\Taphra\SqlQuery $query): array
    {
        $sub   = $this->subqueryParams($query);
        $plain = empty($query->getOrderBy()) && !$query->getLimit() && !$query->getOffset()
            && empty($query->getRawOrderFragments()) && empty($query->getUnions());
        return ['sql' => $plain ? $sub['sql'] : 'SELECT * FROM (' . $sub['sql'] . ')', 'values' => $sub['values']];
    }

    /**
     * SQLite does not support row-level locking.
     *
     * @throws \Taphra\Db\DbException  Always, when a lock mode is requested.
     */
    protected function getLockSql(string $mode): string
    {
        if ($mode !== '') {
            throw new \Taphra\Db\DbException(
                'SQLite does not support row-level locking. ' .
                'Use application-level locking or switch to a server-based database.'
            );
        }
        return '';
    }
}
