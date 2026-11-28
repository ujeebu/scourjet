<?php
namespace App\Test\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{FetchRefused, HostPacer, HttpResponse, HttpTransport, PinnedFetchTransport, RobotsRules};
use App\Lib\Harvester\Provider\{BuiltinFetchProvider, EscalatingScrapeProvider, FallbackScrapeProvider};
use App\Test\Support\FakeSites;
use PHPUnit\Framework\TestCase;

/**
 * The built-in fetcher's rules: plain HTTP with its own user agent, robots.txt kept to (asked once a site, before any page),
 * redirects each admitted, at most one request a site every two seconds, no JavaScript (a page with no text without a
 * browser is refused, saying so), what the site answered in the words the escalation reads, and a page it failed on in a
 * pass never sent twice. Its transport keeps it off private addresses. Nothing leaves the process.
 */
final class BuiltinFetchProviderTest extends TestCase
{
    private const SHOP = 'https://shops.test/bakeries';

    private function fetcher(FakeSites $sites, ?CostMeter $meter = null): BuiltinFetchProvider
    {
        return new BuiltinFetchProvider($sites, $meter ?? new CostMeter(), 'builtin', new RobotsRules($sites, ['User-Agent' => BuiltinFetchProvider::USER_AGENT]));
    }

    public function test_a_page_is_read_with_its_own_user_agent_at_no_cost_robots_asked_first_once(): void
    {
        $sites = (new FakeSites())->page('https://shops.test/robots.txt', "User-agent: *\nDisallow: /private/\n", 200, ['Content-Type' => 'text/plain'])
            ->page(self::SHOP, FakeSites::html('Bakeries', 'Five bakeries'))->page('https://shops.test/bakeries/2', FakeSites::html('More', 'Two more'));
        $meter = new CostMeter();
        $f = $this->fetcher($sites, $meter);
        $this->assertStringContainsString('Five bakeries', $f->fetch(self::SHOP, ['js' => 1, 'premium_proxy' => 1]));
        $f->fetch('https://shops.test/bakeries/2');
        $this->assertSame(['https://shops.test/robots.txt', self::SHOP, 'https://shops.test/bakeries/2'], $sites->asked(), 'robots.txt once, first');
        $this->assertStringStartsWith('Mozilla/5.0 (compatible; ScourJet/', $sites->requests[1]['headers']['User-Agent']);
        $this->assertSame([0.0, 0, ['builtin' => ['credits' => 0, 'usd' => 0.0]]], [$meter->totalUsd(), $meter->total(), $meter->byInstance()], 'free');
    }

    public function test_robots_txt_is_kept_to_and_the_page_never_asked(): void
    {
        $sites = (new FakeSites())->page('https://shops.test/robots.txt', "User-agent: ScourJet\nDisallow: /bakeries\n\nUser-agent: *\nAllow: /\n", 200, ['Content-Type' => 'text/plain'])
            ->page(self::SHOP, FakeSites::html('Bakeries', 'Five bakeries'));
        $f = $this->fetcher($sites);
        try {
            $f->fetch(self::SHOP);
            $this->fail('robots.txt disallows it for ScourJet');
        } catch (FetchRefused $e) {
            $this->assertSame('robots.txt disallows ' . self::SHOP, $e->getMessage());
        }
        $this->assertSame(['https://shops.test/robots.txt'], $sites->asked());

        // A site whose robots.txt cannot be read (a 5xx) is not read for the rest of the pass.
        $down = (new FakeSites())->page('https://down.test/robots.txt', 'oops', 503)->page('https://down.test/a', FakeSites::html('A', 'a'));
        $prev = ini_set('error_log', '/dev/null');
        try {
            $this->expectException(FetchRefused::class);
            $this->fetcher($down)->fetch('https://down.test/a');
        } finally {
            ini_set('error_log', (string) $prev);
            $this->assertSame(['https://down.test/robots.txt'], $down->asked());
        }
    }

    public function test_a_redirect_is_admitted_like_the_page(): void
    {
        $sites = (new FakeSites())->page('https://shops.test/robots.txt', "User-agent: *\nDisallow: /private/\n", 200, ['Content-Type' => 'text/plain'])
            ->redirect('https://shops.test/old', '/bakeries')->page(self::SHOP, FakeSites::html('Bakeries', 'Five bakeries'))
            ->redirect('https://shops.test/sneaky', '/private/list');
        $f = $this->fetcher($sites);
        $this->assertStringContainsString('Five bakeries', $f->fetch('https://shops.test/old'));
        $this->expectExceptionMessage('robots.txt disallows https://shops.test/private/list');
        $f->fetch('https://shops.test/sneaky');
    }

    public function test_too_many_redirects_and_addresses_that_are_not_the_webs_are_refused(): void
    {
        $sites = new FakeSites();
        for ($i = 0; $i < 7; $i++) { $sites->redirect("https://loop.test/$i", '/' . ($i + 1)); }
        $f = $this->fetcher($sites);
        try {
            $f->fetch('https://loop.test/0');
            $this->fail('a redirect loop');
        } catch (FetchRefused $e) {
            $this->assertStringContainsString('redirects more than 5 times', $e->getMessage());
        }
        $this->expectException(FetchRefused::class);
        $f->fetch('file:///etc/passwd');
    }

    public function test_what_the_site_answered_reads_as_the_escalation_reads_it_and_a_failed_page_is_never_sent_twice(): void
    {
        $sites = (new FakeSites())->page(self::SHOP, 'Forbidden', 403);
        $f = $this->fetcher($sites);
        // The ladder a pass wraps every scrape in: its step ups send the same request again, which the fetcher answers itself.
        $ladder = new EscalatingScrapeProvider(new FallbackScrapeProvider([$f]), [['auto_proxy' => 1], ['premium_proxy' => 1]]);
        try {
            $ladder->fetch(self::SHOP);
            $this->fail('the site refused it');
        } catch (\RuntimeException $e) {
            $this->assertSame('the site answered 403: ' . self::SHOP, $e->getMessage());
            $this->assertSame('blocked', EscalatingScrapeProvider::siteAnswer($e->getMessage()));
        }
        $this->assertSame(['https://shops.test/robots.txt', self::SHOP], $sites->asked(), 'the page asked once, however many steps up');
    }

    public function test_a_page_with_no_text_without_a_browser_says_the_fetcher_runs_no_javascript(): void
    {
        $sites = (new FakeSites())->page('https://app.test/list', '<!doctype html><html><head><script src="/app.js"></script></head><body><div id="root"></div></body></html>');
        $this->expectException(\App\Lib\Harvester\Provider\NeedsJavaScript::class);
        $this->expectExceptionMessage('the built-in fetcher runs no JavaScript');
        $this->fetcher($sites)->fetch('https://app.test/list');
    }

    public function test_one_request_a_site_every_two_seconds_its_robots_txt_included(): void
    {
        $waits = [];
        $pacer = new HostPacer(BuiltinFetchProvider::MIN_INTERVAL, static function (float $s) use (&$waits): void { $waits[] = round($s, 1); });
        $sites = (new FakeSites())->page('https://a.test/1', FakeSites::html('1', 'one'))->page('https://a.test/2', FakeSites::html('2', 'two'))
            ->page('https://b.test/1', FakeSites::html('b', 'bee'));
        $paced = $pacer->pacing($sites);
        $f = new BuiltinFetchProvider($paced, new CostMeter(), 'builtin', new RobotsRules($paced));
        $f->fetch('https://a.test/1');
        $f->fetch('https://b.test/1');
        $this->assertSame([2.0, 2.0], array_map(static fn(float $w): float => min(2.0, $w), $waits), 'a.test robots.txt then its page; b.test robots.txt then its page');
        $this->assertCount(2, $waits, 'another site waits for nothing but its own');
    }

    public function test_its_transport_refuses_private_addresses_unless_the_install_allows_them(): void
    {
        $t = new PinnedFetchTransport();
        foreach (['http://127.0.0.1/', 'http://10.0.0.5/x', 'http://169.254.169.254/latest/meta-data/', 'http://localhost/', 'http://intranet/'] as $url) {
            try {
                $t->get($url);
                $this->fail("$url is not the public web");
            } catch (FetchRefused $e) {
                $this->assertStringContainsString('the built-in fetcher does not read this address', $e->getMessage(), $url);
            }
        }
        // A cloud metadata service stays refused even when private addresses are allowed.
        $this->expectException(FetchRefused::class);
        (new PinnedFetchTransport(allowPrivate: true))->get('http://169.254.169.254/latest/meta-data/');
    }

    public function test_its_transport_reads_a_page_on_this_machine_when_allowed_and_stops_at_its_byte_cap(): void
    {
        $dir = \App\Test\Support\TestDir::make('sj_builtin_');
        file_put_contents($dir . '/router.php', '<?php header("Content-Type: text/html"); echo str_repeat("a", 5000), "<p>bakeries</p>";');
        $server = new \App\Test\Support\TestServer(dirname(__DIR__, 2), $dir . '/server.log', ['PATH' => (string) getenv('PATH')], $dir . '/router.php');
        try {
            $r = (new PinnedFetchTransport(allowPrivate: true))->get($server->url('/list'), ['User-Agent' => BuiltinFetchProvider::USER_AGENT]);
            $this->assertSame(200, $r->status);
            $this->assertStringEndsWith('<p>bakeries</p>', $r->body);
            $cut = (new PinnedFetchTransport(5, 5, 1000, true))->get($server->url('/list'));
            $this->assertSame(1000, strlen($cut->body), 'the page is what was read by the cap');
        } finally {
            $server->stop();
            \App\Test\Support\TestDir::remove($dir, 'sj_builtin_');
        }
    }

    public function test_a_post_is_never_sent(): void
    {
        $this->expectException(FetchRefused::class);
        (new PinnedFetchTransport())->post('https://shops.test/form');
    }
}
