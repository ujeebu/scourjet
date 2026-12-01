<?php
namespace App\Test\SelfHosted;

use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};

/**
 * The web a self-hosted search reads in the provider tests, with nothing leaving the process: a made-up site of bakeries
 * (fixtures/site: a listing, its robots.txt, a private page it disallows) and stand-ins for the page and search providers,
 * each answering in its own API's shape: Ujeebu (GET /serp, /markdown, /scrape, credits in Ujb-credits), Serper (POST
 * /search), SerpApi (GET /search), ScrapingBee (GET /api/v1/ for a page, /api/v1/store/google for a search, Spb-Cost),
 * ZenRows (GET /v1/, X-Request-Credits), ScraperAPI (GET ?api_key=&url=, the page's HTML, sa-credit-cost), Zyte API (POST
 * /v1/extract, the page in base64 with the site's statusCode), Firecrawl (POST /v2/scrape and /v2/search, creditsUsed) and
 * Bright Data (POST /request: a Google address to its SERP zone, parsed results; a page to its Web Unlocker zone, its HTML
 * with the site's status in x-brd-status-code). The built-in fetcher reads the site directly. Every request is kept, with the provider it was sent to.
 */
final class FakeWeb implements HttpTransport
{
    public const SITE = 'https://bakeries.test';
    public const LISTING = self::SITE . '/list';
    public const PRIVATE = self::SITE . '/private/owners';

    /** @var list<array{to: string, url: string, headers: array<string, string>}> */
    public array $requests = [];

    /** The site's page at $url (its path under fixtures/site), or null. */
    public static function sitePage(string $url): ?string
    {
        if (!str_starts_with($url, self::SITE . '/') || parse_url($url, PHP_URL_QUERY) !== null) { return null; }   // one page each, no pagination
        $path = (string) parse_url($url, PHP_URL_PATH);
        $file = __DIR__ . '/fixtures/site' . ($path === '/list' ? '/list.html' : ($path === '/robots.txt' ? '/robots.txt' : (str_starts_with($path, '/private/') ? '/private.html' : '/none')));
        return is_file($file) ? (string) file_get_contents($file) : null;
    }

    /** The providers the requests were sent to, in order of first use. @return list<string> */
    public function providersUsed(): array
    {
        return array_values(array_unique(array_column($this->requests, 'to')));
    }

    /** Whether any request asked for $url (directly or through a provider). */
    public function asked(string $url): bool
    {
        foreach ($this->requests as $r) {
            if ($r['url'] === $url || str_contains($r['url'], rawurlencode($url))) { return true; }
        }
        return false;
    }

    public function get(string $url, array $headers = []): HttpResponse
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($host === 'api.ujeebu.com') {
            $this->requests[] = ['to' => 'ujeebu', 'url' => $url, 'headers' => $headers];
            return match ($path) {
                '/serp' => self::json(['organic_results' => [['title' => 'Bakeries of Testville', 'link' => self::LISTING, 'position' => 1,
                    'description' => 'Every bakery in Testville, with its phone'], ['title' => 'Owners of the bakeries', 'link' => self::PRIVATE, 'position' => 2,
                    'description' => 'Who owns each bakery']]], 5),
                '/markdown' => ($page = self::sitePage((string) ($q['url'] ?? ''))) !== null
                    ? self::json(['markdown' => self::markdownOf($page), 'fit_markdown' => self::markdownOf($page)], 1) : new HttpResponse(404, '{"error_code":"404"}'),
                '/scrape' => ($page = self::sitePage((string) ($q['url'] ?? ''))) !== null ? new HttpResponse(200, $page, ['Ujb-credits' => '1']) : new HttpResponse(404, ''),
                default => new HttpResponse(404, '{"error":"no such endpoint"}'),
            };
        }
        if ($host === 'api.scraperapi.com') {
            $this->requests[] = ['to' => 'scraperapi', 'url' => $url, 'headers' => $headers];
            $page = self::sitePage((string) ($q['url'] ?? ''));
            return $page !== null ? new HttpResponse(200, $page, ['Content-Type' => 'text/html', 'sa-credit-cost' => '1']) : new HttpResponse(404, 'Not found', ['sa-credit-cost' => '1']);
        }
        if ($host === 'serpapi.com') {
            $this->requests[] = ['to' => 'serpapi', 'url' => $url, 'headers' => $headers];
            return self::json(['search_metadata' => ['status' => 'Success'], 'organic_results' => self::results('link', 'snippet')]);
        }
        if ($host === 'app.scrapingbee.com') {
            $this->requests[] = ['to' => 'scrapingbee', 'url' => $url, 'headers' => $headers];
            if ($path === '/api/v1/store/google') {
                return new HttpResponse(200, (string) json_encode(['organic_results' => self::results('url', 'description')]), ['Content-Type' => 'application/json', 'Spb-Cost' => '10']);
            }
            $page = self::sitePage((string) ($q['url'] ?? ''));
            return $page !== null ? new HttpResponse(200, $page, ['Content-Type' => 'text/html', 'Spb-Cost' => '1', 'Spb-Initial-Status-Code' => '200'])
                : new HttpResponse(404, '', ['Spb-Cost' => '1', 'Spb-Initial-Status-Code' => '404']);
        }
        if ($host === 'api.zenrows.com') {
            $this->requests[] = ['to' => 'zenrows', 'url' => $url, 'headers' => $headers];
            $page = self::sitePage((string) ($q['url'] ?? ''));
            return $page !== null ? new HttpResponse(200, $page, ['Content-Type' => 'text/plain', 'X-Request-Credits' => '1'])
                : new HttpResponse(404, '{"code":"RESP002","status":404,"title":"Page not found (RESP002)"}', ['Content-Type' => 'application/problem+json', 'X-Request-Credits' => '1']);
        }
        $this->requests[] = ['to' => 'site', 'url' => $url, 'headers' => $headers];
        $page = self::sitePage($url);
        $type = str_ends_with($path, '.txt') ? 'text/plain' : 'text/html';
        return $page !== null ? new HttpResponse(200, $page, ['Content-Type' => $type]) : new HttpResponse(404, 'Not found', ['Content-Type' => 'text/plain']);
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        if ((string) parse_url($url, PHP_URL_HOST) === 'google.serper.dev') {
            $this->requests[] = ['to' => 'serper', 'url' => $url, 'headers' => $headers];
            return self::json(['organic' => [['title' => 'Bakeries of Testville', 'link' => self::LISTING, 'snippet' => 'Every bakery in Testville', 'position' => 1],
                ['title' => 'Owners of the bakeries', 'link' => self::PRIVATE, 'snippet' => 'Who owns each bakery', 'position' => 2]]]);
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        $in = (array) json_decode($body, true);
        if ($host === 'api.brightdata.com') {
            $this->requests[] = ['to' => 'brightdata', 'url' => $url . '#' . rawurlencode((string) ($in['url'] ?? '')), 'headers' => $headers];
            if (str_starts_with((string) ($in['url'] ?? ''), 'https://www.google.com/')) {
                return new HttpResponse(200, (string) json_encode(['general' => ['search_engine' => 'google'], 'organic' => self::results('link', 'description')]),
                    ['Content-Type' => 'application/json', 'x-brd-status-code' => '200']);
            }
            $page = self::sitePage((string) ($in['url'] ?? ''));
            return new HttpResponse(200, (string) $page, ['Content-Type' => 'text/html', 'x-brd-status-code' => $page !== null ? '200' : '404']);
        }
        if ($host === 'api.zyte.com') {
            $this->requests[] = ['to' => 'zyte', 'url' => $url . '#' . rawurlencode((string) ($in['url'] ?? '')), 'headers' => $headers];
            $page = self::sitePage((string) ($in['url'] ?? ''));
            return self::json(['url' => $in['url'] ?? '', 'statusCode' => $page !== null ? 200 : 404]
                + (!empty($in['browserHtml']) ? ['browserHtml' => (string) $page] : ['httpResponseBody' => base64_encode((string) $page)]));
        }
        if ($host === 'api.firecrawl.dev') {
            $this->requests[] = ['to' => 'firecrawl', 'url' => $url . '#' . rawurlencode((string) ($in['url'] ?? '')), 'headers' => $headers];
            if (str_ends_with((string) parse_url($url, PHP_URL_PATH), '/search')) {
                return self::json(['success' => true, 'data' => ['web' => self::results('url', 'description')], 'creditsUsed' => 2]);
            }
            $page = self::sitePage((string) ($in['url'] ?? ''));
            return self::json(['success' => true, 'data' => ['rawHtml' => (string) $page, 'metadata' => ['statusCode' => $page !== null ? 200 : 404, 'creditsUsed' => 1]]]);
        }
        $this->requests[] = ['to' => 'post', 'url' => $url, 'headers' => $headers];
        return new HttpResponse(404, '{"error":"no such endpoint"}');
    }

    /** The two results a web search finds, under the link and snippet names of the provider's API. @return list<array<string, mixed>> */
    private static function results(string $link, string $snippet): array
    {
        return [['title' => 'Bakeries of Testville', $link => self::LISTING, $snippet => 'Every bakery in Testville, with its phone', 'position' => 1],
            ['title' => 'Owners of the bakeries', $link => self::PRIVATE, $snippet => 'Who owns each bakery', 'position' => 2]];
    }

    /** @param array<string, mixed> $body */
    private static function json(array $body, int $credits = 0): HttpResponse
    {
        return new HttpResponse(200, (string) json_encode($body), ['Content-Type' => 'application/json'] + ($credits > 0 ? ['Ujb-credits' => (string) $credits] : []));
    }

    /** The page's text as Ujeebu's /markdown gives it, near enough: its headings and paragraphs. */
    private static function markdownOf(string $html): string
    {
        return trim((string) \App\Lib\Harvester\Read\HtmlText::from($html));
    }
}
