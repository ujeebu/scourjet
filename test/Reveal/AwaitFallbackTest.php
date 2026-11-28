<?php
namespace Test\Reveal;

use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Reveal\{AwaitFallbackRevealDriver, CustomJsAwaitRevealDriver, CustomJsScrollRevealDriver, RevealDrivers, RevealOptions, RevealVocabulary};
use App\Test\Support\FakeScriptedScrape;
use PHPUnit\Framework\TestCase;

/**
 * The default driver awaits the reveal script; a page that comes back as itself without the
 * script having run (no marker of the reveal at all, the same page, its own content there) is
 * revealed again once with the scroll wait, and the host is remembered as one where await does
 * not work (30 days). A page a click left is never retried.
 */
final class AwaitFallbackTest extends TestCase
{
    private const PHONE = '+33 1 00 00 00 42';

    /** The page as the site serves it: its canonical address and its own text. */
    private static function plainPage(string $path = '/p/1'): string
    {
        return '<html><head><title>Dr Example</title><link rel="canonical" href="https://www.x.test' . $path . '"></head><body><h1>Dr Example, dentist</h1>'
            . '<p>' . str_repeat('A practice in the centre of town, open six days a week, with two chairs and a quiet waiting room. ', 4) . '</p>'
            . '<button class="tel">View phone</button></body></html>';
    }

    /** The page after the script ran: the number shown, the results in its marker. */
    private static function revealedPage(): string
    {
        $results = ['v' => 1, 'state' => 'done', 'clicks' => 1, 'ms' => 700, 'log' => [['label' => 'View phone', 'path' => 'button.tel', 'kind' => 'contact',
            'phrase' => 'view phone', 'decision' => 'clicked', 'changed' => true]], 'captured' => [], 'flags' => ['barrier' => null, 'possible_premium_relay' => false]];
        return str_replace('</body>', '<p class="num">' . self::PHONE . '</p><script type="application/json" id="sj-reveal" data-state="done">'
            . json_encode($results) . '</script></body>', self::plainPage());
    }

    private static function awaited(array $params): bool
    {
        return str_starts_with((string) base64_decode((string) ($params['custom_js'] ?? ''), true), 'await ');
    }

    /** A fake API that awaits (or not, $awaits false: the awaited script never runs). */
    private static function api(bool $awaits, ?string $notAwaitedPage = null): FakeScriptedScrape
    {
        return new FakeScriptedScrape(static fn(string $url, array $params): string =>
            self::awaited($params) && !$awaits ? ($notAwaitedPage ?? self::plainPage((string) parse_url($url, PHP_URL_PATH))) : self::revealedPage(), 5);
    }

    private static function driver(FakeScriptedScrape $api, ?HostKnowledge $hosts): AwaitFallbackRevealDriver
    {
        $v = RevealVocabulary::installed();
        return new AwaitFallbackRevealDriver(new CustomJsAwaitRevealDriver($api, $v), new CustomJsScrollRevealDriver($api, $v), $hosts);
    }

    public function test_an_awaited_reveal_that_ran_is_kept_and_nothing_is_retried(): void
    {
        $api = self::api(true);
        $hosts = new HostKnowledge(null);
        $r = self::driver($api, $hosts)->reveal('https://www.x.test/p/1', null, new RevealOptions());

        $this->assertCount(1, $api->calls);
        $this->assertTrue(self::awaited($api->calls[0]['params']));
        $this->assertSame('custom_js_await', $r->driver);
        $this->assertTrue($r->complete);
        $this->assertSame(5, $r->credits);
        $this->assertFalse($hosts->revealAwaitFailed('x.test', Frontier::DROP_TTL));
    }

    public function test_a_page_back_as_itself_without_the_script_is_revealed_again_with_the_scroll_wait_and_the_host_remembered(): void
    {
        $api = self::api(false);
        $hosts = new HostKnowledge(null);
        $driver = self::driver($api, $hosts);
        $r = $driver->reveal('https://www.x.test/p/1', null, new RevealOptions());

        $this->assertCount(2, $api->calls, 'retried once');
        $this->assertTrue(self::awaited($api->calls[0]['params']));
        $this->assertFalse(self::awaited($api->calls[1]['params']));
        $this->assertSame(1, $api->calls[1]['params']['scroll_down']);
        $this->assertSame('custom_js_scroll', $r->driver, 'the result says how the page was revealed');
        $this->assertTrue($r->complete);
        $this->assertFalse($r->left);
        $this->assertStringContainsString(self::PHONE, $r->html);
        $this->assertSame(10, $r->credits, 'both calls are counted');
        $this->assertTrue($hosts->revealAwaitFailed('www.x.test', Frontier::DROP_TTL), 'kept per host');

        $driver->reveal('https://www.x.test/p/2', null, new RevealOptions());
        $this->assertCount(3, $api->calls, 'the host\'s next page: one call');
        $this->assertFalse(self::awaited($api->calls[2]['params']), 'with the scroll wait at once');

        $next = self::api(false);
        self::driver($next, $hosts)->reveal('https://x.test/p/3', null, new RevealOptions());
        $this->assertCount(1, $next->calls, 'a later pass reads what was kept');
        $this->assertFalse(self::awaited($next->calls[0]['params']));

        $other = self::api(true);
        self::driver($other, $hosts)->reveal('https://other.test/p/1', null, new RevealOptions());
        $this->assertTrue(self::awaited($other->calls[0]['params']), 'another host is awaited still');
    }

    public function test_without_host_knowledge_the_pass_still_remembers_the_host(): void
    {
        $api = self::api(false);
        $driver = self::driver($api, null);
        $driver->reveal('https://www.x.test/p/1', null, new RevealOptions());
        $driver->reveal('https://www.x.test/p/2', null, new RevealOptions());

        $this->assertCount(3, $api->calls);
        $this->assertFalse(self::awaited($api->calls[2]['params']));
    }

    public function test_a_page_a_click_left_is_not_retried(): void
    {
        $login = '<html><head><title>Sign in</title><link rel="canonical" href="https://www.x.test/login"></head><body>'
            . str_repeat('Sign in to your account to see the practitioner\'s details. ', 6) . '</body></html>';
        $api = self::api(false, $login);
        $hosts = new HostKnowledge(null);
        $r = self::driver($api, $hosts)->reveal('https://www.x.test/p/1', null, new RevealOptions());

        $this->assertCount(1, $api->calls);
        $this->assertTrue($r->left, 'not the row\'s page: never read');
        $this->assertSame('custom_js_await', $r->driver);
        $this->assertFalse($hosts->revealAwaitFailed('x.test', Frontier::DROP_TTL));
    }

    public function test_a_page_without_its_own_content_is_not_retried(): void
    {
        $api = self::api(false, '<html><head><link rel="canonical" href="https://www.x.test/p/1"></head><body>Error</body></html>');
        $r = self::driver($api, new HostKnowledge(null))->reveal('https://www.x.test/p/1', null, new RevealOptions());

        $this->assertCount(1, $api->calls);
        $this->assertTrue($r->left);
    }

    public function test_the_same_page_is_known_by_its_canonical_address_or_its_own_path(): void
    {
        $text = '<body><h1>Dr Example</h1><p>' . str_repeat('Open six days a week in the centre of town. ', 6) . '</p>';
        $this->assertTrue(AwaitFallbackRevealDriver::samePage('https://x.test/doctor/dr-a-12?ref=list', '<html><head><link rel="canonical" href="https://www.x.test/doctor/dr-a-12/"></head>' . $text . '</body></html>'),
            'www, a trailing slash and the query aside');
        $this->assertTrue(AwaitFallbackRevealDriver::samePage('https://x.test/doctor/dr-a-12', '<html><head><meta property="og:url" content="https://x.test/doctor/dr-a-12"></head>' . $text . '</body></html>'));
        $this->assertFalse(AwaitFallbackRevealDriver::samePage('https://x.test/doctor/dr-a-12', '<html><head><link rel="canonical" href="https://x.test/booking/12"></head>' . $text . '</body></html>'));
        $this->assertTrue(AwaitFallbackRevealDriver::samePage('https://x.test/doctor/dr-a-12', '<html>' . $text . '<a href="/doctor/dr-a-12?lang=fr">FR</a></body></html>'),
            'no address declared: the page links its own path');
        $this->assertFalse(AwaitFallbackRevealDriver::samePage('https://x.test/doctor/dr-a-12', '<html>' . $text . '</body></html>'));
        $this->assertTrue(AwaitFallbackRevealDriver::samePage('https://x.test/طبيب/dr-a-12', '<html><head><link rel="canonical" href="https://x.test/%D8%B7%D8%A8%D9%8A%D8%A8/dr-a-12"></head>' . $text . '</body></html>'),
            'a path written encoded or not');
    }

    public function test_the_fact_lasts_thirty_days_and_is_a_fetch_fact(): void
    {
        $hosts = new HostKnowledge(null);
        $hosts->noteRevealAwaitFailed('www.x.test', 1_000_000);
        $this->assertTrue($hosts->revealAwaitFailed('x.test', Frontier::DROP_TTL, 1_000_000 + 29 * 86400));
        $this->assertFalse($hosts->revealAwaitFailed('x.test', Frontier::DROP_TTL, 1_000_000 + 31 * 86400));
        $this->assertContains('reveal_await_failed_at', HostKnowledge::FETCH_FACTS, 'no customer content: kept with the install\'s fetch facts when hosted');
    }

    public function test_the_default_driver_is_the_awaiting_one_with_its_fallback(): void
    {
        $v = RevealVocabulary::installed();
        $api = self::api(true);
        foreach ([RevealDrivers::for($api, $v), RevealDrivers::for($api, $v, 'custom_js_await', new HostKnowledge(null)), RevealDrivers::for($api, $v, 'auto')] as $d) {
            $this->assertInstanceOf(AwaitFallbackRevealDriver::class, $d);
            $this->assertSame('custom_js_await', $d->name());
        }
        $this->assertSame('custom_js_await', RevealDrivers::DEFAULT);
        $this->assertSame('custom_js_await', RevealDrivers::nameOf('auto'));
    }
}
