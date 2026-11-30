<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Harvester\Llm\SearchCall;

/**
 * SerpApi's Google results with the person's own key (search only): GET <base>/search?engine=..&q=.. (base:
 * self::BASE, or the catalog's base_uri). The search types it serves: web (engine google), news (google, tbm=nws),
 * maps (google_maps), jobs (google_jobs) and videos (google_videos). A country (gl), a place finer than a country (location: SearchPlace) and a language (hl) go with each
 * search; a results page past the first is asked by its first result (start), and Google Jobs, paged by a token of its
 * own, gives its first page only.
 *
 * Web, news and videos come back as links; maps as the places a maps search gives (Provider\UjeebuProvider's shape: name,
 * address, phone, website, category, rating, reviews, price, weekly hours, coordinates, the place's maps page by its cid);
 * jobs as the job postings a jobs search gives (title, company, location, its first apply link, posted, salary, remote,
 * schedule). A search Google has no results for is an empty list.
 *
 * Each search is one call, metered at the catalog's dollars per 1,000 searches (SerpApi bills a cached search nothing, so
 * the figure is at most what it bills). Its refusals are ProviderErrors by kind: a refused key or no searches left, an
 * invalid request, a rate limit, a server error.
 */
final class SerpApiProvider implements SerpProvider, SearchTypes
{
    public const BASE = 'https://serpapi.com';

    /** The search types it serves: each one's engine, its extra parameters and the list its answer holds the results in. */
    public const TYPES = [
        'search' => ['engine' => 'google', 'params' => [], 'list' => 'organic_results', 'per_page' => 10],
        'news' => ['engine' => 'google', 'params' => ['tbm' => 'nws'], 'list' => 'news_results', 'per_page' => 10],
        'maps' => ['engine' => 'google_maps', 'params' => ['type' => 'search'], 'list' => 'local_results', 'per_page' => 20],
        'jobs' => ['engine' => 'google_jobs', 'params' => [], 'list' => 'jobs_results', 'per_page' => 0],
        'videos' => ['engine' => 'google_videos', 'params' => [], 'list' => 'video_results', 'per_page' => 10],
    ];

    private const MAPS_PLACE_BASE = 'https://maps.google.com/';

    /** The zoom a maps search is read at around its place (SerpApi requires one with a location): a city's. */
    public const MAPS_ZOOM = 12;

    private readonly string $base;

    public function __construct(
        private readonly HttpTransport $http,
        private readonly CostMeter $meter,
        private readonly string $instance,
        private readonly string $apiKey,
        private readonly ProviderPrice $price = new ProviderPrice(ProviderPrice::CALLS, 0.0),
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
        $t = self::TYPES[$type] ?? null;
        if ($t === null) {
            throw new ProviderError(ProviderError::INVALID, 'SerpApi serves web, news, maps, jobs and videos searches, not ' . $type . ' searches.');
        }
        $page = max(1, (int) ($opts['page'] ?? 1));
        if ($page > 1 && $t['per_page'] === 0) { return []; }   // Google Jobs pages by a token of its own: its first page only
        $params = ['engine' => $t['engine'], 'q' => $query] + $t['params'];
        $at = SearchPlace::of($opts);
        if ($at->country !== null) { $params['gl'] = $at->country; }
        if ($at->place !== null) {
            $params['location'] = $at->place;
            // Google Maps reads a place at a zoom: a city's.
            if ($type === 'maps') { $params['z'] = self::MAPS_ZOOM; }
        }
        if (!empty($opts['lang'])) { $params['hl'] = strtolower((string) $opts['lang']); }
        if ($page > 1) { $params['start'] = $t['per_page'] * ($page - 1); }
        $endpoint = $this->base . '/search';
        // The answer is kept with the run's recording (the key is never part of it), and a replay answers it from there.
        $resp = SearchCall::through(new SearchCall($this->instance, 'GET', $endpoint, $params),
            fn() => $this->http->get($endpoint . '?' . http_build_query($params + ['api_key' => $this->apiKey])));
        $json = $resp->json();
        $error = is_array($json) && is_string($json['error'] ?? null) ? PageApiProvider::scrub($json['error'], $this->apiKey) : '';
        // A search Google has no results for is answered as an error, and SerpApi does not bill it.
        $none = $error !== '' && preg_match("/hasn't returned any results|has not returned any results|no results/i", $error) === 1;
        $this->meter->record($this->instance, 'serp', 0, $this->price->usd($resp->ok() && $error === '' ? 1 : 0));
        if ($none) { return []; }
        if (!$resp->ok()) {
            $message = 'SerpApi ' . $t['engine'] . ' returned HTTP ' . $resp->status . ': ' . ($error !== '' ? $error : PageApiProvider::scrub($resp->body, $this->apiKey));
            // No searches left on the plan: the key cannot serve this run, as a refused key cannot.
            if (preg_match('/run out of searches|out of searches|plan.*(limit|exceeded)/i', $error) === 1) { throw new ProviderError(ProviderError::AUTH, $message); }
            throw ProviderError::ofStatus($resp->status, $message);
        }
        if (!is_array($json) || $error !== '') {
            throw new ProviderError(ProviderError::SERVER, 'SerpApi ' . $t['engine'] . ' answered ' . ($error !== '' ? 'an error: ' . $error : 'with no JSON'));
        }
        return match ($type) {
            'maps' => self::places($json),
            'jobs' => self::jobs((array) ($json['jobs_results'] ?? [])),
            default => self::links((array) ($json[$t['list']] ?? [])),
        };
    }

    /** @param list<mixed> $rows @return list<array{title:?string,link:?string,description:?string,position:?int}> */
    private static function links(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r) || !is_string($r['link'] ?? null) || preg_match('#^https?://#i', $r['link']) !== 1) { continue; }
            $out[] = ['title' => $r['title'] ?? null, 'link' => $r['link'], 'description' => $r['snippet'] ?? null,
                'position' => isset($r['position']) ? (int) $r['position'] : null];
        }
        return $out;
    }

    /**
     * Google Maps places (local_results; place_results when the search names one place) as the records a maps search
     * gives. @param array<string, mixed> $json @return list<array<string, mixed>>
     */
    private static function places(array $json): array
    {
        $rows = is_array($json['local_results'] ?? null) ? $json['local_results'] : (is_array($json['place_results'] ?? null) ? [$json['place_results']] : []);
        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r) || trim((string) ($r['title'] ?? '')) === '') { continue; }
            $gps = is_array($r['gps_coordinates'] ?? null) ? $r['gps_coordinates'] : [];
            $cid = is_scalar($r['data_cid'] ?? null) ? trim((string) $r['data_cid']) : '';
            $placeId = is_scalar($r['place_id'] ?? null) ? trim((string) $r['place_id']) : '';
            $out[] = [
                'title' => $r['title'],
                'address' => $r['address'] ?? null,
                'phone' => $r['phone'] ?? null,
                'website' => $r['website'] ?? null,
                'category' => $r['type'] ?? (is_array($r['types'] ?? null) ? ($r['types'][0] ?? null) : null),
                'description' => $r['description'] ?? null,
                'rating' => $r['rating'] ?? null,
                'reviews' => $r['reviews'] ?? null,
                'price' => $r['price'] ?? null,
                // Its weekly hours when the place gives them; never its status at read time ("Closed · Opens 6:30 AM").
                'opening_hours' => \App\Lib\Harvester\Read\OpeningHours::ofMapsPlace($r),
                'latitude' => $gps['latitude'] ?? null,
                'longitude' => $gps['longitude'] ?? null,
                'thumbnail' => $r['thumbnail'] ?? null,
                'place_id' => $placeId !== '' ? $placeId : null,
                'feature_id' => $r['data_id'] ?? null,
                'cid' => $cid !== '' ? $cid : null,
                'position' => isset($r['position']) ? (int) $r['position'] : null,
                'place_url' => $cid !== '' ? self::MAPS_PLACE_BASE . '?cid=' . rawurlencode($cid)
                    : ($placeId !== '' ? self::MAPS_PLACE_BASE . '?q=place_id:' . rawurlencode($placeId) : null),
                'maps' => true,
            ];
        }
        return $out;
    }

    /** Google Jobs postings as the records a jobs search gives. @param list<mixed> $rows @return list<array<string, mixed>> */
    private static function jobs(array $rows): array
    {
        $out = [];
        foreach ($rows as $i => $j) {
            if (!is_array($j)) { continue; }
            $ext = is_array($j['detected_extensions'] ?? null) ? $j['detected_extensions'] : [];
            $apply = [];
            foreach ((array) ($j['apply_options'] ?? []) as $o) {
                if (is_array($o) && is_string($o['link'] ?? null) && $o['link'] !== '') { $apply[] = ['title' => $o['title'] ?? null, 'link' => $o['link']]; }
            }
            $location = $j['location'] ?? null;
            $out[] = [
                'title' => $j['title'] ?? null,
                'company' => $j['company_name'] ?? null,
                'location' => $location,
                'link' => $apply[0]['link'] ?? ($j['share_link'] ?? null),
                'posted' => $ext['posted_at'] ?? null,
                'salary' => $ext['salary'] ?? null,
                'remote' => isset($ext['work_from_home']) ? (bool) $ext['work_from_home']
                    : (is_string($location) && strcasecmp(trim($location), 'Anywhere') === 0 ? true : null),
                'employment_type' => $ext['schedule_type'] ?? null,
                'job_id' => $j['job_id'] ?? null,
                'via' => $j['via'] ?? null,
                'description' => $j['description'] ?? null,
                'apply_links' => $apply,
                'share_link' => $j['share_link'] ?? null,
                'position' => isset($j['position']) ? (int) $j['position'] : $i + 1,
                'jobs' => true,
            ];
        }
        return $out;
    }
}
