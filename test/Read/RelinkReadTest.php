<?php
namespace App\Test\Read;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\{ScrapeProvider, UjeebuProvider};
use App\Lib\Harvester\Read\{PageCache, RecipeFieldMapper, UjeebuPageReader};
use PHPUnit\Framework\TestCase;

/**
 * A listing read again for its entries' links to their own pages (relink) is read from the page
 * HTML, which keeps them, and never from a saved copy without links on the page's host.
 */
final class RelinkReadTest extends TestCase
{
    private const URL = 'https://dir.test/list?page=2';
    private const LINKED = '<html><body><ul><li><a href="/p/1">Entry 1</a></li><li><a href="/p/2">Entry 2</a></li></ul></body></html>';

    private string $dir;
    private ArrayHttpTransport $http;
    /** @var list<array{0:string, 1:array}> scrape calls */
    private array $scraped = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_relink_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->http = new ArrayHttpTransport();
        $this->http->on('/markdown', new HttpResponse(200, (string) json_encode(['markdown' => "# List\n- Entry 1\n- Entry 2"]), ['Ujb-credits' => '2']));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function reader(PageCache $cache): UjeebuPageReader
    {
        $scrape = new class($this->scraped) implements ScrapeProvider {
            public function __construct(private array &$calls) {}
            public function fetch(string $url, array $opts = []): string { $this->calls[] = [$url, $opts]; return RelinkReadTestPage::LINKED; }
        };
        $meter = new CostMeter();
        $uj = new UjeebuProvider($this->http, $meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
        $knowledge = UjeebuKnowledge::load(sys_get_temp_dir() . '/sj_no_sync_' . bin2hex(random_bytes(3)), __DIR__ . '/../fixtures/knowledge/read');
        $llm = new FakeLlm();
        for ($i = 0; $i < 4; $i++) {
            $llm->pushExtract(['rows' => [['name' => 'Entry 1', 'phone' => '+44 20 7946 0001'], ['name' => 'Entry 2', 'phone' => '+44 20 7946 0002']]]);
        }
        $reader = new UjeebuPageReader($uj, $knowledge, new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null), $scrape, $meter);
        $reader->useCache($cache);
        return $reader;
    }

    private function cache(): PageCache
    {
        return new PageCache($this->dir . '/cache/ds1', 7, 200);
    }

    /** @return list<Field> */
    private static function schema(): array
    {
        return [new Field('name', 'string', role: 'identity'), new Field('phone', 'phone', role: 'contact')];
    }

    public function test_a_relink_read_passes_over_a_saved_copy_without_entry_links_and_reads_the_html(): void
    {
        $cache = $this->cache();
        $cache->put(self::URL, 'markdown-full', "# List\n- Entry 1\n- Entry 2", 5, 'markdown');

        $this->reader($cache)->read(self::URL, self::schema(), 'listing', ['links' => true]);

        $this->assertCount(1, $this->scraped, 'the page HTML is fetched');
        $this->assertSame(self::URL, $this->scraped[0][0]);
        $this->assertSame([], $this->http->requested, 'no markdown is read');
    }

    public function test_an_ordinary_read_keeps_the_saved_copy(): void
    {
        $cache = $this->cache();
        $cache->put(self::URL, 'markdown-full', "# List\n- Entry 1\n- Entry 2", 5, 'markdown');

        $this->reader($cache)->read(self::URL, self::schema(), 'listing');

        $this->assertSame([], $this->scraped);
        $this->assertSame([], $this->http->requested, 'served from the saved copy');
    }

    public function test_a_saved_html_copy_is_used_only_when_it_holds_entry_links(): void
    {
        $cache = $this->cache();
        $cache->put(self::URL, 'html-text;js', '<html><body><ul><li>Entry 1</li><li>Entry 2</li></ul></body></html>', 5, 'html');
        $this->reader($cache)->read(self::URL, self::schema(), 'listing', ['links' => true]);
        $this->assertCount(1, $this->scraped, 'a saved HTML copy without links is fetched again');

        $this->scraped = [];
        $this->reader($cache)->read(self::URL, self::schema(), 'listing', ['links' => true]);
        $this->assertSame([], $this->scraped, 'the copy saved with its links is used');
    }

    public function test_a_saved_copy_whose_only_host_links_are_navigation_is_fetched_again(): void
    {
        $cache = $this->cache();
        // Shaped like a directory page saved without its entries' links (all names fictional):
        // its own-host links are the menu, the footer, breadcrumbs and the pagination only.
        $cache->put(self::URL, 'html-text;js', '<html><body>'
            . '<header><a href="/">Home</a><a href="/login">Log in</a></header>'
            . '<nav><a href="/firms/a/1">Featured A</a><a href="/firms/b/2">Featured B</a></nav>'
            . '<main><p><a href="/">Directory</a> &gt; <a href="/list">List</a></p>'
            . '<ul><li>Entry 1</li><li>Entry 2</li></ul>'
            . '<a href="/list?page=1">1</a><a href="/list?page=3">3</a><a href="/about">About</a><a href="/contact">Contact</a></main>'
            . '<footer><a href="/firms/c/3">Partner C</a><a href="/legal">Legal</a></footer>'
            . '</body></html>', 5, 'html');

        $this->reader($cache)->read(self::URL, self::schema(), 'listing', ['links' => true]);

        $this->assertCount(1, $this->scraped, 'menu, breadcrumb and pagination links are not entry links');
    }
}

/** The relinked page's HTML (a constant the anonymous scrape provider can reach). */
final class RelinkReadTestPage
{
    public const LINKED = '<html><body><ul><li><a href="/p/1">Entry 1</a></li><li><a href="/p/2">Entry 2</a></li></ul></body></html>';
}
