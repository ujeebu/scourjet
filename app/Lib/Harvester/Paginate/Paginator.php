<?php
namespace App\Lib\Harvester\Paginate;

interface Paginator
{
    /**
     * The next page URL after the current one, or null to stop.
     *
     * @param string $currentUrl the page just processed
     * @param int $currentPage 1-based page number just processed
     * @param ?string $currentHtml the current page's HTML if available (else implementations may fetch)
     */
    public function next(string $currentUrl, int $currentPage, ?string $currentHtml = null): ?string;
}
