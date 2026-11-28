<?php
namespace App\Test\Read;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Read\RecipeFieldMapper;
use App\Lib\Harvester\Read\UjeebuPageReader;
use PHPUnit\Framework\TestCase;

/**
 * Ujeebu's render router (ujeebu.router_mode): proxy_type no longer picks the route, so the page reader makes no
 * automatic proxy_type step-up. With the setting off the step-up is unchanged (UjeebuPageReaderTest:
 * test_markdown_steps_up_to_a_stronger_proxy_on_an_unknown_host_that_blocks).
 */
class UjeebuRouterModeTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private ArrayHttpTransport $http;

    protected function setUp(): void
    {
        // The router mode as built, before the read retries (read_retries off). fail_fast_reads stays as committed: in router
        // mode it stands down (Read\FailFast::on), so this mode's plain retry of the same request is sent.
        $this->parked([], ['read_retries']);
        $this->http = new ArrayHttpTransport();
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    private function reader(bool $routerMode, ?FakeLlm $llm = null): UjeebuPageReader
    {
        $meter = new CostMeter();
        // Told the router mode as the reader is, as production builds them from one setting (ujeebu.router_mode).
        $uj = new UjeebuProvider($this->http, $meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0, null, $routerMode);
        $knowledge = UjeebuKnowledge::load(sys_get_temp_dir() . '/sj_no_sync_' . bin2hex(random_bytes(3)), __DIR__ . '/../fixtures/knowledge/read');
        return new UjeebuPageReader($uj, $knowledge, new LlmExtractor($llm ?? (new FakeLlm())->pushExtract(['rows' => []])->pushExtract(['rows' => []]), 'm'),
            new RecipeFieldMapper(null, 'm', null), null, $meter, null, 8, $routerMode);
    }

    private function schema(): array
    {
        return [new Field('name'), new Field('company'), new Field('location')];
    }

    private function req(int $i): string
    {
        return urldecode($this->http->requested[$i]);
    }

    public function test_a_blocked_read_is_retried_once_plain_and_the_hosts_next_page_carries_no_proxy_type(): void
    {
        $this->http->on('/markdown', new HttpResponse(403, '{"error":"blocked"}'))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Dr A']), []))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Dr B']), []));
        $reader = $this->reader(true);

        $out = $reader->read('https://unknown.example/list', $this->schema(), 'listing');
        $this->assertCount(2, $this->http->requested, 'one read and one plain retry');
        $this->assertStringNotContainsString('proxy_type', $this->req(0));
        $this->assertStringNotContainsString('proxy_type', $this->req(1), 'the retry is plain');
        $this->assertStringContainsString('retried once', $out['notices'][0] ?? '');
        $this->assertStringNotContainsString('costs more', $out['notices'][0] ?? '');

        $reader->read('https://unknown.example/list?page=2', $this->schema(), 'listing');
        $this->assertStringNotContainsString('proxy_type', $this->req(2), 'the host is not remembered as stepped up');
        $this->noProxyTypeAnywhere();
    }

    private function noProxyTypeAnywhere(): void
    {
        foreach (array_keys($this->http->requested) as $i) {
            $this->assertStringNotContainsString('proxy_type', $this->req($i), 'call ' . $i . ': router mode never sends a proxy_type of its own');
        }
    }

    private function md(string $text): HttpResponse
    {
        return new HttpResponse(200, json_encode(['markdown' => $text]), []);
    }

    /** Reads a page, ignoring a failed read. @return list<string> the notices of a read that gave a page */
    private function tryRead(UjeebuPageReader $reader, string $url): array
    {
        try {
            return $reader->read($url, $this->schema(), 'listing')['notices'] ?? [];
        } catch (\RuntimeException) {
            return [];
        }
    }

    public function test_a_render_failure_retried_with_js_is_not_retried_again(): void
    {
        $this->http->on('/markdown', new HttpResponse(502, 'bad gateway'))
            ->on('/markdown', $this->md(''))
            ->on('/markdown', $this->md('Dr A'));

        $this->tryRead($this->reader(true), 'https://unknown.example/');

        $this->assertLessThanOrEqual(2, count($this->http->requested), 'the js retry is the one retry');
        $this->assertStringNotContainsString('js=1', $this->req(0));
        $this->assertStringContainsString('js=1', $this->req(1));
        $this->noProxyTypeAnywhere();
    }

    public function test_a_plain_retry_after_a_render_failure_keeps_the_js_choice(): void
    {
        $this->http->on('/markdown', new HttpResponse(502, 'bad gateway'))
            ->on('/markdown', $this->md('Dr A'))                      // page 1: the js retry reads it
            ->on('/markdown', new HttpResponse(502, 'bad gateway'))   // page 2 (js host): fails again
            ->on('/markdown', $this->md('Dr B'));                     // the plain retry
        $reader = $this->reader(true);
        $reader->read('https://unknown.example/', $this->schema(), 'listing');
        $reader->read('https://unknown.example/p2', $this->schema(), 'listing');

        $this->assertCount(4, $this->http->requested);
        $this->assertStringContainsString('js=1', $this->req(2));
        $this->assertStringContainsString('js=1', $this->req(3), 'the plain retry keeps the js choice');
        $this->noProxyTypeAnywhere();
    }

    public function test_a_host_that_keeps_failing_stops_being_retried(): void
    {
        for ($i = 0; $i < 5; $i++) { $this->http->on('/markdown', new HttpResponse(502, 'bad gateway')); }
        $reader = $this->reader(true);

        $this->tryRead($reader, 'https://flaky.example/p1');   // call, js retry (unrecovered 1)
        $this->tryRead($reader, 'https://flaky.example/p2');   // call, plain retry (unrecovered 2)
        $this->assertCount(4, $this->http->requested);

        $this->tryRead($reader, 'https://flaky.example/p3');
        $this->assertCount(5, $this->http->requested, 'the next page of an unreadable host costs exactly one call');
        $this->tryRead($reader, 'https://flaky.example/p4');
        $this->assertCount(6, $this->http->requested, 'and again one call, no retry');
        $this->noProxyTypeAnywhere();
    }

    public function test_a_host_that_blocks_on_two_retries_in_a_row_is_blocked_for_the_pass(): void
    {
        for ($i = 0; $i < 5; $i++) { $this->http->on('/markdown', new HttpResponse(403, '{"error":"blocked"}')); }
        $reader = $this->reader(true);
        foreach (['https://walled.example/a', 'https://walled.example/b', 'https://walled.example/c'] as $i => $url) {
            try {
                $reader->read($url, $this->schema(), 'listing');
                $this->fail('a blocked read gives no page');
            } catch (\RuntimeException $e) {
                if ($i === 2) { $this->assertStringContainsString('not read again', $e->getMessage()); }
            }
        }
        $this->assertCount(4, $this->http->requested, 'a read and a retry for each of the two first pages, nothing for the third');
        $this->noProxyTypeAnywhere();
    }

    public function test_a_host_that_recovers_keeps_its_retry(): void
    {
        $blocked = new HttpResponse(403, '{"error":"blocked"}');
        foreach ([$blocked, $blocked,            // page 1: retry fails (1 in a row)
                  $blocked, $this->md('B'),      // page 2: retry recovers (reset)
                  $blocked, $blocked,            // page 3: retry fails (1 in a row)
                  $blocked, $this->md('D')] as $r) {   // page 4: still retried, recovers
            $this->http->on('/markdown', $r);
        }
        $reader = $this->reader(true, (new FakeLlm())->pushExtract(['rows' => []])->pushExtract(['rows' => []]));
        $this->tryRead($reader, 'https://shaky.example/p1');
        $reader->read('https://shaky.example/p2', $this->schema(), 'listing');
        $this->tryRead($reader, 'https://shaky.example/p3');
        $reader->read('https://shaky.example/p4', $this->schema(), 'listing');

        $this->assertCount(8, $this->http->requested, 'every page of the host got its retry');
        $this->noProxyTypeAnywhere();
    }

    public function test_the_retry_notice_is_given_once_per_host_per_pass(): void
    {
        $blocked = new HttpResponse(403, '{"error":"blocked"}');
        foreach ([$blocked, $this->md('A'), $blocked, $this->md('B')] as $r) { $this->http->on('/markdown', $r); }
        $reader = $this->reader(true);
        $first = $reader->read('https://unknown.example/1', $this->schema(), 'listing')['notices'];
        $second = $reader->read('https://unknown.example/2', $this->schema(), 'listing')['notices'];
        $this->assertCount(1, array_filter($first, static fn($n) => str_contains($n, 'retried once')));
        $this->assertCount(0, array_filter($second, static fn($n) => str_contains($n, 'retried once')));
        $this->assertCount(4, $this->http->requested, 'the second page was still retried');
    }

    public function test_a_host_the_saved_pages_remember_as_blocked_gets_one_read_and_no_retry(): void
    {
        $dir = sys_get_temp_dir() . '/sj_router_' . bin2hex(random_bytes(3));
        try {
            $cache = new \App\Lib\Harvester\Read\PageCache($dir, 7, 200, null, fn(): int => time());
            $cache->rememberHost('walled.example', ['blocked']);
            $this->http->on('/markdown', new HttpResponse(403, '{"error":"blocked"}'))->on('/markdown', $this->md('never asked'));
            $reader = $this->reader(true);
            $reader->useCache($cache);
            try {
                $reader->read('https://walled.example/a', $this->schema(), 'listing');
                $this->fail('the block is reported');
            } catch (\RuntimeException) {
            }
            $this->assertCount(1, $this->http->requested, 'one read, no retry');
            $this->noProxyTypeAnywhere();
        } finally {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            @rmdir($dir);
        }
    }

    public function test_a_proxy_type_a_user_or_recipe_asked_for_is_still_sent(): void
    {
        $this->http->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Dr A']), []));
        $this->reader(true)->read('https://unknown.example/list', $this->schema(), 'listing', ['settings' => ['proxy_type' => 'premium']]);
        $this->assertStringContainsString('proxy_type=premium', $this->req(0));
    }

    public function test_with_router_mode_off_the_old_step_up_still_happens(): void
    {
        $this->http->on('/markdown', new HttpResponse(403, '{"error":"blocked"}'))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Dr A']), []))
            ->on('/markdown', new HttpResponse(200, json_encode(['markdown' => 'Dr B']), []));
        $reader = $this->reader(false);
        $reader->read('https://unknown.example/list', $this->schema(), 'listing');
        $this->assertStringContainsString('proxy_type=advanced', $this->req(1));
        $reader->read('https://unknown.example/list?page=2', $this->schema(), 'listing');
        $this->assertStringContainsString('proxy_type=advanced', $this->req(2));
    }

    public function test_the_remembered_proxy_host_of_an_earlier_pass_is_ignored_in_router_mode_and_the_cache_modes_follow(): void
    {
        $this->assertContains('markdown;js;proxy_type=advanced', UjeebuPageReader::recordCacheModes(['js' => true, 'proxy' => true]), 'off: unchanged');
        $this->assertSame(['markdown;js', 'markdown-full;js', 'markdown', 'markdown-full'],
            UjeebuPageReader::recordCacheModes(['js' => true, 'proxy' => true], true), 'no proxy_type in the modes a router-mode read looks up');
    }

    public function test_the_setting_is_off_by_default_and_read_from_the_file_or_the_environment(): void
    {
        $was = getenv('SCOURJET_UJEEBU_ROUTER_MODE');
        try {
            putenv('SCOURJET_UJEEBU_ROUTER_MODE');
            $this->assertFalse(HarvesterConfig::defaults()->ujeebuRouterMode(), 'off by default');
            $on = HarvesterConfig::fromArray(['ujeebu' => ['router_mode' => true]]);
            $this->assertTrue($on->ujeebuRouterMode(), 'the file');
            foreach (['' => true, '0' => false, 'false' => false, '1' => true, 'true' => true, 'banana' => false] as $v => $want) {
                putenv('SCOURJET_UJEEBU_ROUTER_MODE=' . $v);
                $this->assertSame($want, $on->ujeebuRouterMode(), "file on, env '{$v}' (empty: the file decides; unparseable: off)");
            }
            putenv('SCOURJET_UJEEBU_ROUTER_MODE=1');
            $this->assertTrue(HarvesterConfig::defaults()->ujeebuRouterMode(), 'the environment turns it on');
            putenv('SCOURJET_UJEEBU_ROUTER_MODE=');
            $this->assertFalse(HarvesterConfig::defaults()->ujeebuRouterMode(), 'empty: off');
        } finally {
            putenv($was === false ? 'SCOURJET_UJEEBU_ROUTER_MODE' : 'SCOURJET_UJEEBU_ROUTER_MODE=' . $was);
        }
    }
}
