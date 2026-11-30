<?php
namespace App\Test\SelfHosted\Contract;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmRecorder, LlmReplay};
use App\Lib\Harvester\Provider\{FallbackSerpProvider, FirecrawlProvider, ProviderError, ProviderPrice, ScrapingBeeProvider, SerpApiProvider};
use PHPUnit\Framework\TestCase;

/**
 * The contract of the search adapters added beside Serper, on answers their APIs gave (test/fixtures/providers, recorded
 * 2026-11-30, the key taken out) and made-up ones in their shape, with the network blocked: SerpApi (web, news, maps, jobs,
 * videos), ScrapingBee's Google Search API (web, news) and Firecrawl's search (web, news). Each type's results in the shape
 * the engine reads (links; maps places and job postings as records), a country and a language sent as each API takes them,
 * the next results page, a search with no results, its refusals by kind, its cost, a search type it lacks refused before
 * anything is sent and passed over in a chain, and its answers kept with the run's recording without the key.
 */
final class SearchApiContractTest extends TestCase
{
    private const KEY = 'serp-fake-key-0123456789';

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
    }

    private static function serpapi(ProviderTape $t, ?CostMeter $m = null): SerpApiProvider
    {
        return new SerpApiProvider($t, $m ?? new CostMeter(), 'serpapi', self::KEY, ProviderPrice::calls(25.0));
    }

    private static function failure(callable $call): \Throwable
    {
        try { $call(); } catch (\Throwable $e) { return $e; }
        throw new \LogicException('no failure');
    }

    // ── The place ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_place_finer_than_a_country_is_sent_as_each_api_takes_it(): void
    {
        $denver = ['location' => 'Denver, Colorado, United States'];
        $this->assertSame(['us', 'Denver, Colorado, United States'], [\App\Lib\Harvester\Provider\SearchPlace::of($denver)->country, \App\Lib\Harvester\Provider\SearchPlace::of($denver)->place]);
        $this->assertSame(['de', null], [\App\Lib\Harvester\Provider\SearchPlace::of(['location' => 'Germany'])->country, \App\Lib\Harvester\Provider\SearchPlace::of(['location' => 'Germany'])->place]);
        $this->assertSame([null, null], [\App\Lib\Harvester\Provider\SearchPlace::of(['location' => 'Europe'])->country, \App\Lib\Harvester\Provider\SearchPlace::of(['location' => 'Europe'])->place], 'a group of countries is no place on a map');

        $t = ProviderTape::of('serpapi-maps', 'serpapi-search');
        self::serpapi($t)->search('dog grooming salon', ['search_type' => 'maps'] + $denver);
        self::serpapi($t)->search('dog grooming salon', $denver);
        $this->assertSame(['us', 'Denver, Colorado, United States', '12'], [$t->query(0)['gl'], $t->query(0)['location'], $t->query(0)['z']], 'Google Maps read at a city\'s zoom');
        $this->assertArrayNotHasKey('z', $t->query(1));
        $bee = ProviderTape::of('scrapingbee-search');
        (new ScrapingBeeProvider($bee, new CostMeter(), 'scrapingbee', self::KEY))->search('dog grooming salon', $denver);
        $this->assertSame('us', $bee->query()['country_code'], 'its Google Search API takes the country');
        $fc = ProviderTape::of('firecrawl-search');
        (new FirecrawlProvider($fc, new CostMeter(), 'firecrawl', self::KEY))->search('dog grooming salon', $denver);
        $this->assertSame('US', $fc->json()['country']);
    }

    // ── SerpApi ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_serpapi_serves_every_search_type_in_the_shape_the_engine_reads_and_meters_each_search(): void
    {
        $t = ProviderTape::of('serpapi-search', 'serpapi-news', 'serpapi-maps', 'serpapi-jobs', 'serpapi-videos');
        $m = new CostMeter();
        $p = self::serpapi($t, $m);
        $web = $p->search('specialty coffee roasters portland', ['location' => 'US', 'lang' => 'en']);
        $this->assertSame(['title' => 'Best Portland Coffee Roasters As Told By a Coffee Snob', 'link' => 'https://www.emeraldpalate.com/best-portland-coffee-roasters/'],
            array_intersect_key($web[0], ['title' => 1, 'link' => 1]));
        $this->assertSame(['engine' => 'google', 'q' => 'specialty coffee roasters portland', 'gl' => 'us', 'hl' => 'en', 'api_key' => self::KEY], $t->query(0));
        $news = $p->search('coffee roaster opens', ['search_type' => 'news']);
        $this->assertSame(['google', 'nws'], [$t->query(1)['engine'], $t->query(1)['tbm']]);
        $this->assertStringStartsWith('https://', $news[0]['link']);
        $places = $p->search('coffee roasters in portland oregon', ['search_type' => 'maps']);
        $this->assertSame(['google_maps', 'search'], [$t->query(2)['engine'], $t->query(2)['type']]);
        $first = $places[0];
        $this->assertSame(['Sterling Coffee Roasters', '518 NW 21st Ave, Portland, OR 97209', 'http://sterling.coffee/', 'Coffee shop', 4.8, 841, true],
            [$first['title'], $first['address'], $first['website'], $first['category'], $first['rating'], $first['reviews'], $first['maps']]);
        $this->assertSame('https://maps.google.com/?cid=9801327684547407909', $first['place_url'], 'its own maps page, by its cid');
        $this->assertStringContainsString('Monday', (string) $first['opening_hours'], 'its weekly hours, never its status at read time');
        $jobs = $p->search('barista jobs portland oregon', ['search_type' => 'jobs']);
        $this->assertSame(['Black Rock Coffee Bar', 'Portland, OR', 'Part-time', true], [$jobs[0]['company'], $jobs[0]['location'], $jobs[0]['employment_type'], $jobs[0]['jobs']]);
        $this->assertStringStartsWith('https://www.indeed.com/', (string) $jobs[0]['link'], 'its first apply link');
        $videos = $p->search('pour over coffee technique', ['search_type' => 'videos']);
        $this->assertSame('https://www.youtube.com/watch?v=FQWhY5mPGRg', $videos[0]['link']);
        $this->assertSame(['google_jobs', 'google_videos'], [$t->query(3)['engine'], $t->query(4)['engine']]);
        $this->assertSame([5, round(5 * 25.0 / 1000, 4), 0], [$m->requests()['serpapi'], $m->totalUsd(), $m->total()]);
        $this->assertSame(['search', 'news', 'maps', 'jobs', 'videos'], $p->searchTypes());
    }

    public function test_serpapi_pages_by_the_first_result_and_google_jobs_gives_its_first_page_only(): void
    {
        $t = ProviderTape::of('serpapi-search', 'serpapi-maps');
        $p = self::serpapi($t);
        $p->search('roasters', ['page' => 3]);
        $p->search('roasters', ['search_type' => 'maps', 'page' => 2]);
        $this->assertSame(['20', '20'], [$t->query(0)['start'], $t->query(1)['start']], '10 web results a page, 20 places a page');
        $this->assertSame([], $p->search('barista jobs', ['search_type' => 'jobs', 'page' => 2]));
        $this->assertCount(2, $t->sent, 'nothing sent for a jobs page past the first');
    }

    public function test_serpapi_answers_no_results_as_an_empty_list_unbilled_and_its_refusals_by_kind(): void
    {
        $m = new CostMeter();
        $none = new HttpResponse(200, '{"search_metadata":{"status":"Success"},"error":"Google hasn\'t returned any results for this query."}');
        $this->assertSame([], self::serpapi(ProviderTape::of($none), $m)->search('zzqx no such thing'));
        $this->assertSame(0.0, $m->totalUsd(), 'SerpApi does not bill a search with no results');
        $kinds = [];
        foreach (['serpapi-key-refused', new HttpResponse(429, '{"error":"Your account has run out of searches."}'), new HttpResponse(429, '{"error":"Too many requests."}'),
                  new HttpResponse(400, '{"error":"Missing query `q` parameter."}'), new HttpResponse(503, '{"error":"Something went wrong."}'), new HttpResponse(200, 'not json')] as $answer) {
            $e = self::failure(fn() => self::serpapi(ProviderTape::of($answer))->search('q'));
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            $kinds[] = $e instanceof ProviderError ? $e->kind : $e::class;
        }
        $this->assertSame([ProviderError::AUTH, ProviderError::AUTH, ProviderError::THROTTLED, ProviderError::INVALID, ProviderError::SERVER, ProviderError::SERVER], $kinds,
            'a refused key and no searches left take it out of the run; a rate limit and a server error go to the next');
    }

    // ── ScrapingBee's Google Search API ────────────────────────────────────────────────────────────────────────────

    public function test_scrapingbee_searches_google_web_and_news_with_its_key_in_a_header_at_its_billed_credits(): void
    {
        $t = ProviderTape::of('scrapingbee-search', 'scrapingbee-news');
        $m = new CostMeter();
        $p = new ScrapingBeeProvider($t, $m, 'scrapingbee', self::KEY, ProviderPrice::credits(0.2533));
        $web = $p->search('specialty coffee roasters portland', ['location' => 'US', 'lang' => 'en', 'page' => 2]);
        $this->assertSame('https://wheatlesswanderlust.com/best-coffee-shops-in-portland/', $web[0]['link']);
        $this->assertSame(['search' => 'specialty coffee roasters portland', 'search_type' => 'classic', 'country_code' => 'us', 'language' => 'en', 'page' => '2'], $t->query(0));
        $this->assertSame('https://app.scrapingbee.com/api/v1/store/google', strtok($t->sent[0]['url'], '?'));
        $this->assertSame('Bearer ' . self::KEY, $t->sent[0]['headers']['Authorization']);
        $news = $p->search('coffee roaster opens', ['search_type' => 'news']);
        $this->assertSame(['news', 'https://www.cbsnews.com/boston/video/former-massachusetts-teacher-starts-mobile-coffee-roasting-business/'], [$t->query(1)['search_type'], $news[0]['link']]);
        $this->assertSame([2, round(20 * 0.2533 / 1000, 4)], [$m->requests()['scrapingbee'], $m->totalUsd()], 'its Spb-Cost: 10 credits a search');
    }

    public function test_a_search_type_a_provider_lacks_is_refused_before_anything_is_sent_and_a_chain_sends_it_to_one_that_serves_it(): void
    {
        $bee = ProviderTape::of();
        $e = self::failure(fn() => (new ScrapingBeeProvider($bee, new CostMeter(), 'scrapingbee', self::KEY))->search('coffee roasters portland', ['search_type' => 'maps']));
        $this->assertInstanceOf(ProviderError::class, $e);
        $this->assertSame(ProviderError::INVALID, $e->kind);
        $serp = ProviderTape::of('serpapi-maps');
        $chain = new FallbackSerpProvider([new ScrapingBeeProvider($bee, new CostMeter(), 'scrapingbee', self::KEY), self::serpapi($serp),
            new FirecrawlProvider($bee, new CostMeter(), 'firecrawl', self::KEY)]);
        $this->assertSame('Sterling Coffee Roasters', $chain->search('coffee roasters in portland oregon', ['search_type' => 'maps'])[0]['title']);
        $this->assertSame([[], 1], [$bee->sent, count($serp->sent)]);
        $this->assertSame(['search', 'news'], (new FirecrawlProvider($bee, new CostMeter(), 'firecrawl', self::KEY))->searchTypes());
    }

    // ── Firecrawl's search ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_firecrawl_searches_the_web_and_news_and_pages_by_asking_for_more(): void
    {
        $t = ProviderTape::of('firecrawl-search', 'firecrawl-news', 'firecrawl-search');
        $m = new CostMeter();
        $p = new FirecrawlProvider($t, $m, 'firecrawl', self::KEY, ProviderPrice::credits(3.8));
        $web = $p->search('specialty coffee roasters portland', ['location' => 'us']);
        $this->assertSame(['query' => 'specialty coffee roasters portland', 'limit' => 10, 'sources' => ['web'], 'country' => 'US'], $t->json(0));
        $this->assertSame(['https://www.emeraldpalate.com/best-portland-coffee-roasters/', 1], [$web[0]['link'], $web[0]['position']]);
        $news = $p->search('coffee roaster opens', ['search_type' => 'news']);
        $this->assertSame(['news'], $t->json(1)['sources']);
        $this->assertStringStartsWith('https://www.cbsnews.com/', $news[0]['link']);
        // A second results page asks for twenty and keeps the ones past the first ten (the recording holds three: none past ten).
        $this->assertSame([], $p->search('specialty coffee roasters portland', ['page' => 2]));
        $this->assertSame(20, $t->json(2)['limit']);
        $this->assertSame(round(6 * 3.8 / 1000, 4), $m->totalUsd(), 'its creditsUsed: 2 credits a search');
        $this->assertSame('Bearer ' . self::KEY, $t->sent[0]['headers']['Authorization']);
        $e = self::failure(fn() => (new FirecrawlProvider(ProviderTape::of('firecrawl-key-refused'), new CostMeter(), 'firecrawl', self::KEY))->search('q'));
        $this->assertSame(ProviderError::AUTH, $e instanceof ProviderError ? $e->kind : null);
        $e = self::failure(fn() => (new FirecrawlProvider(ProviderTape::of(new HttpResponse(402, '{"success":false,"error":"Payment required: insufficient credits"}')), new CostMeter(), 'firecrawl', self::KEY))->search('q'));
        $this->assertSame(ProviderError::AUTH, $e instanceof ProviderError ? $e->kind : null, 'a plan with no credits left cannot serve the run');
    }

    // ── The recording ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_their_answers_are_kept_with_the_run_and_replayed_without_the_key_or_the_network(): void
    {
        $dir = sys_get_temp_dir() . '/sj_searchapi_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        try {
            $rec = LlmRecorder::open($dir, 'ds1', 'run1', 10 * 1048576, 90, 2048 * 1048576);
            ActiveLlmTape::swap($rec);
            $live = [self::serpapi(ProviderTape::of('serpapi-maps'))->search('coffee roasters in portland oregon', ['search_type' => 'maps']),
                (new ScrapingBeeProvider(ProviderTape::of('scrapingbee-search'), new CostMeter(), 'scrapingbee', self::KEY))->search('specialty coffee roasters portland'),
                (new FirecrawlProvider(ProviderTape::of('firecrawl-news'), new CostMeter(), 'firecrawl', self::KEY))->search('coffee roaster opens', ['search_type' => 'news'])];
            ActiveLlmTape::swap(LlmReplay::fromFiles([$rec->path()]));
            $nowhere = ProviderTape::of();
            $again = [self::serpapi($nowhere)->search('coffee roasters in portland oregon', ['search_type' => 'maps']),
                (new ScrapingBeeProvider($nowhere, new CostMeter(), 'scrapingbee', self::KEY))->search('specialty coffee roasters portland'),
                (new FirecrawlProvider($nowhere, new CostMeter(), 'firecrawl', self::KEY))->search('coffee roaster opens', ['search_type' => 'news'])];
            $this->assertSame($live, $again);
            $this->assertSame([], $nowhere->sent);
            $this->assertStringNotContainsString(self::KEY, (string) file_get_contents($rec->path()));
        } finally {
            ActiveLlmTape::swap(null);
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}
