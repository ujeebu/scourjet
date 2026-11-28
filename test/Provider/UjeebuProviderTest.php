<?php
namespace App\Test\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Provider\UjeebuProvider;
use PHPUnit\Framework\TestCase;

class UjeebuProviderTest extends TestCase
{
    private string|false $loggedTo = false;

    protected function setUp(): void
    {
        $this->loggedTo = ini_set('error_log', '/dev/null');   // expected warnings (pauses, fallbacks) stay out of the output
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->loggedTo);
    }

    private function provider(ArrayHttpTransport $http, CostMeter $m): UjeebuProvider
    {
        return new UjeebuProvider($http, $m, 'ujeebu-qa', 'http://gw.test', 'ApiKey', 'KEY', 1.0);
    }

    private static function sentParam(ArrayHttpTransport $http, string $name): ?string
    {
        $q = [];
        parse_str((string) parse_url($http->requested[0], PHP_URL_QUERY), $q);
        return isset($q[$name]) ? (string) $q[$name] : null;
    }

    /** A knowledge copy whose swagger lists exactly $types as the /serp search_type enum. */
    private function knowledgeWithTypes(array $types): UjeebuKnowledge
    {
        $src = dirname(__DIR__) . '/fixtures/knowledge/bundle';
        $dir = sys_get_temp_dir() . '/sj-know-' . bin2hex(random_bytes(4));
        mkdir($dir);
        foreach (['sites.json', 'recipes.json', 'meta.json'] as $f) {
            copy("$src/$f", "$dir/$f");
        }
        $sw = json_decode((string) file_get_contents("$src/swagger.json"), true);
        foreach ($sw['paths']['/serp']['get']['parameters'] as $i => $p) {
            if (($p['name'] ?? '') === 'search_type') {
                $sw['paths']['/serp']['get']['parameters'][$i]['schema']['enum'] = $types;
            }
        }
        file_put_contents("$dir/swagger.json", json_encode($sw));
        try {
            return UjeebuKnowledge::fromDir($dir);
        } finally {
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
    }

    private function sentExtra(string $query, array $opts, bool $deferred = false): ?string
    {
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, '{"organic_results":[]}'));
        $p = $this->provider($http, new CostMeter());
        $deferred ? $p->searchDeferred($query, $opts) : $p->search($query, $opts);
        return self::sentParam($http, 'extra_params');
    }

    public function test_site_query_gets_the_web_tab_param(): void
    {
        $this->assertSame('udm=14', $this->sentExtra('site:zenrows.com (customers OR "case studies")', []));
        $this->assertSame('udm=14', $this->sentExtra('customers (SITE:zenrows.com)', ['search_type' => 'search']));
        $this->assertSame('udm=14', $this->sentExtra('site:zenrows.com customers', [], true));
    }

    public function test_the_word_site_is_not_an_operator(): void
    {
        $this->assertNull($this->sentExtra('best site for jobs', []));
        $this->assertNull($this->sentExtra('website:foo.com', []));
        $this->assertNull($this->sentExtra('mysite:zenrows.com', []));
    }

    public function test_other_search_types_are_left_alone(): void
    {
        foreach (['maps', 'news', 'images', 'jobs'] as $t) {
            $this->assertNull($this->sentExtra('site:zenrows.com', ['search_type' => $t]), $t);
        }
    }

    public function test_existing_extra_params_are_merged_once(): void
    {
        $this->assertSame('hl=fr&udm=14', $this->sentExtra('site:a.com x', ['extra_params' => 'hl=fr']));
        $this->assertSame('udm=14', $this->sentExtra('site:a.com x', ['extra_params' => 'udm=14']));
        $this->assertSame('hl=fr&udm=14', $this->sentExtra('site:a.com x', ['extra_params' => 'hl=fr&udm=14']));
        $this->assertSame('hl=fr', $this->sentExtra('no operator', ['extra_params' => 'hl=fr']));
    }

    public function test_serp_sends_auto_resolve_goto(): void
    {
        $body = '{"organic_results":[{"title":"A","link":"https://a.test","position":1}]}';
        $http = (new ArrayHttpTransport())
            ->on('/serp', new HttpResponse(200, $body))
            ->on('/serp', new HttpResponse(200, '{"jobs":[]}'));
        $p = $this->provider($http, new CostMeter());
        $p->search('q');
        $p->search('q', ['search_type' => 'jobs', 'auto_resolve_goto' => 0]);
        foreach ($http->requested as $url) {
            $this->assertStringContainsString('auto_resolve_goto=1', $url);
            $this->assertStringNotContainsString('auto_resolve_goto=0', $url);
        }
    }

    public function test_deferred_search_answers_at_once_with_the_real_links(): void
    {
        // auto_resolve_goto holds the answer ~30s: a deferred search does not send it and keeps
        // the redirect links for later.
        $serp = ['organic_results' => [
            ['title' => 'A', 'link' => 'https://a.test/x', 'position' => 1],
            ['title' => 'B', 'link' => 'https://www.google.com/goto?url=CAESAgg', 'position' => 2],
        ]];
        $http = (new ArrayHttpTransport())->on('/serp?', new HttpResponse(200, json_encode($serp), ['Ujb-credits' => '5']));
        $m = new CostMeter();

        $r = $this->provider($http, $m)->searchDeferred('q', ['auto_resolve_goto' => 1]);

        $this->assertCount(1, $http->requested, 'no resolve call yet');
        $this->assertStringNotContainsString('auto_resolve_goto', $http->requested[0]);
        $this->assertSame(['https://a.test/x'], array_column($r['links'], 'link'), 'redirect links are left out for now');
        $this->assertSame($serp, $r['pending'], 'the answer to resolve later');
        $this->assertSame(5, $m->total());
    }

    public function test_deferred_search_without_redirect_links_has_nothing_pending(): void
    {
        $http = (new ArrayHttpTransport())->on('/serp?', new HttpResponse(200, '{"organic_results":[{"title":"A","link":"https://a.test/","position":1}]}'));
        $r = $this->provider($http, new CostMeter())->searchDeferred('q');
        $this->assertSame(['https://a.test/'], array_column($r['links'], 'link'));
        $this->assertNull($r['pending']);
    }

    public function test_deferred_maps_search_is_an_ordinary_search(): void
    {
        $http = (new ArrayHttpTransport())->on('/serp?', new HttpResponse(200, json_encode(['maps_results' => [['title' => 'Place', 'phone' => '0522 11 22 33']]])));
        $r = $this->provider($http, new CostMeter())->searchDeferred('q', ['search_type' => 'maps']);
        $this->assertSame('Place', $r['links'][0]['title']);
        $this->assertTrue($r['links'][0]['maps']);
        $this->assertNull($r['pending']);
    }

    public function test_resolve_deferred_posts_the_answer_and_answers_the_resolved_links(): void
    {
        $serp = ['organic_results' => [
            ['title' => 'A', 'link' => 'https://a.test/x', 'position' => 1],
            ['title' => 'B', 'link' => 'https://www.google.com/goto?url=CAESAgg', 'position' => 2],
            ['title' => 'C', 'link' => 'https://www.google.com/goto?url=CAESAhh', 'position' => 3],
        ]];
        $resolved = $serp;
        $resolved['organic_results'][1]['link'] = 'https://b.test/y';
        $resolved['retry_after'] = 5;   // C did not resolve yet: left out
        $http = (new ArrayHttpTransport())->on('/serp/resolve', new HttpResponse(200, json_encode($resolved), ['Ujb-credits' => '0']));

        $r = $this->provider($http, new CostMeter())->resolveDeferred($serp);

        $this->assertSame(['https://a.test/x', 'https://b.test/y'], array_column($r['links'], 'link'));
        $this->assertSame($serp, json_decode($http->postedBodies[0], true), 'the /serp answer is posted as-is');
        $this->assertSame($resolved, $r['pending'], 'C is still a redirect link: the answer to try again');
        $this->assertSame(5, $r['retry_after']);
        $this->assertSame(1, $r['unresolved']);
    }

    public function test_a_fully_resolved_answer_has_nothing_pending(): void
    {
        $serp = ['organic_results' => [['title' => 'B', 'link' => 'https://www.google.com/goto?url=CAESAgg', 'position' => 1]]];
        $http = (new ArrayHttpTransport())->on('/serp/resolve', new HttpResponse(200, '{"organic_results":[{"title":"B","link":"https://b.test/","position":1}]}'));
        $r = $this->provider($http, new CostMeter())->resolveDeferred($serp);
        $this->assertSame(['https://b.test/'], array_column($r['links'], 'link'));
        $this->assertNull($r['pending']);
    }

    public function test_a_failed_or_busy_deferred_resolve_is_to_be_tried_again(): void
    {
        $serp = ['organic_results' => [['title' => 'B', 'link' => 'https://www.google.com/goto?url=CAESAgg', 'position' => 1]]];
        foreach ([new HttpResponse(500, 'oops'), new HttpResponse(429, '{"error":"API rate limit exceeded"}')] as $resp) {
            $inner = (new ArrayHttpTransport())->on('/serp/resolve', $resp);
            $http = new \App\Lib\Harvester\Http\RetryingTransport($inner, static function (float $s): void {}, 3, 0.0);
            $p = new UjeebuProvider($http, new CostMeter(), 'ujeebu-prod', 'http://gw.test', 'ApiKey', 'KEY', 1.0);

            $r = $p->resolveDeferred($serp);

            $this->assertSame([], $r['links']);
            $this->assertSame($serp, $r['pending'], 'the answer is kept to try again');
            $this->assertSame(30, $r['retry_after']);
            $this->assertSame(1, $r['unresolved']);
            $this->assertCount(1, $inner->requested, 'a busy resolve is not retried at once');
            $this->assertSame([], $http->pausedHosts());
        }
    }

    public function test_unresolved_goto_links_are_resolved_via_post(): void
    {
        $serp = ['organic_results' => [
            ['title' => 'A', 'link' => 'https://www.google.com/goto?url=https%3A%2F%2Fa.test%2Fx', 'position' => 1],
            ['title' => 'B', 'link' => 'https://b.test/', 'position' => 2],
        ], 'retry_after' => 5];
        $resolved = $serp;
        $resolved['organic_results'][0]['link'] = 'https://a.test/x';
        unset($resolved['retry_after']);
        $http = (new ArrayHttpTransport())
            ->on('/serp?', new HttpResponse(200, json_encode($serp), ['Ujb-credits' => '10']))
            ->on('/serp/resolve', new HttpResponse(200, json_encode($resolved), ['Ujb-credits' => '0']));
        $m = new CostMeter();
        $rows = $this->provider($http, $m)->search('q');

        $this->assertSame('https://a.test/x', $rows[0]['link']);
        $this->assertSame('https://b.test/', $rows[1]['link']);
        $this->assertStringEndsWith('/serp/resolve', $http->requested[1]);
        $this->assertSame($serp, json_decode($http->postedBodies[0], true), 'the /serp answer is posted as-is');
        $this->assertSame(10, $m->total());
    }

    public function test_resolved_links_need_no_post(): void
    {
        $body = '{"organic_results":[{"title":"A","link":"https://a.test/url?x=1","position":1}]}';
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, $body));
        $rows = $this->provider($http, new CostMeter())->search('q');
        $this->assertSame('https://a.test/url?x=1', $rows[0]['link'], 'a /url? path on a non-Google host is a real link');
        $this->assertCount(1, $http->requested);
    }

    public function test_failed_resolve_keeps_the_original_results(): void
    {
        $serp = ['organic_results' => [['title' => 'A', 'link' => 'https://www.google.com/url?q=https://a.test', 'position' => 1]]];
        $http = (new ArrayHttpTransport())
            ->on('/serp?', new HttpResponse(200, json_encode($serp)))
            ->on('/serp/resolve', new HttpResponse(500, 'oops'));
        $rows = $this->provider($http, new CostMeter())->search('q');
        $this->assertSame('https://www.google.com/url?q=https://a.test', $rows[0]['link']);
    }

    /** A 429 from the free resolve keeps the original answer and never pauses the API host for the pass. */
    public function test_rate_limited_resolve_keeps_the_answer_without_pausing_the_api(): void
    {
        $serp = ['organic_results' => [['title' => 'A', 'link' => 'https://www.google.com/url?q=https://a.test', 'position' => 1]]];
        $inner = new ArrayHttpTransport();
        $inner->on('/serp?', new HttpResponse(200, json_encode($serp)));
        for ($i = 0; $i < 4; $i++) {
            $inner->on('/serp/resolve', new HttpResponse(429, '{"error":"API rate limit exceeded"}'));
        }
        $inner->on('/serp?', new HttpResponse(200, '{"organic_results":[{"title":"B","link":"https://b.test/","position":1}]}'));
        $http = new \App\Lib\Harvester\Http\RetryingTransport($inner, static function (float $s): void {}, 3, 0.0);
        $p = new UjeebuProvider($http, new CostMeter(), 'ujeebu-prod', 'http://gw.test', 'ApiKey', 'KEY', 1.0);

        $rows = $p->search('q');

        $this->assertSame('https://www.google.com/url?q=https://a.test', $rows[0]['link'], 'the original answer is kept');
        $this->assertSame([], $http->pausedHosts(), 'the API host is not paused');
        $this->assertSame('https://b.test/', $p->search('q2')[0]['link'], 'the next search still reaches the API');
    }

    public function test_jobs_results_become_records(): void
    {
        $body = json_encode(['jobs' => [
            [
                'position' => 1, 'title' => 'Senior Software Engineer', 'company_name' => 'Acme', 'location' => 'Anywhere',
                'via' => 'Board One', 'description' => 'Build things.', 'extensions' => ['3 days ago', 'Full-time'],
                'detected_extensions' => ['posted_at' => '3 days ago', 'schedule_type' => 'Full-time', 'salary' => '150K–180K a year', 'work_from_home' => true],
                'apply_options' => [['title' => 'Board One', 'link' => 'https://board.test/jobs/1'], ['title' => 'Acme', 'link' => 'https://acme.test/careers/1']],
                'share_link' => 'https://www.google.com/search?ibp=htl;jobs#x', 'job_id' => 'JID1',
            ],
            ['position' => 2, 'title' => 'Product Manager', 'company_name' => 'Beta', 'location' => 'Toronto, ON', 'share_link' => 'https://www.google.com/search?ibp=htl;jobs#y', 'job_id' => 'JID2'],
        ]]);
        $http = (new ArrayHttpTransport())->on('search_type=jobs', new HttpResponse(200, $body, ['Ujb-credits' => '20']));
        $rows = $this->provider($http, new CostMeter())->search('software engineer', ['search_type' => 'jobs', 'remote' => 1]);

        $this->assertCount(2, $rows);
        $this->assertTrue($rows[0]['jobs']);
        $this->assertSame('Senior Software Engineer', $rows[0]['title']);
        $this->assertSame('Acme', $rows[0]['company']);
        $this->assertSame('Anywhere', $rows[0]['location']);
        $this->assertSame('https://board.test/jobs/1', $rows[0]['link']);
        $this->assertSame('3 days ago', $rows[0]['posted']);
        $this->assertSame('150K–180K a year', $rows[0]['salary']);
        $this->assertTrue($rows[0]['remote']);
        $this->assertSame('JID1', $rows[0]['job_id']);
        $this->assertSame('Full-time', $rows[0]['employment_type']);
        $this->assertSame('Board One', $rows[0]['via']);
        $this->assertSame(1, $rows[0]['position']);
        $this->assertCount(2, $rows[0]['apply_links']);

        $this->assertSame('Beta', $rows[1]['company']);
        $this->assertSame('https://www.google.com/search?ibp=htl;jobs#y', $rows[1]['link'], 'share link when there is no apply option');
        $this->assertNull($rows[1]['salary']);
        $this->assertNull($rows[1]['remote']);
    }

    public function test_search_type_validated_from_knowledge(): void
    {
        $k = $this->knowledgeWithTypes(['search', 'news', 'jobs', 'scholar']);
        $cases = ['scholar' => 'scholar', 'jobs' => 'jobs', 'text' => 'search', 'maps' => 'search', 'video' => 'search'];
        foreach ($cases as $given => $sent) {
            $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, '{}'));
            $p = new UjeebuProvider($http, new CostMeter(), 'ujeebu-prod', 'http://gw.test', 'ApiKey', 'KEY', 1.0, $k);
            $p->search('q', ['search_type' => $given]);
            $this->assertSame($sent, self::sentParam($http, 'search_type'), "'$given' is sent as '$sent'");
        }
    }

    public function test_markdown_returns_the_filtered_markdown(): void
    {
        $http = (new ArrayHttpTransport())->on('/markdown', new HttpResponse(200, '{"markdown":"# All","fit_markdown":"# Fit"}', ['Ujb-credits' => '5']));
        $m = new CostMeter();
        $this->assertSame('# Fit', $this->provider($http, $m)->markdown('https://x.test/p', ['js' => 1]));
        $this->assertStringContainsString('url=https%3A%2F%2Fx.test%2Fp', $http->requested[0]);
        $this->assertStringContainsString('js=1', $http->requested[0]);
        $this->assertSame(5, $m->total());
    }

    public function test_markdown_full_preference_uses_the_whole_page_and_is_not_sent(): void
    {
        $body = '{"markdown":"# All\\nCall 555-0100","fit_markdown":"# Fit"}';
        $http = (new ArrayHttpTransport())->on('/markdown', new HttpResponse(200, $body))->on('/markdown', new HttpResponse(200, '{"fit_markdown":"# Fit only"}'));
        $p = $this->provider($http, new CostMeter());
        $this->assertSame("# All\nCall 555-0100", $p->markdown('https://x.test/p', ['prefer_full_markdown' => true]));
        $this->assertStringNotContainsString('prefer_full_markdown', $http->requested[0]);
        $this->assertSame('# Fit only', $p->markdown('https://x.test/p', ['prefer_full_markdown' => true]), 'falls back to fit_markdown');
    }

    public function test_markdown_with_links_adds_the_pages_link_list_the_filtered_text_drops(): void
    {
        // The filtered markdown keeps no link; the answer's references list them, by label (as the
        // API answers by default: no extra call, no extra credits).
        $refs = "\n\n## References\n\n[1]: /login \"Login\"\n[2]: https://l.shop.test/l?k=9 \"Walmart\$929.98\"\n[3]: javascript:void(0) \"Menu\"\n[4]: https://l.shop.test/l?k=9 \"Walmart\$929.98\"";
        $body = json_encode(['markdown' => "# Phone\nLowest at Walmart", 'fit_markdown' => "# Phone\nLowest at Walmart", 'references' => $refs]);
        $http = (new ArrayHttpTransport())->on('/markdown', new HttpResponse(200, $body))->on('/markdown', new HttpResponse(200, $body));
        $p = $this->provider($http, new CostMeter());

        $md = $p->markdown('https://shop.test/phones/p1', ['with_links' => true]);

        $this->assertSame("# Phone\nLowest at Walmart\n\n## Links on the page\n- [Login](https://shop.test/login)\n- [Walmart\$929.98](https://l.shop.test/l?k=9)", $md);
        $this->assertStringNotContainsString('with_links', $http->requested[0], 'a local option, never sent');
        $this->assertSame("# Phone\nLowest at Walmart", $p->markdown('https://shop.test/phones/p1'), 'only when asked');
    }

    public function test_a_search_of_another_type_gives_the_links_its_answer_lists_under_its_own_name(): void
    {
        // A videos search answers {"videos": [...]}, a news search {"news": [...]}: never "no results".
        $body = json_encode(['metadata' => ['number_of_results' => 2], 'pagination' => ['api' => ['next' => 'https://api.test/serp?page=2']],
            'videos' => [['title' => 'Humphrey Yang', 'url' => 'https://videos.example/channel/1', 'description' => '2.1M subscribers', 'position' => 1],
                ['title' => 'Graham Stephan', 'url' => 'https://videos.example/channel/2', 'position' => 2]]]);
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, $body))->on('/serp', new HttpResponse(200, $body));
        $p = $this->provider($http, new CostMeter());

        $links = $p->search('finance channels', ['search_type' => 'videos']);
        $this->assertSame(['https://videos.example/channel/1', 'https://videos.example/channel/2'], array_column($links, 'link'));
        $this->assertSame('Humphrey Yang', $links[0]['title']);
        $this->assertSame(['https://videos.example/channel/1', 'https://videos.example/channel/2'], array_column($p->searchDeferred('finance channels', ['search_type' => 'videos'])['links'], 'link'));
    }

    private static function params(string $url): array
    {
        $q = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        return $q;
    }

    /** Access settings are translated to each endpoint's own params (as its API description lists them). */
    public function test_markdown_gets_only_the_params_its_endpoint_accepts(): void
    {
        $http = (new ArrayHttpTransport())->on('/markdown', new HttpResponse(200, '{"markdown":"x"}'));
        $this->provider($http, new CostMeter())->markdown('https://x.test/p', ['js' => 1, 'auto_proxy' => 1, 'auto_captcha_solve' => 1, 'wait_for' => 500]);

        $this->assertEqualsCanonicalizing(
            ['js' => '1', 'auto_captcha_solve' => '1', 'url' => 'https://x.test/p'],
            self::params($http->requested[0]),
            'no auto_proxy and proxy_type unset (/markdown picks it); wait_for is a /scrape param',
        );
    }

    public function test_scrape_gets_only_the_params_its_endpoint_accepts(): void
    {
        $http = (new ArrayHttpTransport())->on('/scrape', new HttpResponse(200, '<html></html>'))
            ->on('/scrape', new HttpResponse(200, '{"result":{}}'));
        $p = $this->provider($http, new CostMeter());
        $p->fetch('https://x.test/p', ['auto_proxy' => 1, 'premium_proxy' => 1]);
        $p->scrapeRecipe('https://x.test/p', 'x/listing', ['auto_proxy' => 1, 'auto_captcha_solve' => 1, 'wait_for' => 500]);

        $this->assertEqualsCanonicalizing(
            ['url' => 'https://x.test/p', 'js' => '1', 'auto_proxy' => '1', 'proxy_type' => 'premium'],
            self::params($http->requested[0]),
            'premium_proxy is not a /scrape param: proxy_type=premium is',
        );
        $this->assertEqualsCanonicalizing(
            ['url' => 'https://x.test/p', 'recipe' => 'x/listing', 'auto_proxy' => '1', 'auto_captcha_solve' => '1', 'wait_for' => '500'],
            self::params($http->requested[1]),
        );
    }

    /** The endpoint params come from the synced API description when it describes the endpoint. */
    public function test_endpoint_params_follow_the_synced_api_description(): void
    {
        $src = dirname(__DIR__) . '/fixtures/knowledge/bundle';
        $dir = sys_get_temp_dir() . '/sj-know-' . bin2hex(random_bytes(4));
        mkdir($dir);
        foreach (['sites.json', 'recipes.json', 'meta.json'] as $f) {
            copy("$src/$f", "$dir/$f");
        }
        $sw = json_decode((string) file_get_contents("$src/swagger.json"), true);
        $sw['paths']['/markdown']['get']['parameters'] = [['name' => 'url'], ['name' => 'js'], ['name' => 'auto_proxy']];
        file_put_contents("$dir/swagger.json", json_encode($sw));
        try {
            $k = UjeebuKnowledge::fromDir($dir);
        } finally {
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
        $http = (new ArrayHttpTransport())->on('/markdown', new HttpResponse(200, '{"markdown":"x"}'));
        (new UjeebuProvider($http, new CostMeter(), 'ujeebu-prod', 'http://gw.test', 'ApiKey', 'KEY', 1.0, $k))
            ->markdown('https://x.test/p', ['auto_proxy' => 1, 'auto_captcha_solve' => 1]);

        $this->assertEqualsCanonicalizing(['url' => 'https://x.test/p', 'auto_proxy' => '1'], self::params($http->requested[0]));
    }

    public function test_scrape_recipe_returns_the_json_body(): void
    {
        $http = (new ArrayHttpTransport())->on('/scrape', new HttpResponse(200, '{"success":true,"result":{"jobs":[{"title":"A"}]}}', ['Ujb-credits' => '3']));
        $out = $this->provider($http, new CostMeter())->scrapeRecipe('https://board.test/acme', 'board/listing', ['js' => 1, 'wait_for' => 500]);
        $this->assertSame('A', $out['result']['jobs'][0]['title']);
        $q = [];
        parse_str((string) parse_url($http->requested[0], PHP_URL_QUERY), $q);
        $this->assertSame(['url' => 'https://board.test/acme', 'recipe' => 'board/listing', 'js' => '1', 'wait_for' => '500'], $q);
    }

    public function test_search_maps_results_and_records_usd(): void
    {
        $body = '{"organic_results":[{"title":"Dir","link":"https://dir.test/d","position":1}]}';
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, $body, ['Ujb-credits' => '25']));
        $m = new CostMeter();
        $rows = $this->provider($http, $m)->search('dentist Austin', ['location' => 'us']);
        $this->assertSame('https://dir.test/d', $rows[0]['link']);
        $this->assertSame(25, $m->total());
        $this->assertSame(0.025, round($m->totalUsd(), 4));
        $this->assertSame(['credits' => 25, 'usd' => 0.025], $m->byInstance()['ujeebu-qa']);
    }

    /**
     * The Ujeebu /serp API only accepts search|images|news|videos|maps|jobs|job|ai and 400s on anything
     * else. Configs drafted by the LLM used "text"/"video"/"shopping", which made every query fail.
     */
    public function test_search_type_is_normalised_to_values_the_api_accepts(): void
    {
        $cases = ['text' => 'search', 'video' => 'videos', 'shopping' => 'search', 'news' => 'news', 'maps' => 'maps', 'nonsense' => 'search'];
        foreach ($cases as $given => $sent) {
            $body = '{"organic_results":[{"title":"A","link":"https://a.test","position":1}]}';
            $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, $body));
            $this->provider($http, new CostMeter())->search('q', ['search_type' => $given, 'location' => 'ma']);
            $this->assertSame($sent, self::sentParam($http, 'search_type'), "'$given' is sent as '$sent'");
        }
    }

    public function test_search_maps_search_type_returns_maps_records_with_marker(): void
    {
        $body = json_encode(['maps_results' => [
            ['title' => 'Cabinet Dr Alami', 'address' => '5 Rue Hassan II, Casablanca', 'category' => 'Dentist', 'rating' => 4.7, 'reviews' => 120, 'cid' => 'ABC123', 'position' => 1],
            ['title' => 'Dr Benali Clinic',  'address' => '12 Av Mohammed V, Rabat',   'category' => 'Dentist', 'rating' => 4.2, 'reviews' => 80,  'cid' => 'DEF456', 'position' => 2],
        ]]);
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, $body, ['Ujb-credits' => '50']));
        $m = new CostMeter();
        $rows = $this->provider($http, $m)->search('dentiste casablanca', ['search_type' => 'maps']);

        $this->assertCount(2, $rows);
        // Each item has the maps marker
        $this->assertTrue($rows[0]['maps']);
        $this->assertTrue($rows[1]['maps']);
        // Key fields are present
        $this->assertSame('Cabinet Dr Alami', $rows[0]['title']);
        $this->assertSame('5 Rue Hassan II, Casablanca', $rows[0]['address']);
        $this->assertSame('Dentist', $rows[0]['category']);
        $this->assertSame('ABC123', $rows[0]['cid']);
        // No link key on maps records
        $this->assertArrayNotHasKey('link', $rows[0]);
        // Credits still recorded
        $this->assertSame(50, $m->total());
    }

    /** Maps places carry what Ujeebu returns for them: phone, website, description and the rest. */
    public function test_maps_records_keep_phone_website_and_description(): void
    {
        $body = json_encode(['maps_results' => [[
            'address' => '121 Pickle Rd, Austin, TX 78704', 'category' => 'Coffee shop', 'cid' => '1269',
            'description' => 'A ton of flavor.', 'feature_id' => '0x86:0xb0', 'gps_coordinates' => ['latitude' => 30.22, 'longitude' => -97.76],
            'opening_hours' => 'Open', 'phone' => '(512) 763-7216', 'place_id' => 'ChIJA7', 'position' => 2, 'price' => '$10-20',
            'rating' => 4.7, 'reviews' => 4417, 'thumbnail' => 'https://img.test/t.png', 'title' => 'Cosmic Pickle',
            'website' => 'https://www.cosmic.test/',
        ]]]);
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, $body));
        $r = $this->provider($http, new CostMeter())->search('coffee', ['search_type' => 'maps'])[0];

        $this->assertSame('(512) 763-7216', $r['phone']);
        $this->assertSame('https://www.cosmic.test/', $r['website']);
        $this->assertSame('A ton of flavor.', $r['description']);
        $this->assertSame('$10-20', $r['price']);
        $this->assertSame('ChIJA7', $r['place_id']);
        $this->assertSame(30.22, $r['latitude']);
        $this->assertSame(-97.76, $r['longitude']);
        $this->assertSame('https://img.test/t.png', $r['thumbnail']);
        $this->assertTrue($r['maps']);
    }

    public function test_search_organic_back_compat_when_no_search_type(): void
    {
        $body = json_encode(['organic_results' => [
            ['title' => 'Directory', 'link' => 'https://dir.test/d', 'position' => 1],
        ]]);
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, $body, ['Ujb-credits' => '25']));
        $rows = $this->provider($http, new CostMeter())->search('dentist Austin');

        $this->assertCount(1, $rows);
        $this->assertSame('https://dir.test/d', $rows[0]['link']);
        $this->assertArrayNotHasKey('maps', $rows[0]);
    }

    public function test_fetch_returns_body_and_defaults_js_to_1(): void
    {
        $http = (new ArrayHttpTransport())->on('/scrape', new HttpResponse(200, '<html>x</html>', ['Ujb-credits' => '1']));
        $m = new CostMeter();
        $this->assertSame('<html>x</html>', $this->provider($http, $m)->fetch('https://x.test'));
        $this->assertSame(1, $m->total());
        $this->assertStringContainsString('js=1', urldecode($http->requested[0]));
    }

    public function test_fetch_explicit_js0_overrides_default(): void
    {
        $http = (new ArrayHttpTransport())->on('/scrape', new HttpResponse(200, '<html>y</html>', ['Ujb-credits' => '1']));
        $m = new CostMeter();
        $this->assertSame('<html>y</html>', $this->provider($http, $m)->fetch('https://x.test', ['js' => 0]));
        $this->assertStringContainsString('js=0', urldecode($http->requested[0]));
    }

    public function test_non_2xx_throws(): void
    {
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(503, '{"error":"no eligible proxy profile available"}'));
        $this->expectException(\RuntimeException::class);
        $this->provider($http, new CostMeter())->search('x');
    }

    public function test_each_search_type_the_api_describes_gives_its_links_as_recorded_live(): void
    {
        \App\Test\Support\PrivateData::need('test/fixtures/serp_types_live.json');
        // The answers of the non-web search types as the API gave them (news, images, jobs live on
        // 2026-11-14, videos from a recorded run): each one's results under its own name.
        $live = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/serp_types_live.json'), true);
        foreach (['news' => 'link', 'images' => 'link', 'videos' => 'url'] as $type => $key) {
            $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, (string) json_encode($live[$type])));
            $links = $this->provider($http, new CostMeter())->search('q', ['search_type' => $type]);
            $this->assertSame(array_column($live[$type][$type], $key), array_column($links, 'link'), $type);
            $this->assertNotSame('', (string) $links[0]['title'], $type);
        }
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, (string) json_encode($live['jobs'])));
        $jobs = $this->provider($http, new CostMeter())->search('q', ['search_type' => 'jobs']);
        $this->assertCount(count($live['jobs']['jobs']), $jobs);
        $this->assertSame($live['jobs']['jobs'][0]['apply_options'][0]['link'], $jobs[0]['link']);
        $this->assertSame($live['jobs']['jobs'][0]['company_name'], $jobs[0]['company']);
    }

    public function test_redirect_links_of_a_search_of_another_type_are_resolved_too(): void
    {
        $goto = 'https://www.google.com/goto?url=CAESabc';
        $body = json_encode(['videos' => [['title' => 'Alpha', 'url' => $goto, 'position' => 1], ['title' => 'Beta', 'url' => 'https://videos.example/c/beta', 'position' => 2]]]);
        $resolved = json_encode(['videos' => [['title' => 'Alpha', 'url' => 'https://videos.example/c/alpha', 'position' => 1], ['title' => 'Beta', 'url' => 'https://videos.example/c/beta', 'position' => 2]]]);
        $http = (new ArrayHttpTransport())->on('/serp/resolve', new HttpResponse(200, $resolved))->on('/serp', new HttpResponse(200, $body));
        $links = $this->provider($http, new CostMeter())->search('q', ['search_type' => 'videos']);

        $this->assertSame(['https://videos.example/c/alpha', 'https://videos.example/c/beta'], array_column($links, 'link'));

        // Deferred: the real link at once, the redirect one left for resolveDeferred.
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, $body));
        $d = $this->provider($http, new CostMeter())->searchDeferred('q', ['search_type' => 'videos']);
        $this->assertSame(['https://videos.example/c/beta'], array_column($d['links'], 'link'));
        $this->assertNotNull($d['pending']);
    }
}
