<?php
namespace App\Test\Read;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\{ArrayHttpTransport, HttpResponse};
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\CrawlerPaginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, ScraperApiProvider, UjeebuProvider};
use App\Lib\Harvester\Read\{PageCache, PageCountry, PageReader, RecipeFieldMapper, UjeebuPageReader};
use App\Lib\Harvester\Reveal\{RevealDriver, RevealOptions, RevealPageReader, RevealRecipe, RevealResult};
use App\Lib\Harvester\Row;
use App\Lib\Harvester\RowEnricher;
use App\Lib\Harvester\SingleRecordExtractor;
use PHPUnit\Framework\TestCase;

/**
 * Every page read through a provider carries the country the page needs (Read\PageCountry: proxy_country, never a proxy
 * type because of it): /markdown (which the API description does not list it for yet), /scrape, ScraperAPI's country
 * option, the reader's three paths, the enrichment's detail reads, single records, the paginator's fetch and the reveal.
 * A copy read from a country is saved apart (its mode says the country); a page that needs none keeps the keys it always
 * had, so the copies saved before stay found.
 */
final class PageCountryReadsTest extends TestCase
{
    private ArrayHttpTransport $http;
    private CostMeter $meter;
    private string $dir;

    protected function setUp(): void
    {
        $this->http = new ArrayHttpTransport();
        $this->meter = new CostMeter();
        $this->dir = sys_get_temp_dir() . '/sj_pagecountry_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ([$this->dir, $this->dir . '_k'] as $d) {
            foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
                if (is_file($f)) { @unlink($f); }
            }
            @rmdir($d);
        }
    }

    /** Ujeebu with the API description as bundled: its /markdown lists no proxy_country. */
    private function provider(): UjeebuProvider
    {
        $knowledge = UjeebuKnowledge::fromDir(dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu');
        $this->assertNotContains('proxy_country', $knowledge->endpointParams('/markdown'), 'the description does not list it yet');
        return new UjeebuProvider($this->http, $this->meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0, $knowledge);
    }

    private function reader(FakeLlm $llm, ?PageCountry $country, ?PageCache $cache = null): UjeebuPageReader
    {
        $uj = $this->provider();
        $knowledge = UjeebuKnowledge::load($this->dir . '_k', __DIR__ . '/../fixtures/knowledge/read');
        $reader = new UjeebuPageReader($uj, $knowledge, new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null), $uj, $this->meter);
        $reader->useCountry($country);
        $reader->useCache($cache);
        return $reader;
    }

    /** @return array<string, string> the query of the $i-th request to $path */
    private function query(string $path, int $i = 0): array
    {
        $urls = array_values(array_filter($this->http->requested, static fn(string $u): bool => str_contains($u, $path)));
        parse_str((string) parse_url((string) ($urls[$i] ?? ''), PHP_URL_QUERY), $q);
        return $q;
    }

    private static function morocco(): PageCountry
    {
        return PageCountry::forSearch(['serp_location' => 'Morocco'], '', 'US');
    }

    private static function us(): PageCountry
    {
        return PageCountry::forSearch(['serp_location' => 'United States'], '', 'US');
    }

    public function test_markdown_and_scrape_requests_carry_the_country_and_no_proxy_type(): void
    {
        $this->http->on('/markdown', new HttpResponse(200, (string) json_encode(['markdown' => '# Page'])))
            ->on('/scrape', new HttpResponse(200, '<html><body>page</body></html>'));
        $uj = $this->provider();
        $uj->markdown('https://shop.example.co.uk/', ['js' => 1, 'proxy_country' => 'GB']);
        $uj->fetch('https://shop.example.co.uk/p', ['proxy_country' => 'GB']);

        $this->assertSame('GB', $this->query('/markdown')['proxy_country'] ?? null, 'sent although the description does not list it');
        $this->assertArrayNotHasKey('proxy_type', $this->query('/markdown'));
        $this->assertSame('GB', $this->query('/scrape')['proxy_country'] ?? null);
        $this->assertArrayNotHasKey('proxy_type', $this->query('/scrape'), 'no residential path');
    }

    public function test_scraperapi_gets_the_country_as_its_own_option(): void
    {
        $http = (new ArrayHttpTransport())->on('api.scraperapi.com', new HttpResponse(200, '<html>ok</html>'));
        (new ScraperApiProvider($http, new CostMeter(), 'scraperapi', 'KEY'))->fetch('https://shop.example.de/', self::morocco()->apply('https://shop.example.de/', ['js' => 1]));
        parse_str((string) parse_url($http->requested[0], PHP_URL_QUERY), $q);
        $this->assertSame('de', $q['country_code'] ?? null, 'ScraperAPI takes lowercase codes (ScraperApiProvider: uk for GB)');
    }

    public function test_the_reader_reads_each_page_from_its_country_and_saves_it_apart(): void
    {
        $cache = new PageCache($this->dir);
        for ($i = 0; $i < 3; $i++) { $this->http->on('/markdown', new HttpResponse(200, (string) json_encode(['markdown' => "# Clinic $i\nA long enough page about a dental clinic."]), ['Ujb-credits' => '5'])); }
        $llm = (new FakeLlm())->pushExtract(['name' => 'A'])->pushExtract(['name' => 'B'])->pushExtract(['name' => 'C']);
        $reader = $this->reader($llm, self::morocco(), $cache);

        $reader->read('https://shop.example.co.uk/clinic', [new Field('name')], 'record');
        $reader->read('https://clinic.example.com/contact', [new Field('name')], 'record');
        $reader->read('https://clinic.example.us/contact', [new Field('name')], 'record');

        $this->assertSame('GB', $this->query('/markdown', 0)['proxy_country'] ?? null, 'its own country-code domain');
        $this->assertSame('MA', $this->query('/markdown', 1)['proxy_country'] ?? null, 'a generic host: the search\'s country');
        $this->assertArrayNotHasKey('proxy_country', $this->query('/markdown', 2), 'the default exit: none');
        $this->assertTrue($cache->has('https://shop.example.co.uk/clinic', ['markdown;proxy_country=GB']));
        $this->assertFalse($cache->has('https://shop.example.co.uk/clinic', ['markdown']), 'never saved as the default copy');
        $this->assertTrue($cache->has('https://clinic.example.us/contact', ['markdown']), 'a page that needs none keeps its key');
    }

    public function test_a_copy_saved_before_is_still_served_to_a_page_that_needs_no_country_and_not_to_one_that_does(): void
    {
        $cache = new PageCache($this->dir);
        $cache->put('https://clinic.example.com/a', 'markdown', "# Saved before\nA dental clinic page saved before page countries.", 5, 'markdown');
        $this->http->on('/markdown', new HttpResponse(200, (string) json_encode(['markdown' => "# Read from Morocco\nThe same clinic page."]), ['Ujb-credits' => '5']));

        $this->reader((new FakeLlm())->pushExtract(['name' => 'A']), self::us(), $cache)->read('https://clinic.example.com/a', [new Field('name')], 'record');
        $this->assertSame([], $this->http->requested, 'no country needed: the copy saved before serves it');

        $this->reader((new FakeLlm())->pushExtract(['name' => 'A']), self::morocco(), $cache)->read('https://clinic.example.com/a', [new Field('name')], 'record');
        $this->assertSame('MA', $this->query('/markdown')['proxy_country'] ?? null, 'a copy read from the default exit is no copy read from Morocco');
    }

    public function test_the_page_html_and_recipe_reads_carry_it_and_an_html_copy_from_another_country_is_not_taken(): void
    {
        $cache = new PageCache($this->dir);
        $cache->put('https://dir.example.com/dr-a', RowEnricher::CACHE_MODE, '<html><body><h1>Dr A</h1>read from the default exit</body></html>', 5, 'enrich');
        $this->assertTrue(UjeebuPageReader::servesHtmlRead('enrich', true));
        $this->assertFalse(UjeebuPageReader::servesHtmlRead('enrich', true, 'MA'), 'a read from Morocco takes a copy read from Morocco only');
        $this->assertTrue(UjeebuPageReader::servesHtmlRead('enrich;proxy_country=MA', true, 'MA'));
        $this->assertTrue(UjeebuPageReader::servesHtmlRead('html-text;js;proxy_country=MA', true, 'ma'));
        $this->assertFalse(UjeebuPageReader::servesHtmlRead('html-text;js;proxy_country=MA', true), 'nor the other way round');

        // A search's page with no markdown source is read from its HTML: the scrape carries the country.
        $scrape = new CapturingScrape('<html><body><h1>Dr A</h1><p>A long enough page about a dentist in Casablanca.</p></body></html>');
        $reader = new UjeebuPageReader(null, null, new LlmExtractor((new FakeLlm())->pushExtract(['name' => 'Dr A']), 'm'), new RecipeFieldMapper(null, 'm', null), $scrape);
        $reader->useCountry(self::morocco());
        $reader->read('https://dir.example.com/dr-a', [new Field('name')], 'record');
        $this->assertSame('MA', $scrape->calls[0][1]['proxy_country'] ?? null);

        // A site recipe's read too, saved under its country.
        $body = (string) json_encode(['success' => true, 'result' => ['jobs' => [['title' => 'Engineer', 'company' => 'Acme']]]]);
        $this->http->on('/scrape', new HttpResponse(200, $body, ['Ujb-credits' => '1']));
        $out = $this->reader(new FakeLlm(), self::morocco(), $cache)->read('https://board.test/acme', [new Field('name'), new Field('company')], 'listing');
        $this->assertSame('recipe', $out['via']);
        $this->assertSame('board/listing', $this->query('/scrape')['recipe'] ?? null);
        $this->assertSame('MA', $this->query('/scrape')['proxy_country'] ?? null);
        $this->assertTrue($cache->has('https://board.test/acme', ['recipe:board/listing;proxy_country=MA']));

        $this->assertSame(['markdown;js;proxy_country=GB', 'markdown-full;js;proxy_country=GB', 'markdown;proxy_country=GB', 'markdown-full;proxy_country=GB'],
            UjeebuPageReader::recordCacheModes(['js' => true], false, 'GB'), 'what a fill estimate looks up for a page read from GB');
        $this->assertSame(['markdown;js', 'markdown-full;js', 'markdown', 'markdown-full'], UjeebuPageReader::recordCacheModes(['js' => true]), 'unchanged without one');
    }

    public function test_the_enrichment_reads_a_detail_page_from_its_country_and_keeps_old_copies_of_pages_that_need_none(): void
    {
        $cache = new PageCache($this->dir);
        $cache->put('https://dir.example.com/p/old', RowEnricher::CACHE_MODE, '<a href="tel:+15125550142">(512) 555-0142</a>' . str_repeat(' page ', 120), 5, 'enrich');
        $this->http->on('/scrape', new HttpResponse(200, '<a href="tel:+212522000001">call</a>' . str_repeat(' page ', 120), ['Ujb-credits' => '5']));
        $phone = [new Field(name: 'phone', type: 'phone', role: 'contact')];
        $row = static fn(string $url): Row => new Row(data: ['name' => 'Dr A'], provenance: ['url' => 'https://dir.example.com/list', 'detail_url' => $url], missingFields: ['phone']);

        $us = new RowEnricher($this->provider());
        $us->useCache($cache);
        $us->useCountry(self::us());
        $this->assertSame('+15125550142', $us->enrich($row('https://dir.example.com/p/old'), $phone)->data['phone'] ?? null);
        $this->assertSame([], $this->http->requested, 'no country needed: the copy saved before serves it');

        $ma = new RowEnricher($this->provider());
        $ma->useCache($cache);
        $ma->useCountry(self::morocco());
        $this->assertSame(['url' => 'https://dir.example.com/p/new', 'opts' => ['js' => 1, 'proxy_country' => 'MA']], $ma->plannedFetch($row('https://dir.example.com/p/new'), $phone),
            'a read ahead side by side carries it too');
        $this->assertSame('+212522000001', $ma->enrich($row('https://dir.example.com/p/new'), $phone)->data['phone'] ?? null);
        $this->assertSame('MA', $this->query('/scrape')['proxy_country'] ?? null);
        $this->assertTrue($cache->has('https://dir.example.com/p/new', ['enrich;proxy_country=MA']));
        $this->assertNull($ma->plannedFetch($row('https://dir.example.com/p/new'), $phone), 'saved under its country: not read again');
    }

    public function test_single_records_and_the_paginator_carry_it(): void
    {
        $scrape = new CapturingScrape('<html><head><title>Smile Dental</title></head><body><h1>Smile Dental</h1><a href="tel:+212522000001">call</a></body></html>');
        $single = new SingleRecordExtractor($scrape);
        $single->useCountry(self::morocco());
        $single->extract('https://smile.example.com/');
        $this->assertSame(['js' => 1, 'proxy_country' => 'MA'], $scrape->calls[0][1]);

        $pager = new CrawlerPaginator($scrape);
        $pager->useCountry(self::morocco());
        $pager->next('https://dir.example.de/list', 1);
        $this->assertSame(['js' => 1, 'proxy_country' => 'DE'], $scrape->calls[1][1]);

        $plain = new CrawlerPaginator($scrape);
        $plain->next('https://dir.example.de/list', 1);
        $this->assertSame(['js' => 1], $scrape->calls[2][1], 'no page countries: the request as it was');
    }

    public function test_a_reveal_carries_it_and_its_saved_copy_is_kept_apart(): void
    {
        $driver = new CapturingReveal();
        $inner = new GivenPageReader();
        $reveal = new RevealPageReader($inner, $driver);
        $cache = new PageCache($this->dir);
        $reveal->useCache($cache);
        $reveal->useCountry(self::morocco());

        $reveal->read('https://dir.example.com/dr-a', [new Field('name')], 'record', ['settings' => ['auto_proxy' => 1]]);
        $this->assertSame(['auto_proxy' => 1, 'proxy_country' => 'MA'], $driver->settings[0]);

        // A reveal saved for the page read from Morocco is read back at no cost; the one saved for a page that needs no country too.
        $key = RevealPageReader::cacheKey('fake', (new RevealOptions())->recipe(null));
        $log = (string) json_encode(['log' => [], 'captured' => []]);
        $cache->put('https://dir.example.com/dr-b', $key . ';proxy_country=MA', '<html><body>revealed in Morocco, a long enough page</body></html>', 5, 'reveal');
        $cache->put('https://dir.example.com/dr-b', $key . ';proxy_country=MA' . RevealPageReader::LOG_SUFFIX, $log, 0, 'reveal');
        $out = $reveal->read('https://dir.example.com/dr-b', [new Field('name')], 'record');
        $this->assertFalse($out['fetched']);
        $this->assertCount(1, $driver->settings, 'not revealed again');

        $us = new RevealPageReader($inner, $driver);
        $us->useCache($cache);
        $us->useCountry(self::us());
        $cache->put('https://dir.example.com/dr-c', $key, '<html><body>revealed before, a long enough page</body></html>', 5, 'reveal');
        $cache->put('https://dir.example.com/dr-c', $key . RevealPageReader::LOG_SUFFIX, $log, 0, 'reveal');
        $this->assertFalse($us->read('https://dir.example.com/dr-c', [new Field('name')], 'record')['fetched'], 'its key is the one it always had');
        $this->assertTrue($us->read('https://dir.example.com/dr-b', [new Field('name')], 'record')['fetched'] ?? false, 'the copy from Morocco is not the default exit\'s');
    }
}

/** A scrape that answers every page with one body and keeps what it was asked. */
final class CapturingScrape implements ScrapeProvider
{
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $calls = [];

    public function __construct(private readonly string $body) {}

    public function fetch(string $url, array $opts = []): string
    {
        $this->calls[] = [$url, $opts];
        return $this->body;
    }
}

/** A reveal driver that keeps the settings it was given and answers a page a click left (never read). */
final class CapturingReveal implements RevealDriver
{
    /** @var list<array<string, mixed>> */
    public array $settings = [];

    public function name(): string { return 'fake'; }

    public function reveal(string $url, ?RevealRecipe $recipe, RevealOptions $options): RevealResult
    {
        $this->settings[] = $options->settings;
        return new RevealResult('<html></html>', [], [], 0, 0.0, false, null, true, 'fake', true);
    }
}

/** A reader of the page it is handed. */
final class GivenPageReader implements PageReader
{
    public function read(string $url, array $schema, string $mode, array $hints = []): array
    {
        return ['entries' => [], 'page_type' => null, 'via' => 'none', 'credits' => 0, 'next_url' => null];
    }
}
