<?php
namespace App\Lib\Harvester\Paginate;

use Symfony\Component\DomCrawler\Crawler;

/** Follows the page's real "next" link (rel=next or a pager anchor) via symfony/dom-crawler. */
final class CrawlerPaginator implements Paginator
{
    /** @var list<string> */
    private const NEXT_LABELS = ['›', '»', '>', 'suivant', 'next', 'page suivante', 'older', 'plus'];

    public function __construct(private readonly \App\Lib\Harvester\Provider\ScrapeProvider $scraper) {}

    /** The country each page is read from (Read\PageCountry; null: none is sent). */
    private ?\App\Lib\Harvester\Read\PageCountry $country = null;

    public function useCountry(?\App\Lib\Harvester\Read\PageCountry $country): void
    {
        $this->country = $country;
    }

    public function next(string $currentUrl, int $currentPage, ?string $currentHtml = null): ?string
    {
        $html = $currentHtml;
        if ($html === null || $html === '') {
            try {
                $html = $this->scraper->fetch($currentUrl, $this->country?->apply($currentUrl, ['js' => 1]) ?? ['js' => 1]);
            } catch (\Throwable $e) {
                return null;
            }
        }
        return $this->findNext($html, $currentUrl, $currentPage);
    }

    private function findNext(string $html, string $base, int $currentPage): ?string
    {
        $crawler = new Crawler($html, $base);
        $want = (string) ($currentPage + 1);

        // 1) explicit rel="next"
        $rel = $crawler->filter('a[rel="next"], link[rel="next"]');
        if ($rel->count() > 0) {
            $href = $rel->first()->attr('href');
            if ($href) {
                return $this->absolute($href, $base);
            }
        }

        // 2) a pager anchor whose text is the next page number or a "next" glyph/word
        $found = null;
        $crawler->filter('a')->each(function (Crawler $a) use (&$found, $want) {
            if ($found !== null) {
                return;
            }
            $href = $a->attr('href');
            if (!$href) {
                return;
            }
            $text = mb_strtolower(trim($a->text('')));
            if ($text === $want || in_array($text, self::NEXT_LABELS, true)) {
                try {
                    $found = $a->link()->getUri();   // resolves against the crawler's base URI
                } catch (\Throwable $e) {
                    $found = $this->absolute($href, $a->getNode(0)?->ownerDocument?->documentURI ?: '');
                }
            }
        });
        return $found;
    }

    private function absolute(string $href, string $base): string
    {
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }
        if ($base === '') {
            return $href;
        }
        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($href, '/')) {
            return $origin . $href;
        }
        $path = $parts['path'] ?? '/';
        $dir = rtrim(substr($path, 0, strrpos($path, '/') ?: 0), '/');
        return $origin . $dir . '/' . $href;
    }
}
