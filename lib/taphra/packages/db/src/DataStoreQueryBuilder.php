<?php
namespace Taphra;

use Taphra\Db\DataStoreException;

/**
 * Fluent query builder for DataStore.
 *
 * Returned by DataStore::query(). Chain conditions and execute with get(),
 * paginate(), exists(), or the aggregate methods.
 *
 * Usage:
 *   $ds->query()
 *      ->where('age', '>', 18)
 *      ->orWhere('role', 'admin')
 *      ->orderBy('name', 'DESC')
 *      ->limit(10)
 *      ->offset(20)
 *      ->get();   // → DataStoreCollection
 */
class DataStoreQueryBuilder
{
    /** @var DataStore */
    private $dataStore;

    /**
     * Accumulated WHERE conditions.
     * Each entry: ['connector'=>'AND|OR', 'field'=>..., 'op'=>..., 'value'=>...] or ['connector'=>..., 'raw'=>string]
     * @var array
     */
    private $wheres = [];

    /** @var array  [['field'=>string, 'dir'=>'ASC|DESC'], ...] */
    private $orderBys = [];

    /** @var int */
    private $limitVal = 0;

    /** @var int */
    private $offsetVal = 0;

    /** @var string|null */
    private $groupByField = null;

    /** @var string|null  Raw HAVING expression (trusted code only) */
    private $havingExpr = null;

    /** @var string|null  Raw SELECT expression */
    private $selectRawExpr = null;

    /**
     * Filter names to bypass.  Empty = none bypassed.
     * When $unfilteredAll is true, every filter is skipped.
     * @var string[]
     */
    private array $unfilteredNames = [];

    /** @var bool  When true, all global filters are skipped. */
    private bool $unfilteredAll = false;

    /** @var bool  Guard against applying filters more than once. */
    private bool $filtersApplied = false;

    /**
     * Extra ORDER BY expressions from orderByJson().
     * Each entry: raw SQL string to append to ORDER BY.
     * @var string[]
     */
    private array $jsonOrderBys = [];

    // -------------------------------------------------------------------------
    // Construction
    // -------------------------------------------------------------------------

    public function __construct(DataStore $dataStore)
    {
        $this->dataStore = $dataStore;
    }

    // -------------------------------------------------------------------------
    // WHERE conditions
    // -------------------------------------------------------------------------

    /**
     * Add an AND WHERE condition.
     *
     * Forms:
     *   where('age', '>', 18)      — field op value
     *   where('age', 18)           — field = value  (2-arg shorthand)
     *   where('deleted_at', null)  — field IS NULL  (explicit null)
     *   where('raw_expr')          — raw SQL expression (trusted code only)
     *
     * @param  mixed $field  Field name, raw SQL expression, or Criteria
     * @param  mixed $op     Operator (or value in 2-arg form)
     * @param  mixed $value
     */
    public function where(mixed $field, mixed $op = null, mixed $value = null): self
    {
        $argc = func_num_args();
        return $this->addWhere('AND', $field, $op, $value, $argc);
    }

    /** Add an OR WHERE condition. Same signature as where(). */
    public function orWhere(mixed $field, mixed $op = null, mixed $value = null): self
    {
        $argc = func_num_args();
        return $this->addWhere('OR', $field, $op, $value, $argc);
    }

    /** Shorthand: field IS NULL */
    public function whereNull(string $field): self
    {
        $this->wheres[] = ['connector' => 'AND', 'field' => $field, 'op' => 'IS NULL', 'value' => null];
        return $this;
    }

    /** Shorthand: field IS NOT NULL */
    public function whereNotNull(string $field): self
    {
        $this->wheres[] = ['connector' => 'AND', 'field' => $field, 'op' => 'IS NOT NULL', 'value' => null];
        return $this;
    }

    /** Shorthand: field IN (...) */
    public function whereIn(string $field, array $values): self
    {
        $this->wheres[] = ['connector' => 'AND', 'field' => $field, 'op' => 'IN', 'value' => $values];
        return $this;
    }

    /** Shorthand: field NOT IN (...) */
    public function whereNotIn(string $field, array $values): self
    {
        $this->wheres[] = ['connector' => 'AND', 'field' => $field, 'op' => 'NOT IN', 'value' => $values];
        return $this;
    }

    /**
     * WHERE field IN (subquery).
     *
     * The subquery is built lazily — its SQL is generated when get()/toSql()
     * is called, so both builders must share (or be on) a live connection.
     *
     * @param string              $field      Column to test
     * @param DataStoreQueryBuilder $subBuilder Sub-query that produces the value set
     */
    public function whereInSubquery(string $field, DataStoreQueryBuilder $subBuilder): self
    {
        $this->wheres[] = [
            'connector' => 'AND',
            'field'     => $field,
            'op'        => 'IN_SUBQUERY',
            'value'     => $subBuilder,
        ];
        return $this;
    }

    /**
     * WHERE field NOT IN (subquery).
     *
     * @param string              $field
     * @param DataStoreQueryBuilder $subBuilder
     */
    public function whereNotInSubquery(string $field, DataStoreQueryBuilder $subBuilder): self
    {
        $this->wheres[] = [
            'connector' => 'AND',
            'field'     => $field,
            'op'        => 'NOT_IN_SUBQUERY',
            'value'     => $subBuilder,
        ];
        return $this;
    }

    /**
     * WHERE EXISTS (SELECT 1 FROM relatedTable WHERE relatedTable.fk = thisTable.pk [AND extra])
     *
     * Filter rows that have at least one related record:
     *
     *   // Posts that have any comment:
     *   PostDataStore::query()->whereHas('comments', 'post_id')->get();
     *
     *   // Posts with at least one approved comment (raw extra condition):
     *   PostDataStore::query()->whereHas('comments', 'post_id', 'approved = 1')->get();
     *
     * @param  string $relatedTable     Table to check for related rows.
     * @param  string $foreignKey       FK column on the related table pointing to this table's PK.
     * @param  string $extraConditions  Optional raw SQL appended after the FK join condition.
     */
    public function whereHas(string $relatedTable, string $foreignKey, string $extraConditions = ''): self
    {
        $parentTable = $this->dataStore->objectName;
        $pk          = array_keys($this->dataStore->getPrimaryKey());
        $pkField     = !empty($pk) ? $pk[0] : 'id';

        $qRelated = $this->quoteIdentifier($relatedTable);
        $qFk      = $this->quoteIdentifier($foreignKey);
        $qParent  = $this->quoteIdentifier($parentTable);
        $qPk      = $this->quoteIdentifier($pkField);

        $where = "{$qRelated}.{$qFk} = {$qParent}.{$qPk}";
        if ($extraConditions !== '') {
            $where .= ' AND ' . $extraConditions;
        }

        $this->wheres[] = [
            'connector' => 'AND',
            'raw'       => "EXISTS (SELECT 1 FROM {$qRelated} WHERE {$where})",
        ];

        return $this;
    }

    /**
     * WHERE (SELECT COUNT(*) FROM relatedTable WHERE fk = pk) <op> <count>
     *
     * Filter rows by the number of related records:
     *
     *   // Users with more than 5 orders:
     *   UserDataStore::query()->whereHasCount('orders', 'user_id', '>', 5)->get();
     *
     *   // Posts with no comments:
     *   PostDataStore::query()->whereHasCount('comments', 'post_id', '=', 0)->get();
     *
     * @param  string $relatedTable  Table to count rows in.
     * @param  string $foreignKey    FK column on the related table.
     * @param  string $op            Comparison operator: =, !=, <>, <, >, <=, >=
     * @param  int    $count         Count to compare against.
     */
    public function whereHasCount(string $relatedTable, string $foreignKey, string $op, int $count): self
    {
        $parentTable = $this->dataStore->objectName;
        $pk          = array_keys($this->dataStore->getPrimaryKey());
        $pkField     = !empty($pk) ? $pk[0] : 'id';

        $qRelated = $this->quoteIdentifier($relatedTable);
        $qFk      = $this->quoteIdentifier($foreignKey);
        $qParent  = $this->quoteIdentifier($parentTable);
        $qPk      = $this->quoteIdentifier($pkField);

        $allowedOps = ['=', '!=', '<>', '<', '>', '<=', '>='];
        $op         = in_array($op, $allowedOps, true) ? $op : '>=';

        $subSql = "(SELECT COUNT(*) FROM {$qRelated} WHERE {$qRelated}.{$qFk} = {$qParent}.{$qPk})";

        $this->wheres[] = [
            'connector' => 'AND',
            'raw'       => "{$subSql} {$op} {$count}",
        ];

        return $this;
    }

    private function addWhere(string $connector, mixed $field, mixed $op, mixed $value, int $argc): self
    {
        if ($argc === 1) {
            // Raw expression
            $this->wheres[] = ['connector' => $connector, 'raw' => $field];
            return $this;
        }

        if ($argc === 2) {
            // 2-arg form: where('field', 'value') → field = value
            $value = $op;
            $op    = '=';
        }

        $this->wheres[] = [
            'connector' => $connector,
            'field'     => $field,
            'op'        => $op,
            'value'     => $value,
        ];
        return $this;
    }

    // -------------------------------------------------------------------------
    // Global filter bypass
    // -------------------------------------------------------------------------

    /**
     * Bypass named global filters (or all filters when no names are given).
     *
     * Filters are registered per DataStore class via DataStore::addFilter().
     *
     *   UserDataStore::where('role', 'admin')->unfiltered()->get();
     *   // all filters bypassed
     *
     *   UserDataStore::where('role', 'admin')->unfiltered('active')->get();
     *   // only the 'active' filter bypassed; others still apply
     *
     * @param string ...$names  Filter name(s) to bypass. Pass nothing to bypass all.
     */
    public function unfiltered(string ...$names): self
    {
        if (empty($names)) {
            $this->unfilteredAll = true;
        } else {
            $this->unfilteredNames = array_merge($this->unfilteredNames, $names);
        }
        return $this;
    }

    // -------------------------------------------------------------------------
    // JSON column querying
    // -------------------------------------------------------------------------

    /**
     * WHERE JSON column path contains (equals) the given value.
     *
     * Generates driver-specific SQL:
     *   MySQL/MariaDB  → JSON_CONTAINS(`col`, '"val"', '$.path')
     *   PostgreSQL     → "col"->>'path' = 'val'
     *   SQLite         → json_extract(col, '$.path') = 'val'
     *   MSSQL          → JSON_VALUE(col, '$.path') = 'val'
     *
     *   UserDataStore::where('active', 1)->jsonContains('prefs', 'theme', 'dark')->get();
     *
     * @param string $column  JSON column name.
     * @param string $path    Dot-notation path (e.g. 'address.city').
     * @param mixed  $value   Value to check for (scalar).
     */
    public function jsonContains(string $column, string $path, mixed $value): self
    {
        $this->wheres[] = [
            'connector' => 'AND',
            'raw'       => $this->buildJsonExtractSql($column, $path, '=', $value, 'contains'),
        ];
        return $this;
    }

    /**
     * WHERE JSON column path satisfies the given operator and value.
     *
     * More flexible than jsonContains() — supports any comparison operator:
     *
     *   ->jsonPath('metadata', 'score', '>=', 80)   // score >= 80
     *   ->jsonPath('settings', 'level', '=', 'pro') // level = 'pro'
     *
     * @param string $column  JSON column name.
     * @param string $path    Dot-notation path.
     * @param string $op      Comparison operator: =, !=, <, >, <=, >=.
     * @param mixed  $value   Value to compare against.
     */
    public function jsonPath(string $column, string $path, string $op, mixed $value): self
    {
        $allowedOps = ['=', '!=', '<>', '<', '>', '<=', '>='];
        $op = in_array($op, $allowedOps, true) ? $op : '=';
        $this->wheres[] = [
            'connector' => 'AND',
            'raw'       => $this->buildJsonExtractSql($column, $path, $op, $value, 'path'),
        ];
        return $this;
    }

    /**
     * WHERE the given JSON path exists in the column.
     *
     * Draws from Django's `has_key` JSONField lookup — checks for key presence
     * without asserting a specific value.
     *
     *   ->jsonHas('config', 'notifications') // config must have 'notifications' key
     *
     * Driver mapping:
     *   MySQL      → JSON_CONTAINS_PATH(`col`, 'one', '$.path')
     *   PostgreSQL → "col" ? 'path'  (top-level) or jsonb_path_exists for nested
     *   SQLite     → json_extract(col, '$.path') IS NOT NULL
     *   MSSQL      → JSON_PATH_EXISTS(col, '$.path') = 1
     *
     * @param string $column  JSON column name.
     * @param string $path    Dot-notation path.
     */
    public function jsonHas(string $column, string $path): self
    {
        $this->wheres[] = [
            'connector' => 'AND',
            'raw'       => $this->buildJsonHasSql($column, $path),
        ];
        return $this;
    }

    /**
     * ORDER BY a value extracted from a JSON column.
     *
     *   ->orderByJson('metadata', 'score', 'DESC')
     *
     * @param string $column  JSON column name.
     * @param string $path    Dot-notation path.
     * @param string $dir     'ASC' or 'DESC'.
     */
    public function orderByJson(string $column, string $path, string $dir = 'ASC'): self
    {
        $dir  = strtoupper($dir) === 'DESC' ? 'DESC' : 'ASC';
        $expr = $this->buildJsonExtractExpr($column, $path);
        $this->jsonOrderBys[] = $expr . ' ' . $dir;
        return $this;
    }

    /**
     * Build the driver-specific JSON extraction SQL for WHERE clauses.
     *
     * @internal
     */
    private function buildJsonExtractSql(string $column, string $path, string $op, mixed $value, string $mode): string
    {
        $conn   = $this->getConnection();
        $typeId = $conn->getTypeId();

        $escaped = is_int($value) || is_float($value)
            ? (string) $value
            : "'" . $conn->escapeValue((string) $value) . "'";

        $jsonPath = '$.' . $path;

        switch ($typeId) {
            case \Taphra\DatabaseConnection::CONNTYPE_MYSQL:
                if ($mode === 'contains') {
                    $jsonVal = is_int($value) || is_float($value) ? (string) $value : '"' . $value . '"';
                    return "JSON_CONTAINS(`{$column}`, '" . $conn->escapeValue($jsonVal) . "', " . "'" . $jsonPath . "')";
                }
                return "JSON_UNQUOTE(JSON_EXTRACT(`{$column}`, '{$jsonPath}')) {$op} {$escaped}";

            case \Taphra\DatabaseConnection::CONNTYPE_POSTGRES:
                $parts = explode('.', $path);
                $pgPath = implode("'->'", $parts);
                return "\"{$column}\"->>'$pgPath' {$op} " . ($escaped === $escaped ? $escaped : $escaped);

            case \Taphra\DatabaseConnection::CONNTYPE_SQLITE:
                return "json_extract({$column}, '{$jsonPath}') {$op} {$escaped}";

            case \Taphra\DatabaseConnection::CONNTYPE_MSSQL:
                return "JSON_VALUE([{$column}], '{$jsonPath}') {$op} {$escaped}";

            default:
                return "JSON_EXTRACT({$column}, '{$jsonPath}') {$op} {$escaped}";
        }
    }

    /**
     * Build the driver-specific JSON key-exists SQL.
     *
     * @internal
     */
    private function buildJsonHasSql(string $column, string $path): string
    {
        $conn   = $this->getConnection();
        $typeId = $conn->getTypeId();
        $jsonPath = '$.' . $path;

        switch ($typeId) {
            case \Taphra\DatabaseConnection::CONNTYPE_MYSQL:
                return "JSON_CONTAINS_PATH(`{$column}`, 'one', '{$jsonPath}')";

            case \Taphra\DatabaseConnection::CONNTYPE_POSTGRES:
                // For nested paths use jsonb_path_exists; for top-level use ?
                if (strpos($path, '.') === false) {
                    return "\"{$column}\" ? '{$path}'";
                }
                return "jsonb_path_exists(\"{$column}\"::jsonb, '{$jsonPath}')";

            case \Taphra\DatabaseConnection::CONNTYPE_SQLITE:
                return "json_extract({$column}, '{$jsonPath}') IS NOT NULL";

            case \Taphra\DatabaseConnection::CONNTYPE_MSSQL:
                return "JSON_PATH_EXISTS([{$column}], '{$jsonPath}') = 1";

            default:
                return "JSON_CONTAINS_PATH({$column}, 'one', '{$jsonPath}')";
        }
    }

    /**
     * Build just the extraction expression (without the comparison) for ORDER BY.
     *
     * @internal
     */
    private function buildJsonExtractExpr(string $column, string $path): string
    {
        $conn   = $this->getConnection();
        $typeId = $conn->getTypeId();
        $jsonPath = '$.' . $path;

        switch ($typeId) {
            case \Taphra\DatabaseConnection::CONNTYPE_MYSQL:
                return "JSON_UNQUOTE(JSON_EXTRACT(`{$column}`, '{$jsonPath}'))";

            case \Taphra\DatabaseConnection::CONNTYPE_POSTGRES:
                $parts  = explode('.', $path);
                $pgPath = implode("'->'", $parts);
                return "\"{$column}\"->>'$pgPath'";

            case \Taphra\DatabaseConnection::CONNTYPE_SQLITE:
                return "json_extract({$column}, '{$jsonPath}')";

            case \Taphra\DatabaseConnection::CONNTYPE_MSSQL:
                return "JSON_VALUE([{$column}], '{$jsonPath}')";

            default:
                return "JSON_EXTRACT({$column}, '{$jsonPath}')";
        }
    }

    // -------------------------------------------------------------------------
    // Ordering / paging
    // -------------------------------------------------------------------------

    public function orderBy(string $field, string $dir = 'ASC'): self
    {
        $this->orderBys[] = ['field' => $field, 'dir' => strtoupper($dir) === 'DESC' ? 'DESC' : 'ASC'];
        return $this;
    }

    public function limit(int $n): self
    {
        $this->limitVal = max(0, $n);
        return $this;
    }

    public function offset(int $n): self
    {
        $this->offsetVal = max(0, $n);
        return $this;
    }

    // -------------------------------------------------------------------------
    // Grouping
    // -------------------------------------------------------------------------

    public function groupBy(string $field): self
    {
        $this->groupByField = $field;
        return $this;
    }

    /**
     * Raw HAVING expression.  Values must be pre-escaped — for trusted code only.
     */
    public function having(string $rawExpression): self
    {
        $this->havingExpr = $rawExpression;
        return $this;
    }

    // -------------------------------------------------------------------------
    // Raw SELECT
    // -------------------------------------------------------------------------

    /**
     * Use a raw SELECT expression instead of *.
     * e.g. selectRaw('COUNT(*) as total, status')
     */
    public function selectRaw(string $expression): self
    {
        $this->selectRawExpr = $expression;
        return $this;
    }

    /**
     * Append a correlated COUNT subquery column to the SELECT list.
     *
     * Produces: `(SELECT COUNT(*) FROM `relatedTable`
     *             WHERE `relatedTable`.`foreignKey` = `thisTable`.`pk`) AS `alias``
     *
     * Triggers the complex execution path (executeComplex) automatically.
     * Falls back to 'id' when the parent DataStore has no primary key configured.
     *
     * @param  string      $relatedTable  Table to count rows from
     * @param  string      $foreignKey    FK column in the related table
     * @param  string|null $alias         Result column alias (default: "{relatedTable}_count")
     */
    public function withCount(string $relatedTable, string $foreignKey, ?string $alias = null): self
    {
        $alias       = $alias ?? $relatedTable . '_count';
        $parentTable = $this->dataStore->objectName;
        $pk          = array_keys($this->dataStore->getPrimaryKey());
        $pkField     = !empty($pk) ? $pk[0] : 'id';

        $qRelated  = $this->quoteIdentifier($relatedTable);
        $qFk       = $this->quoteIdentifier($foreignKey);
        $qParent   = $this->quoteIdentifier($parentTable);
        $qPk       = $this->quoteIdentifier($pkField);
        $qAlias    = $this->quoteIdentifier($alias);

        $subSql = "(SELECT COUNT(*) FROM {$qRelated}"
                . " WHERE {$qRelated}.{$qFk} = {$qParent}.{$qPk})";

        $existing            = $this->selectRawExpr ?? "{$qParent}.*";
        $this->selectRawExpr = $existing . ", {$subSql} AS {$qAlias}";

        return $this;
    }

    // -------------------------------------------------------------------------
    // Execution — result sets
    // -------------------------------------------------------------------------

    /**
     * Execute and return all matching rows as a DataStoreCollection.
     */
    public function get(): DataStoreCollection
    {
        $this->applyFilters();

        if ($this->groupByField !== null || $this->havingExpr !== null || $this->selectRawExpr !== null || !empty($this->jsonOrderBys)) {
            return new DataStoreCollection($this->executeComplex());
        }

        $whereStr    = $this->buildWhereString();
        $conditions  = $whereStr !== '' ? $whereStr : [];
        $orderField  = $this->buildOrderField();
        $orderDir    = $this->buildOrderDir();

        return $this->dataStore->find(
            $conditions,
            $this->limitVal,
            $this->offsetVal,
            $orderField,
            $orderDir
        );
    }

    /**
     * Fetch a single page of results.
     *
     * @param  int $perPage  Rows per page
     * @param  int $page     1-based page number
     */
    public function paginate(int $perPage, int $page = 1): PaginatedResult
    {
        $perPage = max(1, $perPage);
        $page    = max(1, $page);
        $total   = $this->count();
        $offset  = ($page - 1) * $perPage;

        $rows = $this->limit($perPage)->offset($offset)->get()->toArray();

        return new PaginatedResult($rows, $total, $perPage, $page);
    }

    /**
     * Return a flat array of a single column's values.
     */
    public function pluck(string $column): array
    {
        $rows = $this->get()->toArray();
        $out  = [];
        foreach ($rows as $row) {
            if (is_array($row) && array_key_exists($column, $row)) {
                $out[] = $row[$column];
            } elseif (is_object($row) && isset($row->{$column})) {
                $out[] = $row->{$column};
            }
        }
        return $out;
    }

    /**
     * Process rows in batches without loading everything into memory.
     *
     * @param  int      $size      Batch size
     * @param  callable $callback  function(DataStoreCollection $batch): void  Return false to stop.
     */
    public function chunk(int $size, callable $callback): void
    {
        $size   = max(1, $size);
        $offset = 0;

        while (true) {
            $batch = $this->limit($size)->offset($offset)->get();
            if ($batch->isEmpty()) {
                break;
            }
            $result = $callback($batch);
            if ($result === false) {
                break;
            }
            if ($batch->count() < $size) {
                break;
            }
            $offset += $size;
        }
    }

    // -------------------------------------------------------------------------
    // Aggregates
    // -------------------------------------------------------------------------

    /** COUNT(*) */
    public function count(): int
    {
        $this->applyFilters();
        return (int) $this->aggregate('COUNT', '*');
    }

    /** SUM(column) */
    public function sum(string $column)
    {
        return $this->aggregate('SUM', $column);
    }

    /** AVG(column) */
    public function avg(string $column)
    {
        return $this->aggregate('AVG', $column);
    }

    /** MIN(column) */
    public function min(string $column)
    {
        return $this->aggregate('MIN', $column);
    }

    /** MAX(column) */
    public function max(string $column)
    {
        return $this->aggregate('MAX', $column);
    }

    // -------------------------------------------------------------------------
    // Existence check
    // -------------------------------------------------------------------------

    /** Return true if any rows match the current conditions. */
    public function exists(): bool
    {
        return $this->count() > 0;
    }

    // -------------------------------------------------------------------------
    // First row
    // -------------------------------------------------------------------------

    /** Return the first matching row or null. */
    public function first(): ?\Taphra\DataStoreRow
    {
        return $this->limit(1)->get()->first();
    }

    // -------------------------------------------------------------------------
    // SQL export
    // -------------------------------------------------------------------------

    /**
     * Build and return the full SELECT SQL string for use as a subquery.
     * Requires an active database connection.
     *
     * @return string  Full SELECT statement without trailing semicolon
     */
    public function toSql(): string
    {
        $select = $this->selectRawExpr !== null ? $this->selectRawExpr : '*';
        return $this->buildSqlQuery($select)->toSqlString();
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    /**
     * Apply registered global filters to this builder.
     *
     * Filters are callables registered via DataStore::addFilter().  Each callable
     * receives this builder and may add WHERE conditions, ordering, etc.
     *
     * Idempotent — subsequent calls are no-ops (flag prevents double-application).
     */
    private function applyFilters(): void
    {
        if ($this->filtersApplied) {
            return;
        }
        $this->filtersApplied = true;

        if ($this->unfilteredAll) {
            return;
        }

        $filters = $this->dataStore::getFilters();
        foreach ($filters as $name => $fn) {
            if (in_array($name, $this->unfilteredNames, true)) {
                continue;
            }
            $fn($this);
        }
    }

    /**
     * Build a SqlQuery for the complex path (aggregates / groupBy / having / selectRaw).
     *
     * WHERE conditions are forwarded as a pre-rendered Criteria expression so
     * that all the escaping and operator logic already in buildWhereString() is
     * reused.  Everything else (groupBy, having, orderBy, limit/offset) is
     * handled by SqlQuery's own fluent API, which delegates quoting and
     * driver-specific syntax to the active SQL adapter.
     *
     * @param  string $select  The SELECT expression (e.g. "*", "COUNT(*) AS _agg")
     * @return SqlQuery
     */
    private function buildSqlQuery(string $select = '*'): SqlQuery
    {
        $q = (new SqlQuery($this->getConnection()))
                 ->select($select)
                 ->from($this->dataStore->objectName);

        // WHERE — pass pre-rendered SQL as a raw Criteria expression
        $whereStr = $this->buildWhereString();
        if ($whereStr !== '') {
            $q->where(new Criteria($whereStr, '', ''));
        }

        // GROUP BY
        if ($this->groupByField !== null) {
            $q->groupBy($this->groupByField);
        }

        // HAVING — SqlQuery::having() accepts a raw string via toCriteriaObject()
        if ($this->havingExpr !== null) {
            $q->having($this->havingExpr);
        }

        // ORDER BY — regular columns
        foreach ($this->orderBys as $ob) {
            $q->orderBy($ob['field'], $ob['dir']);
        }
        // ORDER BY — JSON expressions (appended as raw ORDER BY strings via SqlRawFragment)
        foreach ($this->jsonOrderBys as $rawOrder) {
            // Append raw ORDER BY expression; SqlQuery::orderBy() expects a column name,
            // so we use a raw fragment approach via selectRaw-style injection on the order list.
            // Pass the raw expression directly as the "field"; it will not be quoted since
            // it contains parentheses (the adapter's quoteColumnRef() passes expressions through).
            $q->orderBy($rawOrder, '');
        }

        // LIMIT / OFFSET
        if ($this->limitVal > 0) {
            $q->limit($this->limitVal, $this->offsetVal);
        }

        return $q;
    }

    /**
     * Run an aggregate SQL function and return the scalar result.
     */
    private function aggregate(string $fn, string $column)
    {
        $col    = $column === '*' ? '*' : $column;
        $result = $this->buildSqlQuery("$fn($col) AS _agg")->fetch(false, false);
        return isset($result['_agg']) ? $result['_agg'] : 0;
    }

    /**
     * Execute a complex query (groupBy / having / selectRaw) returning an array.
     */
    private function executeComplex(): array
    {
        $select = $this->selectRawExpr !== null ? $this->selectRawExpr : '*';
        $result = $this->buildSqlQuery($select)->fetch(true, false);
        return $result ?: [];
    }

    /**
     * Build the WHERE clause string from accumulated conditions.
     * Values are escaped via the connection's escapeValue().
     */
    private function buildWhereString(): string
    {
        if (empty($this->wheres)) {
            return '';
        }

        $conn  = $this->getConnection();
        $parts = [];

        foreach ($this->wheres as $i => $w) {
            if (isset($w['raw'])) {
                $sql = (string) $w['raw'];
            } else {
                $field = $this->quoteIdentifier((string) $w['field']);
                $op    = strtoupper((string) $w['op']);
                $val   = $w['value'];

                if ($op === 'IS NULL' || $op === 'IS NOT NULL') {
                    $sql = "$field $op";
                } elseif ($val === null) {
                    $sql = "$field IS NULL";
                } elseif ($op === 'IN_SUBQUERY' || $op === 'NOT_IN_SUBQUERY') {
                    $opStr  = $op === 'IN_SUBQUERY' ? 'IN' : 'NOT IN';
                    $subSql = ($val instanceof DataStoreQueryBuilder) ? $val->toSql() : (string) $val;
                    $sql    = "$field $opStr ($subSql)";
                } elseif ($op === 'IN' || $op === 'NOT IN') {
                    $list = implode(', ', array_map(function ($v) use ($conn) {
                        return "'" . $conn->escapeValue((string) $v) . "'";
                    }, (array) $val));
                    $sql = "$field $op ($list)";
                } elseif (is_int($val) || is_float($val)) {
                    $sql = "$field $op $val";
                } else {
                    $escaped = $conn->escapeValue((string) $val);
                    $sql     = "$field $op '$escaped'";
                }
            }

            if ($i > 0) {
                $parts[] = $w['connector'] . ' ' . $sql;
            } else {
                $parts[] = $sql;
            }
        }

        return implode(' ', $parts);
    }

    /** Build the ORDER BY field string for DataStore::find(). */
    private function buildOrderField()
    {
        if (empty($this->orderBys)) {
            return false;
        }
        if (count($this->orderBys) === 1) {
            return $this->orderBys[0]['field'];
        }
        // Multiple: combine as "field1 DIR1, field2 DIR2" — passed as the field arg
        $parts = [];
        foreach ($this->orderBys as $ob) {
            $parts[] = $this->quoteIdentifier($ob['field']) . ' ' . $ob['dir'];
        }
        return implode(', ', $parts);
    }

    /** Build the ORDER BY direction string for DataStore::find(). */
    private function buildOrderDir(): string
    {
        if (count($this->orderBys) === 1) {
            return $this->orderBys[0]['dir'];
        }
        // Direction already included in orderField for multi-column sort
        return '';
    }

    /**
     * Wrap an identifier (table/column name) in the quote characters
     * appropriate for the active database type.
     * Falls back to backticks when no connection is available (e.g. toSql()
     * called without an active DataStore connection).
     */
    private function quoteIdentifier(string $id): string
    {
        $cm = $this->dataStore->connectionManager;
        if ($cm) {
            try {
                return $cm->getConnection()->quoteIdentifier($id);
            } catch (\Exception $e) {
                // fall through to backtick default
            }
        }
        return '`' . str_replace(['`', '"', '[', ']'], '', $id) . '`';
    }

    /**
     * Return the underlying DatabaseConnection.
     * @throws DataStoreException if no connection is available.
     */
    private function getConnection(): DatabaseConnection
    {
        $cm = $this->dataStore->connectionManager;
        if (!$cm) {
            throw new DataStoreException(
                'DataStore has no connection; cannot execute query builder statement.'
            );
        }
        return $cm->getConnection();
    }
}
