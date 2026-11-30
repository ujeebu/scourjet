<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};

/**
 * Zyte API with the person's own key (pages only; the key as HTTP Basic's user name): POST <base>/extract (base:
 * self::BASE, or the catalog's base_uri) with a JSON body. A read without js asks for the page as served
 * (httpResponseBody, its body in base64), a read with js or the escalation ladder's step up for the page rendered in a
 * browser (browserHtml): Zyte avoids bans by itself, so its browser is its stronger request. A country goes with any read
 * (geolocation).
 *
 * The site's own status is in the answer (statusCode): 4xx and 5xx are the site's answers (a 404 is billed). Zyte's 520
 * ("could not get a ban-free response") is the site refusing the read, not billed: a block. Its other refusals are
 * ProviderErrors by status (a refused key, an invalid request, a rate limit, a server error, 521 included).
 *
 * Zyte does not say what a request cost: each billed answer (200) is metered as one call at the catalog's dollars per
 * 1,000 calls, a browser request at its dollars per 1,000 browser calls (an estimate: Zyte prices each site by its tier).
 */
final class ZyteProvider extends PageApiProvider
{
    public const BASE = 'https://api.zyte.com/v1';

    public function __construct(HttpTransport $http, CostMeter $meter, string $instance, string $apiKey, ?ProviderPrice $price = null, ?string $baseUri = null)
    {
        // No price given: its calls are counted, at no dollars (a test, a script).
        parent::__construct($http, $meter, $instance, $apiKey, $price ?? ProviderPrice::calls(0.0), rtrim($baseUri !== null && trim($baseUri) !== '' ? trim($baseUri) : self::BASE, '/'));
    }

    protected function name(): string
    {
        return 'Zyte API';
    }

    /** The Basic credentials of a Zyte key: the key as the user name, no password. */
    public static function authorization(string $key): string
    {
        return 'Basic ' . base64_encode($key . ':');
    }

    protected function request(string $url, bool $js, bool $stronger, ?string $country): array
    {
        $browser = $js || $stronger;
        $body = ['url' => $url] + ($browser ? ['browserHtml' => true] : ['httpResponseBody' => true]);
        if ($country !== null) { $body['geolocation'] = $country; }
        $endpoint = $this->base . '/extract';
        return ['method' => 'POST', 'url' => $endpoint, 'endpoint' => $endpoint, 'params' => [],
            'headers' => ['Authorization' => self::authorization($this->apiKey), 'Content-Type' => 'application/json'],
            'body' => (string) json_encode($body, JSON_UNESCAPED_SLASHES), 'rendered' => $browser];
    }

    protected function billed(HttpResponse $resp, bool $rendered, bool $stronger): int
    {
        return $resp->ok() ? 1 : 0;
    }

    protected function page(HttpResponse $resp, string $url): string
    {
        if (!$resp->ok()) {
            if ($resp->status === 520) { throw $this->siteBlocked('no ban-free response', $url); }
            throw $this->refusal($resp);
        }
        $j = $resp->json();
        if (!is_array($j)) {
            throw new ProviderError(ProviderError::SERVER, 'Zyte API answered with no JSON: ' . self::scrub(substr($resp->body, 0, 120), $this->apiKey));
        }
        $site = (int) ($j['statusCode'] ?? 200);
        if ($site >= 400) { throw self::siteAnswered($site, $url); }
        if (is_string($j['browserHtml'] ?? null)) { return $j['browserHtml']; }
        $raw = is_string($j['httpResponseBody'] ?? null) ? base64_decode($j['httpResponseBody'], true) : false;
        if ($raw === false) {
            throw new ProviderError(ProviderError::SERVER, 'Zyte API answered without the page: ' . self::scrub(substr($resp->body, 0, 120), $this->apiKey));
        }
        return $raw;
    }
}
