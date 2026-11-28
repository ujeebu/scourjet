<?php
namespace App\Lib\Harvester\Paginate;

/** Built-in: increment an existing page-number param (page/pageNum_Re_av/pg), else append ?page=N. */
final class ParamPaginator implements Paginator
{
    public function next(string $currentUrl, int $currentPage, ?string $currentHtml = null): ?string
    {
        return self::paginatedUrl($currentUrl, $currentPage + 1);
    }

    public static function paginatedUrl(string $url, int $n): string
    {
        if (preg_match('/[?&]([a-z_]*page[a-z_]*|pg)=\d+/i', $url)) {
            return preg_replace('/([?&](?:[a-z_]*page[a-z_]*|pg)=)\d+/i', '${1}' . $n, $url, 1);
        }
        if (preg_match('#/page/\d+#i', $url)) {
            return preg_replace('#/page/\d+#i', '/page/' . $n, $url);
        }
        return $url . (str_contains($url, '?') ? '&' : '?') . 'page=' . $n;
    }

    /**
     * The first page of a paginated list when $url is a later page of it (page 2 on), else null: a
     * page-number param set back to 1 (so the walk numbers the next pages as the site does), or a
     * `/page/N` path segment taken out (the list's own address; `path` true: its later pages are
     * `/page/N` again, pathPage()).
     *
     * @return ?array{url: string, path: bool}
     */
    public static function firstPage(string $url): ?array
    {
        if (preg_match('/[?&](?:[a-z_]*page[a-z_]*|pg)=(\d+)/i', $url, $m) && (int) $m[1] >= 2) {
            return ['url' => self::paginatedUrl($url, 1), 'path' => false];
        }
        if (preg_match('#/page/(\d+)/?(?=$|[?\#])#i', $url, $m) && (int) $m[1] >= 2) {
            return ['url' => (string) preg_replace('#/page/\d+/?(?=$|[?\#])#i', '/', $url, 1), 'path' => true];
        }
        return null;
    }

    /** Page $n of a list whose later pages are `/page/N` path segments (firstPage's `path`), from its first page's address. */
    public static function pathPage(string $firstUrl, int $n): string
    {
        $parts = preg_split('/(?=[?#])/', $firstUrl, 2) ?: [$firstUrl];
        return rtrim($parts[0], '/') . '/page/' . $n . ($parts[1] ?? '');
    }
}
