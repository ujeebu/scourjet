<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Harvester\Llm\SearchCall;

/**
 * Firecrawl with the person's own key (a Bearer token): pages and web search. Base: self::BASE, or the
 * catalog's base_uri.
 *
 * Pages: POST <base>/scrape with {url, formats: [rawHtml], onlyMainContent: false}: the page's whole HTML (its structured
 * data kept). Firecrawl renders every page, so a read with js or without is the same request; the escalation ladder's step
 * up asks for its enhanced proxies (proxy: enhanced). A country goes with any read (location.country). The site's own
 * status is in the answer (data.metadata.statusCode): 4xx and 5xx are the site's answers. A site Firecrawl does not read
 * (its 403 that says so) is no refusal of the key: the next page provider is asked.
 *
 * Search: POST <base>/search with {query, limit, sources: [web] or [news], country}: web results and news, as links. A
 * results page past the first asks for that many more and keeps the new ones (Firecrawl takes no page number).
 *
 * Its refusals are ProviderErrors by status: a refused key or a used-up plan (401, 402), an invalid request, a time-out
 * (408), a rate limit, a server error. Each answer is metered by the credits it says it used (creditsUsed) at the catalog's
 * price of a thousand credits.
 */
final class FirecrawlProvider extends PageApiProvider implements SerpProvider, SearchTypes
{
    public const BASE = 'https://api.firecrawl.dev/v2';

    /** The search types it serves, and Firecrawl's source for each. */
    public const TYPES = ['search' => 'web', 'news' => 'news'];

    /** Results a search asks for. */
    public const RESULTS = 10;

    public function __construct(HttpTransport $http, CostMeter $meter, string $instance, string $apiKey, ?ProviderPrice $price = null, ?string $baseUri = null)
    {
        // No price given: its calls are counted, at no dollars (a test, a script).
        parent::__construct($http, $meter, $instance, $apiKey, $price ?? ProviderPrice::calls(0.0), rtrim($baseUri !== null && trim($baseUri) !== '' ? trim($baseUri) : self::BASE, '/'));
    }

    protected function name(): string
    {
        return 'Firecrawl';
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->apiKey, 'Content-Type' => 'application/json'];
    }

    protected function request(string $url, bool $js, bool $stronger, ?string $country): array
    {
        $body = ['url' => $url, 'formats' => ['rawHtml'], 'onlyMainContent' => false];
        if ($stronger) { $body['proxy'] = 'enhanced'; }
        if ($country !== null) { $body['location'] = ['country' => $country]; }
        $endpoint = $this->base . '/scrape';
        return ['method' => 'POST', 'url' => $endpoint, 'endpoint' => $endpoint, 'params' => [], 'headers' => $this->headers(),
            'body' => (string) json_encode($body, JSON_UNESCAPED_SLASHES), 'rendered' => true];
    }

    protected function billed(HttpResponse $resp, bool $rendered, bool $stronger): int
    {
        $used = $resp->json()['data']['metadata']['creditsUsed'] ?? null;
        return is_numeric($used) ? max(0, (int) $used) : ($resp->ok() ? 1 : 0);
    }

    protected function page(HttpResponse $resp, string $url): string
    {
        if (!$resp->ok()) { throw $this->failure($resp, 'Firecrawl'); }
        $data = $resp->json()['data'] ?? null;
        if (!is_array($data)) {
            throw new ProviderError(ProviderError::SERVER, 'Firecrawl answered without the page: ' . self::scrub(substr($resp->body, 0, 120), $this->apiKey));
        }
        $site = (int) ($data['metadata']['statusCode'] ?? 200);
        if ($site >= 400) { throw self::siteAnswered($site, $url); }
        return is_string($data['rawHtml'] ?? null) ? $data['rawHtml'] : (string) ($data['html'] ?? '');
    }

    /** A failed answer of its API: a site it does not read (the next page provider is asked), else a ProviderError by kind. */
    private function failure(HttpResponse $resp, string $what): \RuntimeException
    {
        $said = $this->said($resp);
        if ($resp->status === 403 && preg_match('/not supported|no longer supported|unsupported/i', $said) === 1) {
            return new \RuntimeException('Firecrawl does not read this site: ' . $said);
        }
        $message = $what . ' returned HTTP ' . $resp->status . ': ' . $said;
        return match ($resp->status) {
            402 => new ProviderError(ProviderError::AUTH, $message),
            408 => new ProviderError(ProviderError::TIMEOUT, $message),
            default => ProviderError::ofStatus($resp->status, $message),
        };
    }

    public function searchTypes(): array
    {
        return array_keys(self::TYPES);
    }

    public function search(string $query, array $opts = []): array
    {
        if (\App\Lib\Harvester\Money\ActiveSpendGuard::get() !== null) { throw \App\Lib\Harvester\Money\ActiveSpendGuard::refuse('no worst price in credits for ' . self::class); }
        $type = strtolower((string) ($opts['search_type'] ?? 'search')) ?: 'search';
        if (!isset(self::TYPES[$type])) {
            throw new ProviderError(ProviderError::INVALID, 'Firecrawl serves web and news searches, not ' . $type . ' searches.');
        }
        $page = max(1, (int) ($opts['page'] ?? 1));
        $payload = ['query' => $query, 'limit' => self::RESULTS * $page, 'sources' => [self::TYPES[$type]]];
        // Its country (of a finer place too: SearchPlace); the place's own words are the query's.
        $at = SearchPlace::of($opts);
        if ($at->country !== null) { $payload['country'] = strtoupper($at->country); }
        $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $endpoint = $this->base . '/search';
        // The answer is kept with the run's recording, and a replay answers it from there.
        $resp = SearchCall::through(new SearchCall($this->instance, 'POST', $endpoint, [], $body), fn() => $this->http->post($endpoint, $this->headers(), $body));
        $used = $resp->json()['creditsUsed'] ?? null;
        $this->meter->record($this->instance, 'serp', 0, $this->price->usd(is_numeric($used) ? max(0, (int) $used) : 0));
        if (!$resp->ok()) { throw $this->failure($resp, 'Firecrawl search'); }
        $data = $resp->json()['data'] ?? null;
        if (!is_array($data)) {
            throw new ProviderError(ProviderError::SERVER, 'Firecrawl search answered with no results list: ' . self::scrub(substr($resp->body, 0, 120), $this->apiKey));
        }
        $out = [];
        foreach ((array) ($data[self::TYPES[$type]] ?? []) as $i => $r) {
            if (!is_array($r) || !is_string($r['url'] ?? null) || preg_match('#^https?://#i', $r['url']) !== 1) { continue; }
            $out[] = ['title' => $r['title'] ?? null, 'link' => $r['url'], 'description' => $r['description'] ?? $r['snippet'] ?? null,
                'position' => isset($r['position']) ? (int) $r['position'] : $i + 1];
        }
        // A page past the first: the results past the ones the pages before it gave.
        return array_values(array_filter($out, static fn(array $r): bool => (int) $r['position'] > self::RESULTS * ($page - 1)));
    }
}
