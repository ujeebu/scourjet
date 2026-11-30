<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};

/**
 * ZenRows' Universal Scraper API with the person's own key (pages only): GET <base>/?apikey=..&url=.. (base:
 * self::BASE, or the catalog's base_uri). A read without js is a plain request (1 credit at ZenRows'
 * prices), with js js_render=true (5); the escalation ladder's step up after a block is premium_proxy=true with the page
 * rendered (25), as ZenRows advises for a refused read, and only then a country (proxy_country: ZenRows picks a country
 * with its premium proxies).
 *
 * ZenRows answers errors as problem objects (code, title, detail). RESP001 ("could not get content", 422, not billed) is
 * the site refusing the read: a block, stepped up once; RESP002 (404, billed) the site's own 404. Its other refusals are
 * ProviderErrors by status: a refused key or a used-up plan (401, 402, 403), an invalid request, a rate limit, a server
 * error. Each answer is metered by its X-Request-Credits header (the rate card when it is missing) at the catalog's
 * price of a thousand credits.
 */
final class ZenRowsProvider extends PageApiProvider
{
    public const BASE = 'https://api.zenrows.com/v1';

    /** Its credits a read by its options, when X-Request-Credits is missing. */
    private const CREDITS = ['plain' => 1, 'js' => 5, 'premium' => 10, 'premium_js' => 25];

    /** The site's answers ZenRows bills. */
    private const BILLED_SITE = [404, 410];

    public function __construct(HttpTransport $http, CostMeter $meter, string $instance, string $apiKey, ?ProviderPrice $price = null, ?string $baseUri = null)
    {
        // No price given: its calls are counted, at no dollars (a test, a script).
        parent::__construct($http, $meter, $instance, $apiKey, $price ?? ProviderPrice::calls(0.0), rtrim($baseUri !== null && trim($baseUri) !== '' ? trim($baseUri) : self::BASE, '/'));
    }

    protected function name(): string
    {
        return 'ZenRows';
    }

    protected function request(string $url, bool $js, bool $stronger, ?string $country): array
    {
        $params = ['url' => $url];
        // The step up after a block is ZenRows' own advice for a refused read (RESP001): its premium proxies with the page
        // rendered, its strongest fixed setting.
        $rendered = $js || $stronger;
        if ($rendered) { $params['js_render'] = 'true'; }
        if ($stronger) {
            $params['premium_proxy'] = 'true';
            if ($country !== null) { $params['proxy_country'] = strtolower($country); }
        }
        $endpoint = $this->base . '/';
        return ['method' => 'GET', 'url' => $endpoint . '?' . http_build_query(['apikey' => $this->apiKey] + $params), 'endpoint' => $endpoint, 'params' => $params,
            'headers' => [], 'body' => '', 'rendered' => $rendered];
    }

    protected function billed(HttpResponse $resp, bool $rendered, bool $stronger): int
    {
        $credits = $resp->header('X-Request-Credits');
        if (is_numeric($credits)) { return max(0, (int) $credits); }
        if (!$resp->ok() && !in_array($resp->status, self::BILLED_SITE, true)) { return 0; }
        return self::CREDITS[$stronger ? ($rendered ? 'premium_js' : 'premium') : ($rendered ? 'js' : 'plain')];
    }

    protected function page(HttpResponse $resp, string $url): string
    {
        if ($resp->ok()) { return $resp->body; }
        $code = (string) ($resp->json()['code'] ?? '');
        if ($code === 'RESP001') { throw $this->siteBlocked('could not get content, ' . $code, $url); }
        // The site's own missing page (RESP002 is ZenRows' 404).
        if ($code === 'RESP002' || ($code === '' && in_array($resp->status, self::BILLED_SITE, true))) { throw self::siteAnswered($resp->status, $url); }
        // A plan used up (402) is the key refused for this run, as a refused key is.
        if ($resp->status === 402) { throw new ProviderError(ProviderError::AUTH, 'ZenRows returned HTTP 402: ' . $this->said($resp)); }
        throw $this->refusal($resp);
    }
}
