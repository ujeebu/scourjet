<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Harvester\Llm\SearchCall;

/**
 * Bright Data with the person's own API key (a Bearer token, never in the address): pages through its Web Unlocker API and
 * Google search through its SERP API, both POST <base>/request (base: self::BASE, or the catalog's base_uri) with a JSON
 * body that names the zone the request goes to. The zones are the connection's (Settings: its Web Unlocker zone and its
 * SERP API zone), else Bright Data's default names for an account's first zone of each, self::ZONE and self::SERP_ZONE.
 *
 * Pages: {zone, url, format: raw}: the page's HTML as the site served it, Bright Data unblocking it as it needs. A read with
 * js asks for the page rendered in a browser (render: "true"); so does the escalation ladder's step up after a block (a
 * new attempt on another of Bright Data's peers, rendered). A country goes with any read (country, lower case).
 *
 * Its answers (Bright Data's Web Unlocker error codes): a request refused before any unlock is a real HTTP status, 401 for
 * the key, 400 for a zone the account does not have (the key cannot serve this run: AUTH) or an invalid request. Past
 * that the answer is 200 with the result's status in x-brd-status-code: no x-brd-error is the site's own answer, its 4xx
 * read as the site's (a 404 final, a 403 a block); x-brd-error-code is Bright Data's word on the read: a block
 * (reject_block, captcha, http_status, resolve_failed_*: stepped up once), a rate limit, a zone that is no Web Unlocker
 * zone (wrong_api: AUTH), a domain or a feature the zone does not take (premium, feature_not_active, a robots.txt rule of a
 * zone in immediate access mode: final for that read), else its status's kind. Bright Data bills only the requests it
 * delivers: each answer without x-brd-error is metered as one call at the catalog's dollars per 1,000 requests.
 *
 * Search: {zone: the SERP zone, url: a Google address, format: raw} with brd_json=1, the parsed results: web (organic),
 * news (tbm=nws), videos (tbm=vid) and maps (Google Maps' search: places with their address, phone, website, category,
 * rating, reviews, weekly hours, coordinates and maps page). A country (gl), a place finer than a country (uule, the
 * place's canonical name; a Maps search names it in its words) and a language (hl) go with each search; a further web
 * results page is asked by its first result (start); Google Maps answers its first page only. Google gives some web and
 * news results as its own redirect links (its /goto address), which lead to the page only in a browser: they are left out,
 * said once in the run log. Each search Bright Data delivers is one call at the same price.
 */
final class BrightDataProvider extends PageApiProvider implements SerpProvider, SearchTypes
{
    public const BASE = 'https://api.brightdata.com';

    /** Bright Data's default name of an account's first Web Unlocker zone, and of its first SERP API zone. */
    public const ZONE = 'web_unlocker1';
    public const SERP_ZONE = 'serp_api1';

    /** The search types it serves: Google's tab of each (tbm), or its maps search. */
    public const TYPES = ['search' => '', 'news' => 'nws', 'maps' => 'maps', 'videos' => 'vid'];

    /** Google's results a web page, for the next page's first result (start). */
    private const PER_PAGE = 10;

    private const GOOGLE = 'https://www.google.com';

    /** A link Google gives as its own redirect (google.<tld>/goto?…, /url?…), relative or not. */
    private const REDIRECT = '#^(?:(?:https?:)?//(?:[a-z0-9-]+\.)*google\.[a-z.]+)?/(?:goto|url)\?#i';

    private readonly string $zone;
    private readonly string $serpZone;

    public function __construct(HttpTransport $http, CostMeter $meter, string $instance, string $apiKey, ?ProviderPrice $price = null, ?string $baseUri = null,
        ?string $zone = null, ?string $serpZone = null)
    {
        // No price given: its calls are counted, at no dollars (a test, a script).
        parent::__construct($http, $meter, $instance, $apiKey, $price ?? ProviderPrice::calls(0.0), rtrim($baseUri !== null && trim($baseUri) !== '' ? trim($baseUri) : self::BASE, '/'));
        $this->zone = self::zoneName($zone) ?? self::ZONE;
        $this->serpZone = self::zoneName($serpZone) ?? self::SERP_ZONE;
    }

    /** A zone's name as Bright Data takes one (letters, digits, _ and -, at most 64), or null. */
    public static function zoneName(?string $name): ?string
    {
        $name = trim((string) $name);
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name) === 1 ? $name : null;
    }

    protected function name(): string
    {
        return 'Bright Data';
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->apiKey, 'Content-Type' => 'application/json'];
    }

    protected function request(string $url, bool $js, bool $stronger, ?string $country): array
    {
        $body = ['zone' => $this->zone, 'url' => $url, 'format' => 'raw'];
        // Rendered when the page needs its JavaScript, and on the step up after a block (another peer, in a browser).
        $rendered = $js || $stronger;
        if ($rendered) { $body['render'] = 'true'; }
        if ($country !== null) { $body['country'] = strtolower($country); }
        $endpoint = $this->base . '/request';
        return ['method' => 'POST', 'url' => $endpoint, 'endpoint' => $endpoint, 'params' => [], 'headers' => $this->headers(),
            'body' => (string) json_encode($body, JSON_UNESCAPED_SLASHES), 'rendered' => $rendered];
    }

    protected function billed(HttpResponse $resp, bool $rendered, bool $stronger): int
    {
        return self::delivered($resp) ? 1 : 0;
    }

    /** Whether Bright Data delivered an answer (it bills those only): a 200 that carries no error of its own. */
    private static function delivered(HttpResponse $resp): bool
    {
        return $resp->ok() && $resp->header('x-brd-error') === null && $resp->header('x-brd-error-code') === null && $resp->header('x-brd-err-code') === null;
    }

    protected function page(HttpResponse $resp, string $url): string
    {
        $failure = $this->failure($resp, 'Bright Data Web Unlocker', $this->zone, 'a Web Unlocker zone');
        if ($failure === null) {
            $site = (int) ($resp->header('x-brd-status-code') ?? 200);
            if ($site >= 400) { throw self::siteAnswered($site, $url); }
            return $resp->body;
        }
        // Bright Data's word that the site refused the read (a captcha or protection page, a blocking status): a block.
        $code = strtolower((string) ($resp->header('x-brd-error-code') ?? ''));
        if (in_array($code, ['reject_block', 'captcha', 'http_status'], true) || str_starts_with($code, 'resolve_failed')) {
            throw $this->siteBlocked($code . ', ' . self::scrub((string) ($resp->header('x-brd-error') ?? ''), $this->apiKey), $url);
        }
        throw $failure;
    }

    /**
     * The failure an answer of its API names, or null for one it delivered: a request refused before any unlock (its real
     * status: the key, a zone the account does not have, an invalid request), else its own error on the read, by kind.
     */
    private function failure(HttpResponse $resp, string $what, string $zone, string $kindOfZone): ?ProviderError
    {
        if (self::delivered($resp)) { return null; }
        if (!$resp->ok()) {
            $said = $this->said($resp);
            if ($resp->status === 400 && preg_match('/zone\b.*\bnot found/i', $resp->body) === 1) {
                return new ProviderError(ProviderError::AUTH, "$what: the account has no zone named $zone (name $kindOfZone of yours in Settings, Providers): $said");
            }
            return ProviderError::ofStatus($resp->status, $what . ' returned HTTP ' . $resp->status . ': ' . $said);
        }
        $code = strtolower((string) ($resp->header('x-brd-error-code') ?? $resp->header('x-brd-err-code') ?? ''));
        $status = (int) ($resp->header('x-brd-status-code') ?? 502);
        $message = $what . ' answered ' . $status . ($code !== '' ? ' (' . $code . ')' : '') . ': ' . self::scrub((string) ($resp->header('x-brd-error') ?? $resp->header('x-brd-err-msg') ?? ''), $this->apiKey);
        return match (true) {
            // A zone of another product (a SERP API zone asked for a page, a Browser API zone), a refused zone: this connection
            // cannot serve the run with it.
            $code === 'wrong_api', $code === 'client_10090', str_starts_with($code, 'client_'), $status === 407 => new ProviderError(ProviderError::AUTH, $message),
            in_array($code, ['sr_rate_limit', 'rate_limit'], true) => new ProviderError(ProviderError::THROTTLED, $message),
            // What the zone does not take (a premium domain, a custom feature, a robots.txt rule in immediate access mode, a
            // country with no peers, a forbidden query): final for this request.
            in_array($code, ['premium', 'feature_not_active', 'ub_bad_endpoint_robots', 'no_peers', 'invalid_query'], true), str_starts_with($code, 'policy_') => new ProviderError(ProviderError::INVALID, $message),
            default => ProviderError::ofStatus($status, $message),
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
            throw new ProviderError(ProviderError::INVALID, 'Bright Data serves web, news, maps and videos searches, not ' . $type . ' searches.');
        }
        $page = max(1, (int) ($opts['page'] ?? 1));
        if ($page > 1 && $type === 'maps') { return []; }   // Google Maps through the SERP API: its first page only
        $google = $this->googleUrl($query, $type, $page, SearchPlace::of($opts), !empty($opts['lang']) ? strtolower((string) $opts['lang']) : null);
        $body = (string) json_encode(['zone' => $this->serpZone, 'url' => $google, 'format' => 'raw'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $endpoint = $this->base . '/request';
        // The answer is kept with the run's recording (the key is in a header, never part of it), and a replay answers it from there.
        $resp = SearchCall::through(new SearchCall($this->instance, 'POST', $endpoint, [], $body), fn() => $this->http->post($endpoint, $this->headers(), $body));
        $this->meter->record($this->instance, 'serp', 0, $this->price->usd(self::delivered($resp) ? 1 : 0));
        $failure = $this->failure($resp, 'Bright Data SERP API', $this->serpZone, 'a SERP API zone');
        if ($failure !== null) { throw $failure; }
        $json = $resp->json();
        if (!is_array($json)) {
            throw new ProviderError(ProviderError::SERVER, 'Bright Data SERP API answered with no JSON: ' . self::scrub(substr($resp->body, 0, 120), $this->apiKey));
        }
        return match ($type) {
            'maps' => self::places((array) ($json['organic'] ?? [])),
            'news' => $this->links((array) ($json['news'] ?? [])),
            default => $this->links((array) ($json['organic'] ?? [])),
        };
    }

    /**
     * The Google address a search asks for, its words first (as Bright Data asks), then its country, language, place, page
     * and tab, and brd_json=1 (the parsed results). A Maps search names a place finer than a country in its words.
     */
    private function googleUrl(string $query, string $type, int $page, SearchPlace $at, ?string $lang): string
    {
        $params = [];
        if ($at->country !== null) { $params[] = 'gl=' . rawurlencode($at->country); }
        if ($lang !== null) { $params[] = 'hl=' . rawurlencode($lang); }
        if ($type === 'maps') {
            $words = $query;
            $city = $at->place !== null ? trim(explode(',', $at->place)[0]) : '';
            if ($city !== '' && mb_stripos($query, $city) === false) { $words .= ' ' . $at->place; }
            return self::GOOGLE . '/maps/search/' . str_replace('%20', '+', rawurlencode(trim($words))) . '/?' . implode('&', [...$params, 'brd_json=1']);
        }
        // The place by its canonical name (Denver,Colorado,United States), as Google's uule takes it.
        if ($at->place !== null) { $params[] = 'uule=' . str_replace('%2C', ',', urlencode((string) preg_replace('/\s*,\s*/', ',', $at->place))); }
        if ($page > 1) { $params[] = 'start=' . (self::PER_PAGE * ($page - 1)); }
        if (self::TYPES[$type] !== '') { $params[] = 'tbm=' . self::TYPES[$type]; }
        return self::GOOGLE . '/search?q=' . urlencode($query) . '&' . implode('&', [...$params, 'brd_json=1']);
    }

    /** The results' links (Google's own redirect links left out). @param list<mixed> $rows @return list<array{title:?string,link:?string,description:?string,position:?int}> */
    private function links(array $rows): array
    {
        $out = [];
        $redirects = 0;
        foreach ($rows as $i => $r) {
            $link = is_array($r) && is_string($r['link'] ?? null) ? trim($r['link']) : '';
            if ($link !== '' && preg_match(self::REDIRECT, $link) === 1) { $redirects++; continue; }
            if (preg_match('#^https?://#i', $link) !== 1) { continue; }
            $out[] = ['title' => $r['title'] ?? null, 'link' => $link, 'description' => $r['description'] ?? $r['snippet'] ?? null,
                'position' => isset($r['rank']) ? (int) $r['rank'] : (isset($r['global_rank']) ? (int) $r['global_rank'] : (int) $i + 1)];
        }
        if ($redirects > 0) {
            ProviderNotices::add('Bright Data: Google gave some search results as its own redirect links (google.com/goto), which lead to the page only in a browser; those results were left out.');
        }
        return $out;
    }

    /** Google Maps places (organic) as the records a maps search gives (Provider\UjeebuProvider's shape). @param list<mixed> $rows @return list<array<string, mixed>> */
    private static function places(array $rows): array
    {
        $out = [];
        foreach ($rows as $i => $r) {
            if (!is_array($r) || trim((string) ($r['title'] ?? '')) === '') { continue; }
            // Its feature id (0x…:0x…) ends in its cid, in hexadecimal.
            $fid = is_string($r['fid'] ?? $r['map_id'] ?? null) ? (string) ($r['fid'] ?? $r['map_id']) : '';
            $cid = preg_match('/:0x([0-9a-f]{1,16})$/i', $fid, $m) === 1 ? self::decimal($m[1]) : null;
            $placeId = is_string($r['map_id_encoded'] ?? null) && trim($r['map_id_encoded']) !== '' ? trim($r['map_id_encoded']) : null;
            $categories = array_values(array_filter(array_map(static fn($c): string => is_array($c) ? trim((string) ($c['title'] ?? '')) : '', (array) ($r['category'] ?? []))));
            $website = is_string($r['link'] ?? null) && preg_match('#^https?://#i', $r['link']) === 1 && preg_match(self::REDIRECT, $r['link']) !== 1 ? $r['link'] : null;
            $out[] = [
                'title' => $r['title'],
                'address' => $r['address'] ?? null,
                'phone' => $r['phone'] ?? null,
                'website' => $website,
                'category' => $categories[0] ?? null,
                'description' => $r['description'] ?? null,
                'rating' => $r['rating'] ?? null,
                'reviews' => $r['reviews_cnt'] ?? null,
                'price' => $r['price'] ?? null,
                // Its weekly hours when the place gives them; never its status at read time ("Open · Closes 7 PM").
                'opening_hours' => \App\Lib\Harvester\Read\OpeningHours::ofMapsPlace($r),
                'latitude' => $r['latitude'] ?? null,
                'longitude' => $r['longitude'] ?? null,
                'thumbnail' => $r['thumbnail'] ?? $r['image_url'] ?? null,
                'place_id' => $placeId,
                'feature_id' => $fid !== '' ? $fid : null,
                'cid' => $cid,
                'position' => isset($r['rank']) ? (int) $r['rank'] : $i + 1,
                'place_url' => $cid !== null ? 'https://maps.google.com/?cid=' . $cid
                    : ($placeId !== null ? 'https://maps.google.com/?q=place_id:' . rawurlencode($placeId) : (is_string($r['map_link'] ?? null) ? $r['map_link'] : null)),
                'maps' => true,
            ];
        }
        return $out;
    }

    /** A hexadecimal number of up to 16 digits in decimal digits, exactly (a cid can pass PHP's largest integer). */
    private static function decimal(string $hex): string
    {
        $digits = [0];   // least significant first
        foreach (str_split(strtolower($hex)) as $h) {
            $carry = (int) hexdec($h);
            foreach ($digits as $k => $d) {
                $v = $d * 16 + $carry;
                $digits[$k] = $v % 10;
                $carry = intdiv($v, 10);
            }
            while ($carry > 0) { $digits[] = $carry % 10; $carry = intdiv($carry, 10); }
        }
        $s = ltrim(implode('', array_reverse($digits)), '0');
        return $s === '' ? '0' : $s;
    }
}
