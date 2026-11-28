<?php
namespace App\Test\Read;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Read\PageCache;
use App\Lib\Harvester\Read\RecipeFieldMapper;
use App\Lib\Harvester\Read\UjeebuPageReader;
use App\Lib\Harvester\Row;
use App\Lib\Harvester\RowEnricher;
use PHPUnit\Framework\TestCase;

/**
 * One fetch of a page per search: an answer the search already paid for is never paid again under
 * another name. A detail page the enrichment fetched rendered serves the reader's HTML read of it,
 * and the other way round; one /markdown answer serves both its filtered and its full markdown.
 * A read that needs more than a saved copy holds (js) still fetches.
 */
class OneFetchPerPageTest extends TestCase
{
    private ArrayHttpTransport $http;
    private CostMeter $meter;
    private string $dir;

    protected function setUp(): void
    {
        $this->http = new ArrayHttpTransport();
        $this->meter = new CostMeter();
        $this->dir = sys_get_temp_dir() . '/sj_onefetch_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) { @unlink($f); }
        }
        @rmdir($this->dir);
    }

    private function provider(): UjeebuProvider
    {
        return new UjeebuProvider($this->http, $this->meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
    }

    private function reader(FakeLlm $llm): UjeebuPageReader
    {
        $uj = $this->provider();
        $knowledge = UjeebuKnowledge::load($this->dir . '_k', __DIR__ . '/../fixtures/knowledge/read');
        return new UjeebuPageReader($uj, $knowledge, new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null), $uj, $this->meter);
    }

    private function requestsTo(string $path): int
    {
        return count(array_filter($this->http->requested, static fn($u) => str_contains($u, $path)));
    }

    private const DETAIL = '<html><body><h1>Dr A</h1><button>Show number</button>'
        . '<script>window.doctor = {"full_name":"Dr A","phone_number":"+212522000001"};</script></body></html>';

    public function test_a_saved_copy_under_another_mode_is_found_fresh_and_the_newest_first(): void
    {
        $now = 1_800_000_000;
        $cache = new PageCache($this->dir, 7, 200, null, static function () use (&$now): int { return $now; });
        $cache->put('https://s.test/p', 'enrich', '<p>older copy of the page, long enough to be content</p>', 5, 'enrich');
        $now += 60;
        $cache->put('https://s.test/p', 'html-text;js', '<p>newer copy of the page, long enough to be content</p>', 5, 'html');

        $hit = $cache->getAccepted('https://s.test/p', static fn(string $m): bool => true);
        $this->assertStringContainsString('newer', (string) ($hit['body'] ?? ''));
        $this->assertNull($cache->getAccepted('https://s.test/p', static fn(string $m): bool => $m === 'markdown'));
        $this->assertNull($cache->getAccepted('https://s.test/other', static fn(string $m): bool => true));
        $this->assertSame(1, $cache->served()['reads']);

        // A search that exists to find changes (notBefore) never takes a copy fetched before it.
        $later = new PageCache($this->dir, 7, 200, $now + 1, static function () use (&$now): int { return $now; });
        $this->assertNull($later->getAccepted('https://s.test/p', static fn(string $m): bool => true));
    }

    public function test_which_saved_copies_serve_an_html_read(): void
    {
        $this->assertTrue(UjeebuPageReader::servesHtmlRead('enrich', true), 'the enrichment fetched it rendered');
        $this->assertTrue(UjeebuPageReader::servesHtmlRead('html-text;js;proxy_type=advanced', true));
        $this->assertTrue(UjeebuPageReader::servesHtmlRead('html-text', false));
        $this->assertFalse(UjeebuPageReader::servesHtmlRead('html-text', true), 'a static copy may lack what js draws');
        $this->assertFalse(UjeebuPageReader::servesHtmlRead('markdown;js', false), 'markdown is no page HTML');
        $this->assertFalse(UjeebuPageReader::servesHtmlRead('markdown-full', true));
    }

    public function test_the_reader_reads_a_detail_page_the_enrichment_fetched_without_paying_again(): void
    {
        $cache = new PageCache($this->dir);
        $cache->put('https://dir.example/dr-a', RowEnricher::CACHE_MODE, self::DETAIL, 5, 'enrich');
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => "# Dr A\nDentist"])));
        $llm = (new FakeLlm())->pushExtract(['name' => 'Dr A'])->pushExtract(['name' => 'Dr A', 'phone' => '+212522000001']);
        $reader = $this->reader($llm);
        $reader->useCache($cache);

        $out = $reader->read('https://dir.example/dr-a', [new Field('name'), new Field('phone', 'phone')], 'record', ['want' => ['phone']]);

        $this->assertSame('+212522000001', $out['entries'][0]['phone'] ?? null, 'read from the page HTML');
        $this->assertSame(0, $this->requestsTo('/scrape'), 'the page HTML the search holds is not fetched again');
    }

    public function test_the_enrichment_reads_a_page_the_reader_saved_rendered_without_paying_again(): void
    {
        $cache = new PageCache($this->dir);
        $cache->put('https://dir.test/p/ann', 'html-text;js', '<a href="tel:+15125550142">(512) 555-0142</a>' . str_repeat(' ', 10), 5, 'html');
        $enricher = new RowEnricher($this->provider());
        $enricher->useCache($cache);
        $row = new Row(data: ['name' => 'Ann Lee'], provenance: ['url' => 'https://dir.test/list', 'detail_url' => 'https://dir.test/p/ann'], missingFields: ['phone']);

        $out = $enricher->enrich($row, [new Field(name: 'phone', type: 'phone', role: 'contact')]);

        $this->assertSame('+15125550142', $out->data['phone'] ?? null);
        $this->assertSame([], $this->http->requested, 'nothing fetched');
    }

    public function test_the_enrichment_still_fetches_when_only_a_static_copy_is_saved(): void
    {
        $cache = new PageCache($this->dir);
        $cache->put('https://dir.test/p/bo', 'html-text', '<p>a static copy without the number drawn by js, long enough</p>', 1, 'html');
        $this->http->on('/scrape', new HttpResponse(200, '<a href="tel:+15125550143">call</a>', ['Ujb-credits' => '5']));
        $enricher = new RowEnricher($this->provider());
        $enricher->useCache($cache);
        $row = new Row(data: ['name' => 'Bo'], provenance: ['url' => 'https://dir.test/list', 'detail_url' => 'https://dir.test/p/bo'], missingFields: ['phone']);

        $out = $enricher->enrich($row, [new Field(name: 'phone', type: 'phone', role: 'contact')]);

        $this->assertSame('+15125550143', $out->data['phone'] ?? null);
        $this->assertSame(1, $this->requestsTo('/scrape'));
    }

    public function test_one_markdown_answer_serves_the_filtered_and_the_full_markdown(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->http->on('/markdown', new HttpResponse(200, json_encode(['fit_markdown' => 'filtered view', 'markdown' => 'full view with contacts']), ['Ujb-credits' => '10']));
        }
        $uj = $this->provider();

        $this->assertSame('filtered view', $uj->markdown('https://s.test/a'));
        $this->assertSame('full view with contacts', $uj->markdown('https://s.test/a', ['prefer_full_markdown' => true]));
        $this->assertSame(1, $this->requestsTo('/markdown'), 'one answer, one payment');
        $this->assertSame(10, $this->meter->total());

        $uj->markdown('https://s.test/a', ['js' => 1]);
        $this->assertSame(2, $this->requestsTo('/markdown'), 'other fetch options are another answer');
        $uj->markdown('https://s.test/b');
        $this->assertSame(3, $this->requestsTo('/markdown'), 'another page');
    }

    /** The column fill reads an entity's home page for its links too (hint site_links): the full markdown, of the same answer. */
    public function test_a_record_read_for_the_pages_own_links_reads_its_full_markdown_with_them(): void
    {
        foreach (['https://t.test/', 'https://u.test/'] as $u) {
            $this->http->on('/markdown', new HttpResponse(200, json_encode(['fit_markdown' => 'Teehaus. Unsere Tees.',
                'markdown' => 'Teehaus. Unsere Tees. [Grüner Tee](' . $u . 'gruen)']), ['Ujb-credits' => '5']));
        }
        $llm = (new FakeLlm())->pushExtract(['name' => 'Teehaus'])->pushExtract(['name' => 'Teehaus']);
        $reader = $this->reader($llm);
        $fields = [new Field('name', 'string', role: 'identity')];

        $with = $reader->read('https://t.test/', $fields, 'record', ['site_links' => true]);
        $this->assertStringContainsString('[Grüner Tee](https://t.test/gruen)', (string) $with['text']);
        $without = $reader->read('https://u.test/', $fields, 'record');
        $this->assertStringNotContainsString('gruen', (string) $without['text'], 'a record read is the filtered markdown as before');
        $this->assertSame(2, $this->requestsTo('/markdown'));
    }

    public function test_an_answer_without_a_page_is_asked_again(): void
    {
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['fit_markdown' => '', 'markdown' => ''])))
            ->on('/markdown', new HttpResponse(200, json_encode(['fit_markdown' => 'now rendered', 'markdown' => 'now rendered'])));
        $uj = $this->provider();

        $this->assertSame('', $uj->markdown('https://s.test/a'));
        $this->assertSame('now rendered', $uj->markdown('https://s.test/a'));
        $this->assertSame(2, $this->requestsTo('/markdown'));
    }
}
