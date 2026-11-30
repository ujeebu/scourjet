<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\HttpTransport;
use App\Lib\Harvester\Llm\SearchCall;

/**
 * Serper.dev's Google results (web search only): POST JSON to <base>/search, /maps or /news (base: https://google.serper.dev,
 * or the catalog's base_uri). The search types it serves are web, maps and news (SearchTypes; the capability matrix,
 * app/Config/provider_adapters.json): a jobs or videos search is refused before anything is sent. A country (gl), a place
 * finer than a country (location: SearchPlace) and a language (lang: hl) go with each search. Maps results come back as the places Ujeebu's maps search gives (title,
 * address, phone, website, category, rating, reviews, coordinates, the place's maps page by its cid), news as links.
 *
 * A maps results page past the first is asked at the place Serper read the first page at (its answer's ll), as Serper
 * requires; one whose first page this provider has not read is none.
 *
 * Each search is one request, metered at the catalog's dollars per 1,000 searches. Its API's refusals are ProviderErrors
 * by kind (a refused key, an invalid request, a rate limit, a server error), which the search chain reads.
 */
final class SerperProvider implements SerpProvider, SearchTypes
{
    public const BASE = 'https://google.serper.dev';

    /** The search types it serves, and the path of each. */
    public const TYPES = ['search' => '/search', 'maps' => '/maps', 'news' => '/news'];

    private readonly string $base;

    public function __construct(
        private readonly HttpTransport $http,
        private readonly CostMeter $meter,
        private readonly string $instance,
        private readonly string $apiKey,
        private readonly float $usdPer1000Calls = 0.0,
        ?string $baseUri = null,
    ) {
        $this->base = rtrim($baseUri !== null && trim($baseUri) !== '' ? trim($baseUri) : self::BASE, '/');
    }

    public function searchTypes(): array
    {
        return array_keys(self::TYPES);
    }

    public function search(string $query, array $opts = []): array
    {
        // Never under a spend guard: its price is in dollars per call, not a worst in credits the guard can reserve.
        if (\App\Lib\Harvester\Money\ActiveSpendGuard::get() !== null) { throw \App\Lib\Harvester\Money\ActiveSpendGuard::refuse('no worst price in credits for ' . self::class); }
        $type = strtolower((string) ($opts['search_type'] ?? 'search')) ?: 'search';
        if (!isset(self::TYPES[$type])) {
            throw new ProviderError(ProviderError::INVALID, 'Serper serves web, maps and news searches, not ' . $type . ' searches.');
        }
        $endpoint = $this->base . self::TYPES[$type];
        $payload = ['q' => $query];
        // Its country (gl) and, for a place finer than a country ("Denver, Colorado"), the place itself (location).
        $at = SearchPlace::of($opts);
        if ($at->country !== null) { $payload['gl'] = $at->country; }
        if ($at->place !== null) { $payload['location'] = $at->place; }
        if (!empty($opts['lang'])) { $payload['hl'] = strtolower((string) $opts['lang']); }
        // A results page past the first (the engine's `page`), as Serper takes it. A maps page past the first needs the map's
        // place (ll), which Serper gives with the first page: one this provider has not seen the first page of is none.
        $page = (int) ($opts['page'] ?? 1);
        $mapsAt = $type === 'maps' ? self::mapsKey($payload) : null;
        if ($page > 1) {
            if ($mapsAt !== null) {
                if (!isset($this->mapsLl[$mapsAt])) { return []; }
                $payload['ll'] = $this->mapsLl[$mapsAt];
            }
            $payload['page'] = $page;
        }
        $body = (string) json_encode($payload);
        // The answer is kept with the run's recording, and a replay answers it from there.
        $resp = SearchCall::through(new SearchCall($this->instance, 'POST', $endpoint, [], $body),
            fn() => $this->http->post($endpoint, ['X-API-KEY' => $this->apiKey, 'Content-Type' => 'application/json'], $body));
        $this->meter->record($this->instance, 'serp', 0, $this->usdPer1000Calls / 1000);
        if (!$resp->ok()) {
            throw ProviderError::ofStatus($resp->status, 'Serper ' . self::TYPES[$type] . ' returned HTTP ' . $resp->status . ': ' . substr($resp->body, 0, 200));
        }
        $json = $resp->json();
        if (!is_array($json)) {
            throw new ProviderError(ProviderError::SERVER, 'Serper ' . self::TYPES[$type] . ' answered with no JSON: ' . substr($resp->body, 0, 120));
        }
        if ($mapsAt !== null && is_string($json['ll'] ?? null) && $json['ll'] !== '' && count($this->mapsLl) < self::MAPS_LL_KEPT) { $this->mapsLl[$mapsAt] ??= $json['ll']; }
        return $type === 'maps' ? self::places($json) : self::links($json[$type === 'news' ? 'news' : 'organic'] ?? []);
    }

    /** The most maps searches whose place (ll) a pass keeps for their next pages. */
    private const MAPS_LL_KEPT = 500;

    /** @var array<string, string> a maps search (its words, country and language) => the place Serper read its first page at (ll) */
    private array $mapsLl = [];

    /** A maps search's key for its place: its words, country and language. @param array<string, mixed> $payload */
    private static function mapsKey(array $payload): string
    {
        return mb_strtolower(trim((string) ($payload['q'] ?? ''))) . '|' . ($payload['gl'] ?? '') . '|' . ($payload['hl'] ?? '');
    }

    /** @return list<array{title:?string,link:?string,description:?string,position:?int}> */
    private static function links(mixed $rows): array
    {
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            if (!is_array($r) || !is_string($r['link'] ?? null)) { continue; }
            $out[] = [
                'title' => $r['title'] ?? null,
                'link' => $r['link'],
                'description' => $r['snippet'] ?? null,
                'position' => isset($r['position']) ? (int) $r['position'] : null,
            ];
        }
        return $out;
    }

    /** Serper's places as the records a maps search gives (Provider\UjeebuProvider's shape). @param array<string, mixed> $json @return list<array<string, mixed>> */
    private static function places(array $json): array
    {
        $out = [];
        foreach ((array) ($json['places'] ?? []) as $r) {
            if (!is_array($r) || trim((string) ($r['title'] ?? '')) === '') { continue; }
            $cid = isset($r['cid']) && is_scalar($r['cid']) ? (string) $r['cid'] : null;
            $out[] = [
                'title' => $r['title'],
                'address' => $r['address'] ?? null,
                'phone' => $r['phoneNumber'] ?? null,
                'website' => $r['website'] ?? null,
                'category' => $r['category'] ?? (is_array($r['types'] ?? null) ? ($r['types'][0] ?? null) : null),
                'description' => $r['description'] ?? null,
                'rating' => $r['rating'] ?? null,
                'reviews' => $r['ratingCount'] ?? null,
                'price' => $r['priceLevel'] ?? null,
                'opening_hours' => null,
                'latitude' => $r['latitude'] ?? null,
                'longitude' => $r['longitude'] ?? null,
                'thumbnail' => $r['thumbnailUrl'] ?? null,
                'place_id' => $r['placeId'] ?? null,
                'feature_id' => null,
                'cid' => $cid,
                'position' => isset($r['position']) ? (int) $r['position'] : null,
                'place_url' => $cid !== null && $cid !== '' ? 'https://maps.google.com/?cid=' . rawurlencode($cid) : null,
                'maps' => true,
            ];
        }
        return $out;
    }
}
