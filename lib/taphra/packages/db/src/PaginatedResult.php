<?php
namespace Taphra;

/**
 * Immutable value object returned by DataStore::paginate() and DataStoreQueryBuilder::paginate().
 *
 * Carries the page's rows together with all metadata needed to render
 * pagination controls: current page, last page, total count, and URL helpers.
 *
 *   $page = UserDataStore::paginate(20);
 *   foreach ($page->items as $row) { ... }
 *   echo "Showing {$page->from()}–{$page->to()} of {$page->total}";
 *   echo $html->pagination($page, '/users');
 */
class PaginatedResult
{
    /** @var array  The page's rows */
    public $items;

    /** @var int  Total row count (across all pages) */
    public $total;

    /** @var int  Rows per page */
    public $perPage;

    /** @var int  Current 1-based page number */
    public $currentPage;

    /** @var int  Last page number (= ceil(total / perPage)) */
    public $lastPage;

    /** @var bool  True when there is a next page */
    public $hasMore;

    /**
     * @param array $items        Rows for the current page.
     * @param int   $total        Total row count across all pages.
     * @param int   $perPage      Rows per page (minimum 1).
     * @param int   $currentPage  1-based current page number (minimum 1).
     */
    public function __construct(array $items, int $total, int $perPage, int $currentPage)
    {
        $this->items       = $items;
        $this->total       = $total;
        $this->perPage     = max(1, $perPage);
        $this->currentPage = max(1, $currentPage);
        $this->lastPage    = (int) ceil($total / $this->perPage);
        if ($this->lastPage < 1) {
            $this->lastPage = 1;
        }
        $this->hasMore = $this->currentPage < $this->lastPage;
    }

    /**
     * Return the URL for the next page, or null if there is no next page
     * or $base is empty.
     */
    public function nextPageUrl(string $base = '', string $pageParam = 'page'): ?string
    {
        if (!$this->hasMore || $base === '') {
            return null;
        }
        $sep = (strpos($base, '?') !== false) ? '&' : '?';
        return $base . $sep . $pageParam . '=' . ($this->currentPage + 1);
    }

    /**
     * Return the URL for the previous page, or null if on the first page
     * or $base is empty.
     */
    public function prevPageUrl(string $base = '', string $pageParam = 'page'): ?string
    {
        if ($this->currentPage <= 1 || $base === '') {
            return null;
        }
        $sep = (strpos($base, '?') !== false) ? '&' : '?';
        return $base . $sep . $pageParam . '=' . ($this->currentPage - 1);
    }

    /**
     * Return the 1-based position of the first row on this page, or 0 when empty.
     * Useful for "Showing X–Y of Z results" summaries.
     */
    public function from(): int
    {
        if ($this->total === 0) {
            return 0;
        }
        return ($this->currentPage - 1) * $this->perPage + 1;
    }

    /**
     * Return the 1-based position of the last row on this page.
     */
    public function to(): int
    {
        return min($this->currentPage * $this->perPage, $this->total);
    }

    /**
     * Pagination metadata only (no rows): total, per_page, current_page,
     * last_page, has_more. Safe to put in an API response next to the
     * transformed items.
     */
    public function meta(): array
    {
        $meta = $this->toArray();
        unset($meta['items']);
        return $meta;
    }

    /** Return the result as a plain associative array. */
    public function toArray(): array
    {
        return [
            'items'        => $this->items,
            'total'        => $this->total,
            'per_page'     => $this->perPage,
            'current_page' => $this->currentPage,
            'last_page'    => $this->lastPage,
            'has_more'     => $this->hasMore,
        ];
    }
}
