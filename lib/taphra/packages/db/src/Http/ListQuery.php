<?php
namespace Taphra\Http;

use Taphra\DataStore;
use Taphra\PaginatedResult;
use Taphra\DataStoreQueryBuilder;

/**
 * Fluent helper for building filtered, sorted, paginated index queries.
 *
 * Reads search/sort/page parameters from the current HTTP request ($_GET).
 * Declare which columns are searchable and sortable; execute with paginate()
 * or apply() to get a configured query builder for further composition.
 *
 * ## Typical usage
 *
 *   // In an index controller action:
 *   $list = ListQuery::fromRequest()
 *       ->searchable(['name', 'email'])
 *       ->sortable(['name', 'email', 'created_at'], 'created_at', 'desc')
 *       ->paginate(new UserDataStore(), 20);
 *
 *   // In the view:
 *   echo $html->pagination($list, '/users');
 *   foreach ($list->items as $user) { ... }
 *
 * ## Adding fixed filters
 *
 *   ListQuery::fromRequest()
 *       ->where('active', 1)
 *       ->searchable(['name'])
 *       ->paginate(new UserDataStore(), 20);
 *
 * ## Without pagination (e.g. export)
 *
 *   $rows = ListQuery::fromRequest()
 *       ->searchable(['name'])
 *       ->apply(new UserDataStore())
 *       ->get();   // DataStoreCollection
 *
 * ## Request parameters recognised
 *
 *   ?search=alice   — LIKE '%alice%' across searchable columns (OR)
 *   ?sort=name      — ORDER BY name (must be in sortable list)
 *   ?dir=desc       — sort direction (asc or desc)
 *   ?page=2         — page number (used by paginate())
 */
class ListQuery
{
    /** @var string[]  Columns the LIKE search is applied to */
    private $searchColumns = [];

    /** @var string[]  Allowed sort columns */
    private $sortableColumns = [];

    /** @var string  Default ORDER BY column */
    private $defaultSort = '';

    /** @var string  Default sort direction ('ASC' or 'DESC') */
    private $defaultDir = 'ASC';

    /** @var array  Fixed WHERE conditions always applied regardless of request */
    private $fixedConditions = [];

    // ── Factory ──────────────────────────────────────────────────────────────

    /**
     * Create a new ListQuery bound to the current HTTP request.
     *
     * @return static
     */
    public static function fromRequest(): self
    {
        return new static();
    }

    // ── Configuration ────────────────────────────────────────────────────────

    /**
     * Declare columns that can be searched via ?search=keyword.
     *
     * A LIKE '%keyword%' condition is OR'd across all listed columns.
     * Columns not listed here are never searched — even if ?search is present.
     *
     * @param  string[] $columns  Column names to search.
     * @return $this
     */
    public function searchable(array $columns): self
    {
        $this->searchColumns = $columns;
        return $this;
    }

    /**
     * Declare columns that can be sorted via ?sort=column&dir=asc|desc.
     *
     * Columns not listed here are ignored even if ?sort names them — this
     * prevents callers from sorting on arbitrary DB columns.
     *
     * @param  string[] $columns      Allowed sort column names.
     * @param  string   $defaultSort  Column used when ?sort is absent or invalid.
     *                                Defaults to the first listed column.
     * @param  string   $defaultDir   Direction when ?dir is absent or invalid ('asc'|'desc').
     * @return $this
     */
    public function sortable(array $columns, string $defaultSort = '', string $defaultDir = 'asc'): self
    {
        $this->sortableColumns = $columns;
        $this->defaultSort     = $defaultSort !== '' ? $defaultSort : ($columns[0] ?? '');
        $this->defaultDir      = strtolower($defaultDir) === 'desc' ? 'DESC' : 'ASC';
        return $this;
    }

    /**
     * Add a fixed WHERE condition that is always applied regardless of request params.
     *
     * Call multiple times to stack conditions (all are AND'd).
     *
     * @param  string $field  Column name.
     * @param  mixed  $value  Expected value.
     * @return $this
     */
    public function where(string $field, mixed $value): self
    {
        $this->fixedConditions[$field] = $value;
        return $this;
    }

    // ── Execution ────────────────────────────────────────────────────────────

    /**
     * Build and return a configured DataStoreQueryBuilder.
     *
     * The builder has all fixed conditions, search, and sort applied.
     * Call get(), paginate(), count(), etc. on the returned builder.
     *
     * @param  DataStore $dataStore
     * @return DataStoreQueryBuilder
     */
    public function apply(DataStore $dataStore): DataStoreQueryBuilder
    {
        $qb = $dataStore->query();

        // Fixed WHERE conditions
        foreach ($this->fixedConditions as $field => $value) {
            $qb->where($field, $value);
        }

        // Search — LIKE '%q%' OR'd across searchable columns
        $search = isset($_GET['search']) ? trim((string) $_GET['search']) : '';
        if ($search !== '' && !empty($this->searchColumns)) {
            // Escape the search term for a LIKE expression
            $escaped = $this->escapeLike($dataStore, $search);
            $parts   = [];
            foreach ($this->searchColumns as $col) {
                $parts[] = '`' . str_replace('`', '', $col) . "` LIKE '%{$escaped}%'";
            }
            // Pass as a single raw OR expression
            $qb->where(implode(' OR ', $parts));
        }

        // Sort — validate against the allowlist before applying
        if (!empty($this->sortableColumns)) {
            $reqSort = isset($_GET['sort']) ? (string) $_GET['sort'] : '';
            $reqDir  = isset($_GET['dir'])  ? strtolower((string) $_GET['dir']) : '';

            $col = in_array($reqSort, $this->sortableColumns, true) ? $reqSort : $this->defaultSort;
            $dir = in_array($reqDir, ['asc', 'desc'], true) ? strtoupper($reqDir) : $this->defaultDir;

            if ($col !== '') {
                $qb->orderBy($col, $dir);
            }
        }

        return $qb;
    }

    /**
     * Apply conditions, paginate, and return a PaginatedResult.
     *
     * The current page is read from $_GET['page'] automatically.
     *
     * @param  DataStore $dataStore
     * @param  int       $perPage   Rows per page (default 20).
     * @return PaginatedResult
     */
    public function paginate(DataStore $dataStore, int $perPage = 20): PaginatedResult
    {
        $page = max(1, (int) ($_GET['page'] ?? 1));
        return $this->apply($dataStore)->paginate($perPage, $page);
    }

    // ── Internal ─────────────────────────────────────────────────────────────

    /**
     * Escape a search term for safe use inside a LIKE expression.
     *
     * Uses the DataStore connection's escapeValue() when available; falls back
     * to a manual escape of the three LIKE meta-characters (%, _, \).
     *
     * @param  DataStore $dataStore
     * @param  string    $value
     * @return string
     */
    private function escapeLike(DataStore $dataStore, string $value): string
    {
        // Escape LIKE wildcards first so they are treated as literals
        $value = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);

        // Let the connection escape remaining special characters (quotes, etc.)
        if ($dataStore->connectionManager) {
            try {
                return $dataStore->connectionManager->getConnection()->escapeValue($value);
            } catch (\Throwable $e) {
                // fall through
            }
        }

        return addslashes($value);
    }
}
