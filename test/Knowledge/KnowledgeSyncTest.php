<?php
namespace App\Test\Knowledge;

use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Knowledge\KnowledgeSync;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use PHPUnit\Framework\TestCase;

class KnowledgeSyncTest extends TestCase
{
    private string $storage;
    private string $bundle;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/sj_ks_' . bin2hex(random_bytes(4));
        $this->bundle = __DIR__ . '/../fixtures/knowledge/bundle';
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->storage));
    }

    /** @return array{0:array,1:array,2:array} */
    private function feeds(): array
    {
        return [
            json_decode(file_get_contents($this->bundle . '/sites.json'), true),
            json_decode(file_get_contents($this->bundle . '/recipes.json'), true),
            json_decode(file_get_contents($this->bundle . '/swagger.json'), true),
        ];
    }

    private function http(array $sites, array $recipes, array $swagger, ?string $sitesRaw = null): ArrayHttpTransport
    {
        return (new ArrayHttpTransport())
            ->on('/scrape/sites.json', new HttpResponse(200, $sitesRaw ?? json_encode($sites)))
            ->on('/scrape/recipes.json', new HttpResponse(200, json_encode($recipes)))
            ->on('/swagger.json', new HttpResponse(200, json_encode($swagger)));
    }

    private function load(): UjeebuKnowledge
    {
        return UjeebuKnowledge::load($this->storage, $this->bundle);
    }

    private const SECRET = '9f8e7d6c5b4a39281706f5e4d3c2b1a09f8e7d6c5b4a39281706f5e4d3c2b1a0';

    /** A transport that answers by URL and records every request's URL and headers. */
    private function recorder(array $byUrl): HttpTransport
    {
        return new class($byUrl) implements HttpTransport {
            /** @var list<array{0:string,1:array<string,string>}> */
            public array $seen = [];
            public function __construct(private array $byUrl) {}
            public function get(string $url, array $headers = []): HttpResponse
            {
                $this->seen[] = [$url, $headers];
                return $this->byUrl[$url] ?? new HttpResponse(404, 'not found');
            }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse
            {
                return $this->get($url, $headers);
            }
        };
    }

    public function test_with_the_secret_it_reads_the_internal_feeds_sending_the_secret_only_to_them(): void
    {
        [$s, $r, $w] = $this->feeds();
        $http = $this->recorder([
            KnowledgeSync::INTERNAL_FEEDS['sites'] => new HttpResponse(200, json_encode($s)),
            KnowledgeSync::INTERNAL_FEEDS['recipes'] => new HttpResponse(200, json_encode($r)),
            KnowledgeSync::FEEDS['swagger'] => new HttpResponse(200, json_encode($w)),
        ]);
        $res = KnowledgeSync::run($this->storage, $http, $this->bundle, self::SECRET);
        $this->assertTrue($res['ok'], (string) $res['error']);
        $urls = array_column($http->seen, 0);
        $this->assertSame([KnowledgeSync::INTERNAL_FEEDS['sites'], KnowledgeSync::INTERNAL_FEEDS['recipes'], 'https://ujeebu.com/swagger.json'], $urls);
        foreach ($http->seen as [$url, $headers]) {
            if (str_contains($url, '.internal.json')) {
                $this->assertSame('Bearer ' . self::SECRET, $headers['Authorization'] ?? null, $url);
            } else {
                $this->assertArrayNotHasKey('Authorization', $headers, 'the secret never goes to a public URL: ' . $url);
            }
            $this->assertStringNotContainsString(self::SECRET, $url, 'never in a URL');
        }
        // the copy names its sources, never the secret
        $dir = $this->storage . '/versions/' . $res['version'];
        $meta = json_decode((string) file_get_contents($dir . '/meta.json'), true);
        $this->assertSame(KnowledgeSync::INTERNAL_FEEDS, $meta['sources']);
        foreach (glob($dir . '/*') as $f) {
            $this->assertStringNotContainsString(self::SECRET, (string) file_get_contents($f), basename($f));
        }
        // the synced recipes still match pages by URL
        $this->assertNotEmpty(array_filter(json_decode((string) file_get_contents($dir . '/recipes.json'), true)['recipes'], fn($x) => !empty($x['url_pattern'])));
    }

    public function test_without_the_secret_it_reads_the_public_feeds_with_no_credentials(): void
    {
        [$s, $r, $w] = $this->feeds();
        $http = $this->recorder([
            KnowledgeSync::FEEDS['sites'] => new HttpResponse(200, json_encode($s)),
            KnowledgeSync::FEEDS['recipes'] => new HttpResponse(200, json_encode($r)),
            KnowledgeSync::FEEDS['swagger'] => new HttpResponse(200, json_encode($w)),
        ]);
        $res = KnowledgeSync::run($this->storage, $http, $this->bundle, '');
        $this->assertTrue($res['ok'], (string) $res['error']);
        $this->assertSame(array_values(KnowledgeSync::FEEDS), array_column($http->seen, 0));
        foreach ($http->seen as [, $headers]) {
            $this->assertArrayNotHasKey('Authorization', $headers);
        }
        // a value too short to be a secret is no secret
        putenv(KnowledgeSync::SECRET_ENV . '=short');
        try {
            $this->assertSame('', KnowledgeSync::secret());
            putenv(KnowledgeSync::SECRET_ENV . '=' . self::SECRET);
            $this->assertSame(self::SECRET, KnowledgeSync::secret());
            $this->assertSame(KnowledgeSync::INTERNAL_FEEDS, KnowledgeSync::feeds(KnowledgeSync::secret()));
        } finally {
            putenv(KnowledgeSync::SECRET_ENV);
        }
    }

    public function test_a_refused_or_pattern_less_internal_feed_keeps_the_previous_copy_and_never_falls_back_to_the_public_feeds(): void
    {
        [$s, $r, $w] = $this->feeds();
        $first = KnowledgeSync::run($this->storage, $this->http($s, $r, $w), $this->bundle, '');
        $this->assertTrue($first['ok'], (string) $first['error']);
        $http = $this->recorder([KnowledgeSync::INTERNAL_FEEDS['sites'] => new HttpResponse(401, '{"ok":false,"error":"Bad or missing feed key."}')]);
        $res = KnowledgeSync::run($this->storage, $http, $this->bundle, self::SECRET);
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('HTTP 401', (string) $res['error']);
        $this->assertStringContainsString(KnowledgeSync::SECRET_ENV, (string) $res['error']);
        $this->assertStringNotContainsString(self::SECRET, (string) $res['error']);
        $this->assertSame([KnowledgeSync::INTERNAL_FEEDS['sites']], array_column($http->seen, 0), 'no public feed asked instead');
        $this->assertSame($first['version'], $this->load()->version());
        // an internal recipes feed without any url_pattern (a public copy served by mistake) is refused too
        $bare = $r;
        foreach ($bare['recipes'] as $i => $x) {
            unset($bare['recipes'][$i]['url_pattern']);
        }
        $http = $this->recorder([
            KnowledgeSync::INTERNAL_FEEDS['sites'] => new HttpResponse(200, json_encode($s)),
            KnowledgeSync::INTERNAL_FEEDS['recipes'] => new HttpResponse(200, json_encode($bare)),
            KnowledgeSync::FEEDS['swagger'] => new HttpResponse(200, json_encode($w)),
        ]);
        $res = KnowledgeSync::run($this->storage, $http, $this->bundle, self::SECRET);
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('no url_pattern', (string) $res['error']);
        $this->assertSame($first['version'], $this->load()->version());
    }

    public function test_sync_writes_new_version_and_switches_current(): void
    {
        [$s, $r, $w] = $this->feeds();
        $res = KnowledgeSync::run($this->storage, $this->http($s, $r, $w), $this->bundle);
        $this->assertTrue($res['ok'], (string) $res['error']);
        $this->assertNull($res['error']);
        $k = $this->load();
        $this->assertSame($res['version'], $k->version());
        $this->assertNotSame('bundle-fixture', $k->version());
        $this->assertNotNull($k->syncedAt());
        $this->assertSame(5, $k->counts()['sites']);
    }

    public function test_malformed_feed_keeps_previous_copy(): void
    {
        [$s, $r, $w] = $this->feeds();
        $first = KnowledgeSync::run($this->storage, $this->http($s, $r, $w), $this->bundle);
        $bads = ['<html>oops</html>', substr(json_encode($s), 0, 200), json_encode(['version' => 'other/v9', 'sites' => []])];
        foreach ($bads as $bad) {
            $res = KnowledgeSync::run($this->storage, $this->http($s, $r, $w, $bad), $this->bundle);
            $this->assertFalse($res['ok']);
            $this->assertNotEmpty($res['error']);
            $this->assertSame($first['version'], $this->load()->version());
        }
        $res = KnowledgeSync::run($this->storage, (new ArrayHttpTransport())->on(null, new HttpResponse(503, 'down')), $this->bundle);
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('503', $res['error']);
        $this->assertSame($first['version'], $this->load()->version());
    }

    public function test_malformed_recipes_or_swagger_feed_keeps_previous_copy(): void
    {
        [$s, $r, $w] = $this->feeds();
        $first = KnowledgeSync::run($this->storage, $this->http($s, $r, $w), $this->bundle);
        $variants = [
            [$s, ['version' => 'ujb.recipes/v1', 'recipes' => []], $w],
            [$s, ['nothing' => 1], $w],
            [$s, $r, ['openapi' => '3.0.0', 'paths' => []]],
            [$s, $r, ['paths' => ['/serp' => ['get' => ['parameters' => []]]]]],
        ];
        foreach ($variants as [$vs, $vr, $vw]) {
            $res = KnowledgeSync::run($this->storage, $this->http($vs, $vr, $vw), $this->bundle);
            $this->assertFalse($res['ok']);
            $this->assertNotEmpty($res['error']);
            $this->assertSame($first['version'], $this->load()->version());
        }
        // a recipes feed that is HTML, and a truncated swagger
        $http = (new ArrayHttpTransport())
            ->on('/scrape/sites.json', new HttpResponse(200, json_encode($s)))
            ->on('/scrape/recipes.json', new HttpResponse(200, '<html></html>'))
            ->on('/swagger.json', new HttpResponse(200, substr(json_encode($w), 0, 50)));
        $this->assertFalse(KnowledgeSync::run($this->storage, $http, $this->bundle)['ok']);
        $this->assertSame($first['version'], $this->load()->version());
        $this->assertCount(1, glob($this->storage . '/versions/*', GLOB_ONLYDIR));
    }

    public function test_concurrent_sync_is_refused(): void
    {
        [$s, $r, $w] = $this->feeds();
        mkdir($this->storage, 0775, true);
        $fh = fopen($this->storage . '/sync.lock', 'c');
        $this->assertTrue(flock($fh, LOCK_EX | LOCK_NB));
        $res = KnowledgeSync::run($this->storage, $this->http($s, $r, $w), $this->bundle);
        $this->assertFalse($res['ok']);
        $this->assertSame('sync already running', $res['error']);
        flock($fh, LOCK_UN);
        fclose($fh);
        $this->assertTrue(KnowledgeSync::run($this->storage, $this->http($s, $r, $w), $this->bundle)['ok']);
    }

    public function test_failed_store_removes_half_written_copy(): void
    {
        [$s, $r, $w] = $this->feeds();
        // a recipes feed that passes feed validation but is unusable as a copy (no usable 'sites' array after write is impossible),
        // so force the failure by making the versions path unwritable for a new id
        mkdir($this->storage . '/versions', 0775, true);
        chmod($this->storage . '/versions', 0555);
        $res = KnowledgeSync::run($this->storage, $this->http($s, $r, $w), $this->bundle);
        chmod($this->storage . '/versions', 0775);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores directory permissions');
        }
        $this->assertFalse($res['ok']);
        $this->assertSame([], glob($this->storage . '/versions/*'));
    }

    public function test_sync_reports_changes(): void
    {
        [$s, $r, $w] = $this->feeds();
        $s['sites'] = array_values(array_filter($s['sites'], fn($x) => $x['domain'] !== 'afp.com'));
        foreach ($s['sites'] as &$x) {
            if ($x['domain'] === 'ebay.com') {
                $x['status'] = 'partial';
            }
        }
        unset($x);
        $s['sites'][] = ['site' => 'New', 'domain' => 'newsite.test', 'category' => 'misc', 'status' => 'working'];
        $r['recipes'] = array_values(array_filter($r['recipes'], fn($x) => $x['recipe'] !== 'afp'));
        $r['recipes'][] = ['recipe' => 'newsite/detail', 'site' => 'New', 'domain' => 'newsite.test', 'category' => 'misc',
            'page_type' => 'detail', 'credits' => 5, 'settings' => [], 'fields' => ['title'], 'url_pattern' => 'https://newsite.test/p/{slug}'];
        foreach ($w['paths']['/serp']['get']['parameters'] as &$p) {
            if ($p['name'] === 'search_type') {
                $p['schema']['enum'][] = 'shopping';
            }
        }
        unset($p);
        $res = KnowledgeSync::run($this->storage, $this->http($s, $r, $w), $this->bundle);
        $this->assertTrue($res['ok'], (string) $res['error']);
        $c = $res['changes'];
        $this->assertSame(['newsite.test'], $c['sites_added']);
        $this->assertSame(['afp.com'], $c['sites_removed']);
        $this->assertSame(['ebay.com: blocked -> partial'], $c['status_changed']);
        $this->assertSame(['newsite/detail'], $c['recipes_added']);
        $this->assertSame(['afp'], $c['recipes_removed']);
        $this->assertSame(['shopping'], $c['search_types']);
    }

    public function test_keeps_last_three_copies(): void
    {
        [$s, $r, $w] = $this->feeds();
        $versions = [];
        for ($i = 0; $i < 5; $i++) {
            $res = KnowledgeSync::run($this->storage, $this->http($s, $r, $w), $this->bundle);
            $this->assertTrue($res['ok']);
            $versions[] = $res['version'];
        }
        $dirs = array_map('basename', glob($this->storage . '/versions/*', GLOB_ONLYDIR));
        sort($dirs);
        $this->assertCount(3, $dirs);
        $this->assertSame(array_slice($versions, -3), $dirs);
        $this->assertSame($versions[4], $this->load()->version());
    }

    public function test_the_full_feed_is_for_hosted_and_for_installs_with_a_ujeebu_key(): void
    {
        $this->assertTrue(KnowledgeSync::allowed(true, [], []), 'hosted always syncs');
        $this->assertFalse(KnowledgeSync::allowed(false, [], []), 'self-hosted without a key keeps the guides it ships with');
        $this->assertFalse(KnowledgeSync::allowed(false, ['providers' => ['ujeebu' => '  ']], ['UJEEBU_PROD_KEY' => '']));
        $this->assertFalse(KnowledgeSync::allowed(false, ['providers' => ['serper' => 'k1', 'scraperapi' => 'k2']], []), 'another provider is not a Ujeebu key');
        $this->assertTrue(KnowledgeSync::allowed(false, ['providers' => ['ujeebu' => 'ujb-made-up']], []), 'a key saved in Settings');
        $this->assertTrue(KnowledgeSync::allowed(false, [], ['UJEEBU_PROD_KEY' => 'ujb-made-up']), 'a key in the environment');
        // Keys saved the way Setup and Settings > Providers save them today: named connections (Settings\Routing).
        $this->assertTrue(KnowledgeSync::allowed(false, ['connections' => ['ujeebu' => ['adapter' => 'ujeebu', 'key' => 'ujb-made-up']]], []), 'a Ujeebu connection');
        $this->assertTrue(KnowledgeSync::allowed(false, ['connections' => ['ujb' => ['adapter' => 'ujeebu', 'key_env' => 'MY_UJEEBU_KEY']]], ['MY_UJEEBU_KEY' => 'ujb-made-up']), 'a Ujeebu connection reading its key from the environment');
        $this->assertFalse(KnowledgeSync::allowed(false, ['connections' => ['claude' => ['adapter' => 'anthropic', 'key' => 'sk-ant-made-up'], 'fetch' => ['adapter' => 'builtin']]], []), 'no Ujeebu connection');
    }

    public function test_the_daily_sync_without_a_key_fetches_and_stamps_nothing(): void
    {
        [$s, $r, $w] = $this->feeds();
        $http = $this->http($s, $r, $w);
        $this->assertNull(KnowledgeSync::daily($this->storage, $http, $this->bundle, false, 1_800_000_000));
        $this->assertSame([], $http->requested);
        $this->assertFileDoesNotExist($this->storage . '/last-attempt', 'the first tick after a key is added syncs');
        $this->assertSame('bundle-fixture', $this->load()->version(), 'the bundled guides stay');
    }

    public function test_the_daily_sync_with_a_key_runs_once_a_day(): void
    {
        [$s, $r, $w] = $this->feeds();
        $t = 1_800_000_000;
        $first = KnowledgeSync::daily($this->storage, $this->http($s, $r, $w), $this->bundle, true, $t);
        $this->assertNotNull($first);
        $this->assertTrue($first['ok'], $first['line']);
        $this->assertStringStartsWith('knowledge synced: ', $first['line']);
        $this->assertSame((string) $t, file_get_contents($this->storage . '/last-attempt'));
        $this->assertNotSame('bundle-fixture', $this->load()->version());

        $http = $this->http($s, $r, $w);
        $this->assertNull(KnowledgeSync::daily($this->storage, $http, $this->bundle, true, $t + KnowledgeSync::DAILY - 1), 'not due');
        $this->assertSame([], $http->requested);

        $failed = KnowledgeSync::daily($this->storage, (new ArrayHttpTransport())->on(null, new HttpResponse(503, 'down')), $this->bundle, true, $t + KnowledgeSync::DAILY);
        $this->assertNotNull($failed);
        $this->assertFalse($failed['ok']);
        $this->assertStringContainsString('previous copy kept', $failed['line']);
        $this->assertSame((string) ($t + KnowledgeSync::DAILY), file_get_contents($this->storage . '/last-attempt'), 'the attempt is stamped: retried tomorrow');
    }
}
