<?php
namespace Taphra;

use Taphra\Db\DataStoreException;
use Taphra\Db\DbException;

/**
 * Fluent query builder for DataStore.
 *
 * Returned by $dataStore->query() (an instance method) and by static builder
 * calls on a DataStore class such as UserDataStore::where(...). Chain
 * conditions and execute with get(), paginate(), exists(), or the aggregate
 * methods.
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

    /** @var array<int, array{0: string, 1: array}>  Raw WHERE fragments with '?' bindings */
    private array $rawWheres = [];

    /** @var array<int, array{0: string, 1: array}>  Raw ORDER BY fragments with '?' bindings */
    private array $rawOrders = [];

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
     * WHERE conditions after the DataStore's beforeFind() hook (SoftDeletes
     * adds "deleted_at IS NULL" there), computed once per builder so count()
     * and get() agree. ['ok' => bool, 'conditions' => mixed]
     */
    private ?array $hooked = null;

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
     *   PostDataStore::whereHas('comments', 'post_id')->get();
     *
     *   // Posts with at least one approved comment (raw extra condition):
     *   PostDataStore::whereHas('comments', 'post_id', 'approved = 1')->get();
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
     *   UserDataStore::whereHasCount('orders', 'user_id', '>', 5)->get();
     *
     *   // Posts with no comments:
     *   (new PostDataStore())->query()->whereHasCount('comments', 'post_id', '=', 0)->get();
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

    /**
     * Record a condition for where() and orWhere(). $argc is the number of
     * arguments the caller passed: a Criteria (its values are bound), one
     * argument (a raw SQL expression, trusted code only), two (field = value)
     * or three (field, operator, value). The operator is checked now; the field
     * is quoted and the value bound when the query is built.
     *
     * @throws \Taphra\Db\DbException  On an operator that is not allowed.
     */
    private function addWhere(string $connector, mixed $field, mixed $op, mixed $value, int $argc): self
    {
        if ($field instanceof Criteria) {
            // A Criteria is rendered with bound values when the query is built.
            $this->wheres[] = ['connector' => $connector, 'criteria' => $field];
            return $this;
        }

        if ($argc === 1) {
            // Raw expression (trusted code only)
            $this->wheres[] = ['connector' => $connector, 'raw' => (string) $field];
            return $this;
        }

        if ($argc === 2) {
            // 2-arg form: where('field', 'value') → field = value
            $value = $op;
            $op    = '=';
        }

        // Reject an operator that is not a comparison operator up front.
        DatabaseConnection::normalizeOperator($op);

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
        [$sql, $bindings] = $this->buildJsonExtractSql($column, $path, '=', $value, 'contains');
        $this->wheres[] = ['connector' => 'AND', 'raw' => $sql, 'bindings' => $bindings];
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
        [$sql, $bindings] = $this->buildJsonExtractSql($column, $path, $op, $value, 'path');
        $this->wheres[] = ['connector' => 'AND', 'raw' => $sql, 'bindings' => $bindings];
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
     * Split and validate a dot-notation JSON path. Each segment must be
     * [A-Za-z0-9_]; an all-digit segment is an array index.
     *
     * @return string[]
     * @throws DataStoreException on an invalid path
     * @internal
     */
    private function jsonPathSegments(string $path): array
    {
        $segments = explode('.', $path);
        foreach ($segments as $seg) {
            if (!preg_match('/^[A-Za-z0-9_]+$/', $seg)) {
                throw new DataStoreException(
                    "Invalid JSON path '{$path}': segments may only contain letters, digits and _ (dot-separated)."
                );
            }
        }
        return $segments;
    }

    /** '$.a.b[0]' (MySQL / SQLite / MSSQL path syntax) from validated segments. @internal */
    private function jsonDollarPath(array $segments): string
    {
        $out = '$';
        foreach ($segments as $seg) {
            $out .= ctype_digit($seg) ? '[' . $seg . ']' : '.' . $seg;
        }
        return $out;
    }

    /** '{a,b,0}' (PostgreSQL text[] path) from validated segments. @internal */
    private function jsonPgPath(array $segments): string
    {
        return '{' . implode(',', $segments) . '}';
    }

    /** Quoted, validated JSON column reference. @internal */
    private function jsonColumn(string $column): string
    {
        if (!DatabaseConnection::isValidIdentifier($column)) {
            throw new DataStoreException("Invalid JSON column name '{$column}'.");
        }
        return $this->quoteIdentifier($column);
    }

    /**
     * Build the driver-specific JSON extraction SQL for WHERE clauses.
     * The column and path are validated; the value is bound.
     *
     * @return array{0: string, 1: array}  [sql, bindings]
     * @internal
     */
    private function buildJsonExtractSql(string $column, string $path, string $op, mixed $value, string $mode): array
    {
        $typeId   = $this->getConnection()->getTypeId();
        $segments = $this->jsonPathSegments($path);
        $col      = $this->jsonColumn($column);
        $numeric  = is_int($value) || is_float($value);

        switch ($typeId) {
            case \Taphra\DatabaseConnection::CONNTYPE_MYSQL:
                $jsonPath = $this->jsonDollarPath($segments);
                if ($mode === 'contains') {
                    return ["JSON_CONTAINS({$col}, ?, '{$jsonPath}')", [json_encode($value)]];
                }
                return ["JSON_UNQUOTE(JSON_EXTRACT({$col}, '{$jsonPath}')) {$op} ?", [$value]];

            case \Taphra\DatabaseConnection::CONNTYPE_POSTGRES:
                $expr = "{$col} #>> '" . $this->jsonPgPath($segments) . "'";
                if ($numeric) {
                    return ["({$expr})::numeric {$op} ?", [$value]];
                }
                return ["{$expr} {$op} ?", [is_bool($value) ? ($value ? 'true' : 'false') : $value]];

            case \Taphra\DatabaseConnection::CONNTYPE_SQLITE:
                return ["json_extract({$col}, '" . $this->jsonDollarPath($segments) . "') {$op} ?", [$value]];

            case \Taphra\DatabaseConnection::CONNTYPE_MSSQL:
                return ["JSON_VALUE({$col}, '" . $this->jsonDollarPath($segments) . "') {$op} ?", [$value]];

            default:
                return ["JSON_EXTRACT({$col}, '" . $this->jsonDollarPath($segments) . "') {$op} ?", [$value]];
        }
    }

    /**
     * Build the driver-specific JSON key-exists SQL (column and path validated).
     *
     * @internal
     */
    private function buildJsonHasSql(string $column, string $path): string
    {
        $typeId   = $this->getConnection()->getTypeId();
        $segments = $this->jsonPathSegments($path);
        $col      = $this->jsonColumn($column);
        $jsonPath = $this->jsonDollarPath($segments);

        switch ($typeId) {
            case \Taphra\DatabaseConnection::CONNTYPE_MYSQL:
                return "JSON_CONTAINS_PATH({$col}, 'one', '{$jsonPath}')";

            case \Taphra\DatabaseConnection::CONNTYPE_POSTGRES:
                // #> returns SQL NULL only when the path is absent (a JSON null is 'null').
                // The ? operator is avoided: PDO would read it as a placeholder.
                return "({$col} #> '" . $this->jsonPgPath($segments) . "') IS NOT NULL";

            case \Taphra\DatabaseConnection::CONNTYPE_SQLITE:
                return "json_type({$col}, '{$jsonPath}') IS NOT NULL";

            case \Taphra\DatabaseConnection::CONNTYPE_MSSQL:
                return "JSON_PATH_EXISTS({$col}, '{$jsonPath}') = 1";

            default:
                return "JSON_CONTAINS_PATH({$col}, 'one', '{$jsonPath}')";
        }
    }

    /**
     * Build just the extraction expression (without the comparison) for ORDER BY.
     * Column and path are validated.
     *
     * @internal
     */
    private function buildJsonExtractExpr(string $column, string $path): string
    {
        $typeId   = $this->getConnection()->getTypeId();
        $segments = $this->jsonPathSegments($path);
        $col      = $this->jsonColumn($column);
        $jsonPath = $this->jsonDollarPath($segments);

        switch ($typeId) {
            case \Taphra\DatabaseConnection::CONNTYPE_MYSQL:
                return "JSON_UNQUOTE(JSON_EXTRACT({$col}, '{$jsonPath}'))";

            case \Taphra\DatabaseConnection::CONNTYPE_POSTGRES:
                return "{$col} #>> '" . $this->jsonPgPath($segments) . "'";

            case \Taphra\DatabaseConnection::CONNTYPE_SQLITE:
                return "json_extract({$col}, '{$jsonPath}')";

            case \Taphra\DatabaseConnection::CONNTYPE_MSSQL:
                return "JSON_VALUE({$col}, '{$jsonPath}')";

            default:
                return "JSON_EXTRACT({$col}, '{$jsonPath}')";
        }
    }

    // -------------------------------------------------------------------------
    // Ordering / paging
    // -------------------------------------------------------------------------

    /**
     * ORDER BY a column (table.column allowed). The column name is validated
     * and quoted; use orderByRaw() for expressions.
     *
     * @throws DataStoreException when $field is not a column name
     */
    public function orderBy(string $field, string $dir = 'ASC'): self
    {
        $this->assertColumn($field, 'orderBy');
        $this->orderBys[] = ['field' => $field, 'dir' => strtoupper(trim($dir)) === 'DESC' ? 'DESC' : 'ASC'];
        return $this;
    }

    /** Return at most $n rows; 0, the default, means no limit. */
    public function limit(int $n): self
    {
        $this->limitVal = max(0, $n);
        return $this;
    }

    /** Skip the first $n rows. */
    public function offset(int $n): self
    {
        $this->offsetVal = max(0, $n);
        return $this;
    }

    // -------------------------------------------------------------------------
    // Grouping
    // -------------------------------------------------------------------------

    /**
     * GROUP BY one or more columns ('status' or 'status, user_id'; table.column
     * allowed). Names are validated and quoted.
     *
     * @throws DataStoreException when a name is not a column name
     */
    public function groupBy(string $field): self
    {
        foreach (explode(',', $field) as $f) {
            $this->assertColumn(trim($f), 'groupBy');
        }
        $this->groupByField = $field;
        return $this;
    }

    /**
     * WHERE (col1 op ? OR col2 op ? ...) — the same bound value compared
     * against several columns, ORed together and ANDed with the rest.
     *
     *   ->whereAny(['name', 'email'], 'LIKE', '%ali%')
     *
     * @param string[] $columns
     */
    public function whereAny(array $columns, string $op, mixed $value): self
    {
        $op    = DatabaseConnection::normalizeOperator($op);
        $parts = [];
        $binds = [];
        foreach ($columns as $col) {
            $this->assertColumn((string) $col, 'whereAny');
            $parts[] = $this->quoteIdentifier((string) $col) . " {$op} ?";
            $binds[] = $value;
        }
        if (!empty($parts)) {
            $this->wheres[] = ['connector' => 'AND', 'raw' => '(' . implode(' OR ', $parts) . ')', 'bindings' => $binds];
        }
        return $this;
    }

    /**
     * Case-insensitive-agnostic "contains" search: (col1 LIKE ? OR ...) with
     * the term's % and _ (and [ on MSSQL) matched literally on every driver.
     *
     * @param string[] $columns
     */
    public function whereContains(array $columns, string $term): self
    {
        $pattern = '%' . self::escapeLike($term) . '%';
        $parts   = [];
        $binds   = [];
        foreach ($columns as $col) {
            $this->assertColumn((string) $col, 'whereContains');
            $parts[] = $this->quoteIdentifier((string) $col) . " LIKE ? ESCAPE '!'";
            $binds[] = $pattern;
        }
        if (!empty($parts)) {
            $this->wheres[] = ['connector' => 'AND', 'raw' => '(' . implode(' OR ', $parts) . ')', 'bindings' => $binds];
        }
        return $this;
    }

    /**
     * Escape LIKE wildcards with '!' (pair with ESCAPE '!'). '!' needs no
     * escaping inside a string literal on any supported driver, unlike '\'.
     */
    public static function escapeLike(string $term): string
    {
        return str_replace(['!', '%', '_', '['], ['!!', '!%', '!_', '!['], $term);
    }

    /**
     * Raw HAVING expression.  Values must be pre-escaped — for trusted code only.
     */
    public function having(string $rawExpression): self
    {
        $this->havingExpr = $rawExpression;
        return $this;
    }

    /**
     * Raw WHERE fragment with '?' bindings (ANDed with the other conditions).
     * Values are bound as prepared-statement parameters, never interpolated.
     * Forces the prepared-statement (complex) execution path.
     */
    public function whereRaw(string $sql, array $bindings = []): self
    {
        $this->rawWheres[] = [$sql, $bindings];
        return $this;
    }

    /**
     * Raw ORDER BY fragment with '?' bindings, appended after orderBy() entries.
     * e.g. orderByRaw("ts_rank(search, plainto_tsquery('english', ?)) DESC", [$term])
     */
    public function orderByRaw(string $sql, array $bindings = []): self
    {
        $this->rawOrders[] = [$sql, $bindings];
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
     *
     * Raw, grouped and JSON-ordered queries run as one SELECT of their own
     * but give the same result as the others: rows through the DataStore's
     * afterFind() (casts, DataStoreRow objects) in a collection of its class.
     */
    public function get(): DataStoreCollection
    {
        $this->applyFilters();

        if ($this->groupByField !== null || $this->havingExpr !== null || $this->selectRawExpr !== null
            || !empty($this->jsonOrderBys) || !empty($this->rawWheres) || !empty($this->rawOrders)) {
            $rows = $this->executeComplex();
            return $this->dataStore->finishFind($this->hookedConditions()['conditions'], $rows);
        }

        $hooked = $this->hookedConditions();
        if (!$hooked['ok']) {
            return new DataStoreCollection([], get_class($this->dataStore));
        }
        $orderField  = $this->buildOrderField();
        $orderDir    = $this->buildOrderDir();

        return $this->dataStore->findPrepared(
            $hooked['conditions'],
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
        // Keep the offset an int: a huge ?page would otherwise overflow to float.
        $page    = min($page, intdiv(PHP_INT_MAX, $perPage));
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

    /**
     * COUNT(*): the number of rows get() would return without limit() and
     * offset(). On a grouped query (groupBy() or having()) that is the
     * number of groups, so paginate() totals count groups too.
     */
    public function count(): int
    {
        $this->applyFilters();
        if ($this->groupByField !== null || $this->havingExpr !== null) {
            return $this->countGroups();
        }
        return (int) $this->aggregate('COUNT', '*');
    }

    /**
     * Number of rows a grouped query returns: the query (same SELECT, WHERE,
     * GROUP BY and HAVING, without ORDER BY or LIMIT) counted as a derived
     * table. Its values stay bound.
     */
    private function countGroups(): int
    {
        $select = $this->selectRawExpr !== null ? $this->selectRawExpr : '*';
        $st     = $this->buildSqlQuery($select, false, false)->toString();
        $sql    = is_array($st) ? ($st['sqlWithParams'] ?? $st['sql'] ?? '') : (string) $st;
        $values = is_array($st) ? array_values($st['values'] ?? []) : [];
        $row    = $this->getConnection()->query('SELECT COUNT(*) AS _agg FROM (' . $sql . ') _grouped', false, false, $values);
        return (int) (is_array($row) ? ($row['_agg'] ?? 0) : 0);
    }

    /**
     * SUM(column) over the matching rows.
     *
     * @throws DbException  On a grouped query (groupBy() or having()).
     */
    public function sum(string $column)
    {
        return $this->aggregate('SUM', $column);
    }

    /**
     * AVG(column) over the matching rows.
     *
     * @throws DbException  On a grouped query (groupBy() or having()).
     */
    public function avg(string $column)
    {
        return $this->aggregate('AVG', $column);
    }

    /**
     * MIN(column) over the matching rows.
     *
     * @throws DbException  On a grouped query (groupBy() or having()).
     */
    public function min(string $column)
    {
        return $this->aggregate('MIN', $column);
    }

    /**
     * MAX(column) over the matching rows.
     *
     * @throws DbException  On a grouped query (groupBy() or having()).
     */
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

    /**
     * The SELECT statement with '?' placeholders and its bindings, for running
     * it (or embedding it as a bound sub-query) without inlining values.
     *
     * @return array{sql: string, bindings: array}
     */
    public function toSqlWithBindings(): array
    {
        $select = $this->selectRawExpr !== null ? $this->selectRawExpr : '*';
        $st     = $this->buildSqlQuery($select)->toString();
        if (is_array($st)) {
            return ['sql' => $st['sqlWithParams'] ?? $st['sql'] ?? '', 'bindings' => array_values($st['values'] ?? [])];
        }
        return ['sql' => (string) $st, 'bindings' => []];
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
     * WHERE conditions are forwarded as one bound fragment (buildWhere()):
     * SQL with '?' placeholders plus the values to bind.  Everything else (groupBy, having, orderBy, limit/offset) is
     * handled by SqlQuery's own fluent API, which delegates quoting and
     * driver-specific syntax to the active SQL adapter.
     *
     * @param  string $select          The SELECT expression (e.g. "*", "COUNT(*) AS _agg")
     * @param  bool   $withOrderAndPage  false leaves out ORDER BY, LIMIT and OFFSET
     * @return SqlQuery
     */
    private function buildSqlQuery(string $select = '*', bool $forAggregate = false, bool $withOrderAndPage = true): SqlQuery
    {
        $q = (new SqlQuery($this->getConnection()))
                 ->select($select)
                 ->from($this->dataStore->objectName);

        // WHERE — one bound fragment (sql + bindings), after beforeFind()
        $hooked = $this->hookedConditions();
        if (!$hooked['ok']) {
            $q->where('1 = 0');
        } elseif (!empty($hooked['conditions'])) {
            $q->where($hooked['conditions']);
        }
        foreach ($this->rawWheres as [$sql, $bindings]) {
            $q->whereRaw($sql, $bindings);
        }

        // GROUP BY
        if ($this->groupByField !== null) {
            $q->groupBy($this->groupByField);
        }

        if ($forAggregate && $this->groupByField === null && $this->havingExpr === null) {
            // A plain aggregate (COUNT/SUM/...) ignores ORDER BY and LIMIT; an
            // ORDER BY on a non-aggregated column is an error on PostgreSQL.
            return $q;
        }

        // HAVING — SqlQuery::having() accepts a raw string via toCriteriaObject()
        if ($this->havingExpr !== null) {
            $q->having($this->havingExpr);
        }

        if (!$withOrderAndPage) {
            return $q;
        }

        // ORDER BY — regular columns
        foreach ($this->orderBys as $ob) {
            $q->orderBy($ob['field'], $ob['dir']);
        }
        // ORDER BY — JSON expressions (appended as raw ORDER BY strings via SqlRawFragment)
        foreach ($this->jsonOrderBys as $rawOrder) {
            // Built from a validated column and path (see buildJsonExtractExpr()).
            $q->orderByRaw($rawOrder);
        }
        foreach ($this->rawOrders as [$sql, $bindings]) {
            $q->orderByRaw($sql, $bindings);
        }

        // LIMIT / OFFSET
        if ($this->limitVal > 0) {
            $q->limit($this->limitVal, $this->offsetVal);
        } elseif ($this->offsetVal > 0) {
            $q->offset($this->offsetVal);
        }

        return $q;
    }

    /**
     * Run an aggregate SQL function and return the scalar result.
     *
     * SUM, AVG, MIN and MAX refuse a grouped query (groupBy() or having()):
     * it has one value per group, and returning one of them would be a
     * silently wrong number.
     *
     * @throws DbException  On a grouped query, for any function but COUNT.
     */
    private function aggregate(string $fn, string $column)
    {
        $this->applyFilters();
        if ($fn !== 'COUNT' && ($this->groupByField !== null || $this->havingExpr !== null)) {
            $method = strtolower($fn);
            throw new DbException(
                "$method() cannot run on a grouped query (groupBy() or having()): it has one value per group."
                . " Select the aggregate with selectRaw(), e.g. selectRaw('category, $fn(amount) AS total'),"
                . " and read one value per group with get()."
            );
        }
        if ($column !== '*') {
            $this->assertColumn($column, strtolower($fn));
        }
        $col    = $column === '*' ? '*' : $this->quoteIdentifier($column);
        $result = $this->buildSqlQuery("$fn($col) AS _agg", true)->fetch(false, false);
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
     * Build the WHERE clause from accumulated conditions as SQL with '?'
     * placeholders plus the values to bind. No value is ever written into
     * the SQL text.
     *
     * @return array{sql: string, bindings: array}
     */
    private function buildWhere(): array
    {
        if (empty($this->wheres)) {
            return ['sql' => '', 'bindings' => []];
        }

        $parts    = [];
        $bindings = [];

        foreach ($this->wheres as $i => $w) {
            if (isset($w['criteria'])) {
                $r   = $this->getConnection()->criteriaToParams($w['criteria']);
                if ($r['sql'] === '') {
                    continue;
                }
                $sql = '(' . $r['sql'] . ')';
                foreach ($r['values'] as $b) { $bindings[] = $b; }
            } elseif (isset($w['raw'])) {
                $sql = '(' . (string) $w['raw'] . ')';
                foreach ($w['bindings'] ?? [] as $b) { $bindings[] = $b; }
            } else {
                $field = $this->quoteIdentifier((string) $w['field']);
                $op    = strtoupper(trim(preg_replace('/\s+/', ' ', (string) $w['op'])));
                $val   = $w['value'];

                if ($op === 'IN_SUBQUERY' || $op === 'NOT_IN_SUBQUERY') {
                    $opStr = $op === 'IN_SUBQUERY' ? 'IN' : 'NOT IN';
                    if ($val instanceof DataStoreQueryBuilder) {
                        $sub = $val->toSqlWithBindings();
                        $sql = "$field $opStr (" . $sub['sql'] . ")";
                        foreach ($sub['bindings'] as $b) { $bindings[] = $b; }
                    } else {
                        throw new DataStoreException('whereInSubquery() needs a DataStoreQueryBuilder.');
                    }
                } else {
                    $op = DatabaseConnection::normalizeOperator($op);
                    if (is_array($val) && ($op === '=' || $op === '==')) {
                        $op = 'IN';
                    } elseif (is_array($val) && ($op === '!=' || $op === '<>')) {
                        $op = 'NOT IN';
                    }
                    if ($op === 'IS NULL' || $op === 'IS NOT NULL') {
                        $sql = "$field $op";
                    } elseif ($val === null) {
                        $sql = in_array($op, ['!=', '<>', 'IS NOT'], true) ? "$field IS NOT NULL" : "$field IS NULL";
                    } elseif ($op === 'IN' || $op === 'NOT IN') {
                        $list = array_values((array) $val);
                        if (empty($list)) {
                            $sql = $op === 'IN' ? '1 = 0' : '1 = 1';
                        } else {
                            $sql = "$field $op (" . implode(', ', array_fill(0, count($list), '?')) . ")";
                            foreach ($list as $v) { $bindings[] = $v; }
                        }
                    } elseif ($op === 'BETWEEN' || $op === 'NOT BETWEEN') {
                        if (!is_array($val) || count($val) !== 2) {
                            throw new DataStoreException("$op needs an array of two values.");
                        }
                        $sql = "$field $op ? AND ?";
                        foreach (array_values($val) as $v) { $bindings[] = $v; }
                    } elseif ($op === '') {
                        throw new DataStoreException('where() needs an operator when a value is given.');
                    } else {
                        $sql        = "$field $op ?";
                        $bindings[] = $val;
                    }
                }
            }

            if (!empty($parts)) {
                $parts[] = ($w['connector'] === 'OR' ? 'OR' : 'AND') . ' ' . $sql;
            } else {
                $parts[] = $sql;
            }
        }

        return ['sql' => implode(' ', $parts), 'bindings' => $bindings];
    }

    /**
     * The builder's WHERE conditions passed once through the DataStore's
     * beforeFind() hook. The WHERE fragment is rebuilt on every call, because
     * a sub-query builder (whereInSubquery()) can change after this builder
     * used it; beforeFind() runs again only when the fragment changed, so
     * count() + get() (paginate) and repeated get() calls (chunk) see the
     * same conditions and the hook's one-shot flags (withTrashed(),
     * onlyTrashed()) apply to the whole query.
     */
    private function hookedConditions(): array
    {
        $where = $this->buildWhere();
        if ($this->hooked === null || $this->hooked['where'] !== $where) {
            $conditions = $where['sql'] !== '' ? $this->whereCriteria($where) : [];
            $ok         = $this->dataStore->beforeFind($conditions);
            $this->hooked = ['ok' => (bool) $ok, 'conditions' => $conditions, 'where' => $where];
        }
        return $this->hooked;
    }

    /** One Criteria entry carrying the whole bound WHERE fragment. */
    private function whereCriteria(array $where): Criteria
    {
        $c = new Criteria();
        $c->add(new SqlRawFragment($where['sql'], $where['bindings']), '', '');
        return $c;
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
        // Multiple: "field1 DIR1, field2 DIR2" — validated names; SqlQuery
        // quotes each one.
        $parts = [];
        foreach ($this->orderBys as $ob) {
            $parts[] = $ob['field'] . ' ' . $ob['dir'];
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

    /** Throw a DataStoreException unless $name is a column name (table.column allowed). */
    private function assertColumn(string $name, string $method): void
    {
        if (!DatabaseConnection::isValidIdentifier($name)) {
            throw new DataStoreException(
                "{$method}(): invalid column name '{$name}' (letters, digits, _ and table.column only; use the *Raw() methods for expressions)."
            );
        }
    }

    /**
     * Wrap an identifier (table or column name, table.column allowed) in the
     * quote characters of the DataStore's database type, through its
     * connection. Falls back to backticks, with quote characters removed, when
     * no connection is available (e.g. toSql() called without an active
     * DataStore connection).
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
        return implode('.', array_map(
            fn($p) => '`' . str_replace(['`', '"', '[', ']'], '', $p) . '`',
            explode('.', $id)
        ));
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
