<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\HttpTransport;

/** ScraperAPI raw fetch (scrape only). GET https://api.scraperapi.com?api_key=..&url=..&render=.. (the catalog's base_uri, when it names one). */
final class ScraperApiProvider implements ScrapeProvider
{
    public const BASE = 'https://api.scraperapi.com';

    private readonly string $endpoint;

    public function __construct(
        private readonly HttpTransport $http,
        private readonly CostMeter $meter,
        private readonly string $instance,
        private readonly string $apiKey,
        private readonly float $usdPer1000Calls = 0.0,
        ?string $baseUri = null,
    ) {
        $this->endpoint = rtrim($baseUri !== null && trim($baseUri) !== '' ? trim($baseUri) : self::BASE, '/');
    }

    public function fetch(string $url, array $opts = []): string
    {
        // Never under a spend guard: its price is in dollars per call, not a worst in credits the guard can reserve.
        if (\App\Lib\Harvester\Money\ActiveSpendGuard::get() !== null) { throw \App\Lib\Harvester\Money\ActiveSpendGuard::refuse('no worst price in credits for ' . self::class); }
        $render = ((int) ($opts['js'] ?? 0)) === 1 ? 'true' : 'false';
        $params = ['api_key' => $this->apiKey, 'url' => $url, 'render' => $render];
        if (!empty($opts['premium_proxy'])) {
            $params['premium'] = 'true';
        }
        $country = (string) ($opts['proxy_country'] ?? $opts['country'] ?? '');
        if ($country !== '') {
            // ScraperAPI's codes are lower case and say "uk" for the United Kingdom (ISO's GB): the rest are ISO's own.
            $country = strtolower($country);
            $params['country_code'] = $country === 'gb' ? 'uk' : $country;
        }
        // auto_proxy is silently ignored — ScraperAPI rotates by default
        $qs = http_build_query($params);
        $resp = $this->http->get($this->endpoint . '?' . $qs);
        $this->meter->record($this->instance, 'scrape', 0, $this->usdPer1000Calls / 1000);
        if (!$resp->ok()) {
            throw new \RuntimeException("ScraperAPI returned HTTP {$resp->status}: " . substr($resp->body, 0, 200));
        }
        return $resp->body;
    }
}
