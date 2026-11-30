<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};

/**
 * ScraperAPI with the person's own key (pages only): GET <base>?api_key=..&url=..&render=.. (base
 * https://api.scraperapi.com, or the catalog's base_uri). A read without js is a plain request (render=false: 1 credit
 * for most sites at ScraperAPI's prices), with js a rendered one (render=true: 10); the escalation ladder's step up adds
 * premium=true (its residential proxies). A country goes with any read (country_code: lower case, "uk" for ISO's GB).
 *
 * The site's own answer: a 404 or 410 comes back as itself (billed), a block as ScraperAPI's 500 with the site's status
 * in sa-statusCode (not billed); both are read as the site's. A step up the plan does not allow (premium on a plan without
 * it) is final for that read, never a refused key. Its other refusals are ProviderErrors by status (a refused key or used-up
 * credits, an invalid request, a rate limit, a server error). Each answer is metered by its sa-credit-cost header (the
 * credits ScraperAPI billed; the rate card when it is missing) at the catalog's price of a thousand credits.
 */
final class ScraperApiProvider extends PageApiProvider
{
    public const BASE = 'https://api.scraperapi.com';

    /** Its credits a read by its options, when sa-credit-cost is missing (a site's own domain price may be higher). */
    private const CREDITS = ['plain' => 1, 'js' => 10, 'premium' => 10, 'premium_js' => 25];

    /** The site's answers ScraperAPI bills and passes through as they are. */
    private const BILLED_SITE = [404, 410];

    public function __construct(HttpTransport $http, CostMeter $meter, string $instance, string $apiKey, ?ProviderPrice $price = null, ?string $baseUri = null)
    {
        // No price given: its calls are counted, at no dollars (a test, a script).
        parent::__construct($http, $meter, $instance, $apiKey, $price ?? ProviderPrice::calls(0.0), rtrim($baseUri !== null && trim($baseUri) !== '' ? trim($baseUri) : self::BASE, '/'));
    }

    protected function name(): string
    {
        return 'ScraperAPI';
    }

    protected function request(string $url, bool $js, bool $stronger, ?string $country): array
    {
        $params = ['url' => $url, 'render' => $js ? 'true' : 'false'];
        if ($stronger) { $params['premium'] = 'true'; }
        if ($country !== null) {
            // ScraperAPI's codes are lower case and say "uk" for the United Kingdom (ISO's GB): the rest are ISO's own.
            $c = strtolower($country);
            $params['country_code'] = $c === 'gb' ? 'uk' : $c;
        }
        return ['method' => 'GET', 'url' => $this->base . '?' . http_build_query(['api_key' => $this->apiKey] + $params), 'endpoint' => $this->base,
            'params' => $params, 'headers' => [], 'body' => '', 'rendered' => $js];
    }

    protected function billed(HttpResponse $resp, bool $rendered, bool $stronger): int
    {
        $cost = $resp->header('sa-credit-cost');
        if (is_numeric($cost)) { return max(0, (int) $cost); }
        if (!$resp->ok() && !in_array($resp->status, self::BILLED_SITE, true)) { return 0; }
        return self::CREDITS[$stronger ? ($rendered ? 'premium_js' : 'premium') : ($rendered ? 'js' : 'plain')];
    }

    protected function page(HttpResponse $resp, string $url): string
    {
        $site = (int) ($resp->header('sa-statusCode') ?? 0);
        if ($resp->ok()) { return $resp->body; }
        if (in_array($resp->status, self::BILLED_SITE, true)) { throw self::siteAnswered($resp->status, $url); }
        // A site that refused ScraperAPI comes back as its 500 with the site's own status (not billed).
        if ($resp->status === 500 && $site >= 400) { throw self::siteAnswered($site, $url); }
        // A step up the plan does not allow (premium proxies): final for this read; the key still serves the others.
        if (preg_match('/plan does not (allow|include)/i', $resp->body) === 1) {
            throw new ProviderError(ProviderError::INVALID, 'ScraperAPI returned HTTP ' . $resp->status . ': ' . $this->said($resp));
        }
        throw $this->refusal($resp);
    }
}
