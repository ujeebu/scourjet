<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Harvester\Llm\SearchCall;

/**
 * ScrapingBee with the person's own key (the key in its Authorization header, never in the address): pages and Google
 * search.
 *
 * Pages: GET <base>/?url=..&render_js=.. (base: self::BASE, or the catalog's base_uri). A read
 * without js is a plain request (render_js=false, 1 credit at ScrapingBee's prices), with js a rendered one (5); the
 * escalation ladder's step up adds premium_proxy=true (10 plain, 25 rendered), and only then a country (country_code:
 * ScrapingBee picks a country with its premium proxies). The site's own answer is in Spb-Initial-Status-Code: a 404 comes
 * back as itself (billed), a block as ScrapingBee's 500 with the site's 403 (not billed); both are read as the site's.
 *
 * Search: its Google Search API, GET <base>/store/google (search, country_code, language, page): web results (classic)
 * and news, as links. 10 credits a search at ScrapingBee's prices (light requests).
 *
 * Each answer is metered by its Spb-Cost header (the credits ScrapingBee billed; the rate card when it is missing) at the
 * catalog's price of a thousand credits.
 */
final class ScrapingBeeProvider extends PageApiProvider implements SerpProvider, SearchTypes
{
    public const BASE = 'https://app.scrapingbee.com/api/v1';

    /** The search types it serves, and ScrapingBee's name for each. */
    public const TYPES = ['search' => 'classic', 'news' => 'news'];

    /** Its credits a page read by its options (when Spb-Cost is missing), and a search's. */
    private const CREDITS = ['plain' => 1, 'js' => 5, 'premium' => 10, 'premium_js' => 25, 'search' => 10];

    /** The site's answers ScrapingBee bills and passes through as they are. */
    private const BILLED_SITE = [404, 410, 413];

    public function __construct(HttpTransport $http, CostMeter $meter, string $instance, string $apiKey, ?ProviderPrice $price = null, ?string $baseUri = null)
    {
        // No price given: its calls are counted, at no dollars (a test, a script).
        parent::__construct($http, $meter, $instance, $apiKey, $price ?? ProviderPrice::calls(0.0), rtrim($baseUri !== null && trim($baseUri) !== '' ? trim($baseUri) : self::BASE, '/'));
    }

    protected function name(): string
    {
        return 'ScrapingBee';
    }

    protected function request(string $url, bool $js, bool $stronger, ?string $country): array
    {
        $params = ['url' => $url, 'render_js' => $js ? 'true' : 'false'];
        if ($stronger) {
            $params['premium_proxy'] = 'true';
            if ($country !== null) { $params['country_code'] = strtolower($country); }
        }
        $endpoint = $this->base . '/';
        return ['method' => 'GET', 'url' => $endpoint . '?' . http_build_query($params), 'endpoint' => $endpoint, 'params' => $params,
            'headers' => ['Authorization' => 'Bearer ' . $this->apiKey], 'body' => '', 'rendered' => $js];
    }

    protected function billed(HttpResponse $resp, bool $rendered, bool $stronger): int
    {
        $cost = $resp->header('Spb-Cost');
        if (is_numeric($cost)) { return max(0, (int) $cost); }
        if (!$resp->ok() && !in_array($resp->status, self::BILLED_SITE, true)) { return 0; }
        return self::CREDITS[$stronger ? ($rendered ? 'premium_js' : 'premium') : ($rendered ? 'js' : 'plain')];
    }

    protected function page(HttpResponse $resp, string $url): string
    {
        $site = (int) ($resp->header('Spb-Initial-Status-Code') ?? 0);
        if ($resp->ok()) {
            if ($site >= 400) { throw self::siteAnswered($site, $url); }
            return $resp->body;
        }
        if (in_array($resp->status, self::BILLED_SITE, true)) { throw self::siteAnswered($site >= 400 ? $site : $resp->status, $url); }
        // A site that refused ScrapingBee comes back as its 500 with the site's own status (not billed).
        if ($resp->status === 500 && $site >= 400) { throw self::siteAnswered($site, $url); }
        throw $this->refusal($resp);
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
            throw new ProviderError(ProviderError::INVALID, 'ScrapingBee serves web and news searches, not ' . $type . ' searches.');
        }
        $params = ['search' => $query, 'search_type' => self::TYPES[$type]];
        // Its Google Search API takes a country (the country of a finer place: SearchPlace).
        $at = SearchPlace::of($opts);
        if ($at->country !== null) { $params['country_code'] = $at->country; }
        if (!empty($opts['lang'])) { $params['language'] = strtolower((string) $opts['lang']); }
        if ((int) ($opts['page'] ?? 1) > 1) { $params['page'] = (int) $opts['page']; }
        $endpoint = $this->base . '/store/google';
        $headers = ['Authorization' => 'Bearer ' . $this->apiKey];
        // The answer is kept with the run's recording, and a replay answers it from there.
        $resp = SearchCall::through(new SearchCall($this->instance, 'GET', $endpoint, $params), fn() => $this->http->get($endpoint . '?' . http_build_query($params), $headers));
        $cost = $resp->header('Spb-Cost');
        $credits = is_numeric($cost) ? max(0, (int) $cost) : ($resp->ok() ? self::CREDITS['search'] : 0);
        $this->meter->record($this->instance, 'serp', 0, $this->price->usd($credits));
        if (!$resp->ok()) {
            throw ProviderError::ofStatus($resp->status, 'ScrapingBee Google search returned HTTP ' . $resp->status . ': ' . $this->said($resp));
        }
        $json = $resp->json();
        if (!is_array($json)) {
            throw new ProviderError(ProviderError::SERVER, 'ScrapingBee Google search answered with no JSON: ' . self::scrub(substr($resp->body, 0, 120), $this->apiKey));
        }
        return self::links($json[$type === 'news' ? 'news_results' : 'organic_results'] ?? []);
    }

    /** @return list<array{title:?string,link:?string,description:?string,position:?int}> */
    private static function links(mixed $rows): array
    {
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $link = is_array($r) ? ($r['url'] ?? $r['link'] ?? null) : null;
            if (!is_string($link) || preg_match('#^https?://#i', $link) !== 1) { continue; }
            $out[] = [
                'title' => $r['title'] ?? null,
                'link' => $link,
                'description' => $r['description'] ?? $r['snippet'] ?? null,
                'position' => isset($r['position']) ? (int) $r['position'] : null,
            ];
        }
        return $out;
    }
}
