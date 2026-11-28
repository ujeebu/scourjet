<?php
namespace Test\Reveal;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{ArrayHttpTransport, HttpResponse};
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Reveal\{ActionsRevealDriver, AwaitFallbackRevealDriver, CustomJsAwaitRevealDriver, CustomJsRevealDriver, CustomJsScrollRevealDriver, RevealDriver, RevealDrivers, RevealOptions, RevealRecipe, RevealResult, RevealScript, RevealVocabulary};
use App\Test\Support\FakeScriptedScrape;
use App\Lib\Harvester\HarvesterConfig;
use PHPUnit\Framework\TestCase;

/**
 * Every reveal driver answers the engine the same way, over a fake scrape: the page as revealed,
 * what was clicked or skipped, the captured responses, the credits, the flags.
 */
final class RevealDriverContractTest extends TestCase
{
    private const PHONE = '+33 1 00 00 00 42';

    /** The page the custom_js reveal answers with: its results in #sj-reveal. */
    private static function scriptPage(): string
    {
        $results = ['v' => 1, 'state' => 'done', 'clicks' => 2, 'ms' => 900,
            'log' => [['label' => 'View phone', 'path' => 'div.card > button.tel', 'kind' => 'contact', 'phrase' => 'view phone', 'decision' => 'clicked', 'changed' => true],
                ['label' => 'Se connecter', 'path' => 'header > button', 'kind' => 'contact', 'decision' => 'skipped', 'reason' => 'denied']],
            'captured' => [['url' => 'https://x.test/api/contact/42', 'status' => 200, 'json' => ['phone' => self::PHONE]]],
            'flags' => ['barrier' => null, 'possible_premium_relay' => true]];
        return '<html data-sj-reveal="done"><body><p class="num">' . self::PHONE . '</p><script type="application/json" id="sj-reveal" data-state="done">'
            . str_replace('<', '<', (string) json_encode($results)) . '</script></body></html>';
    }

    /** The JSON wrapper the page-actions reveal answers with (the proposal's response, with the page). */
    private static function actionsAnswer(): string
    {
        return (string) json_encode(['status' => 'ok', 'html' => '<html><body><p class="num">' . self::PHONE . '</p></body></html>',
            'actions' => [['index' => 0, 'status' => 'ok', 'selector' => 'div.card > button.tel', 'label' => 'View phone']],
            'reveal' => ['possible_premium_relay' => true, 'controls' => [['selector' => 'header > button', 'label' => 'Se connecter', 'decision' => 'skipped', 'reason' => 'denied'],
                ['selector' => 'a.premium', 'label' => 'Numéro surtaxé', 'decision' => 'skipped', 'reason' => 'priced_contact']]],
            'network' => [['url' => 'https://x.test/api/contact/42?sig=s', 'status' => 200, 'json' => ['phone' => self::PHONE, 'token' => 't']],
                ['url' => 'https://tracker.other.test/collect', 'status' => 200, 'json' => ['phone' => 'not ours']]],
            'usage' => ['browser_seconds' => 7.2, 'action_credits' => 2]]);
    }

    /** @return iterable<string, array{0: callable(): array{0: RevealDriver, 1: FakeScriptedScrape}}> */
    public static function drivers(): iterable
    {
        yield 'default (custom_js_await with its fallback)' => [static function (): array {
            $s = new FakeScriptedScrape(static fn(): string => self::scriptPage());
            return [RevealDrivers::for($s, RevealVocabulary::installed()), $s];
        }];
        yield 'custom_js_scroll' => [static function (): array {
            $s = new FakeScriptedScrape(static fn(): string => self::scriptPage());
            return [new CustomJsScrollRevealDriver($s, RevealVocabulary::installed()), $s];
        }];
        yield 'custom_js_await' => [static function (): array {
            $s = new FakeScriptedScrape(static fn(): string => self::scriptPage());
            return [new CustomJsAwaitRevealDriver($s, RevealVocabulary::installed()), $s];
        }];
        yield 'custom_js' => [static function (): array {
            $s = new FakeScriptedScrape(static fn(): string => self::scriptPage());
            return [new CustomJsRevealDriver($s, RevealVocabulary::installed()), $s];
        }];
        yield 'actions' => [static function (): array {
            $s = new FakeScriptedScrape(static fn(): string => self::actionsAnswer(), 7, ActionsRevealDriver::FIELDS);
            return [new ActionsRevealDriver($s, RevealVocabulary::installed()), $s];
        }];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('drivers')]
    public function test_a_driver_answers_with_the_page_the_log_the_captures_and_the_cost(callable $make): void
    {
        [$driver, $scrape] = $make();
        $recipe = RevealRecipe::fromArray(['click' => [['selector' => 'div.card > button.tel', 'text_pattern' => 'view phone']], 'capture_glob' => '/api/contact/*'], RevealVocabulary::installed());
        $r = $driver->reveal('https://x.test/p/42', $recipe, new RevealOptions(['contact'], ['auto_proxy' => 1]));

        $this->assertInstanceOf(RevealResult::class, $r);
        $this->assertSame($driver->name(), $r->driver);
        $this->assertStringContainsString(self::PHONE, $r->html);
        $this->assertSame(1, $r->clicked());
        $this->assertSame(1, $r->changed());
        $this->assertSame([['selector' => 'div.card > button.tel', 'text_pattern' => 'view phone']], $r->clickedControls(), 'both drivers learn the same');
        $skipped = array_values(array_filter($r->log, static fn(array $e): bool => $e['decision'] === 'skipped'));
        $this->assertSame('denied', $skipped[0]['reason']);
        $this->assertSame(self::PHONE, $r->captured[0]['json']['phone']);
        $this->assertCount(1, $r->captured, 'a response from another origin is dropped');
        $this->assertSame('https://x.test/api/contact/42', $r->captured[0]['url']);
        $this->assertSame(7, $r->credits);
        $this->assertTrue($r->possiblePremiumRelay);
        $this->assertNull($r->barrier);
        $this->assertTrue($r->complete);
        $this->assertCount(1, $scrape->calls);
        $this->assertSame('https://x.test/p/42', $scrape->calls[0]['url']);
        $this->assertSame(1, $scrape->calls[0]['params']['auto_proxy'], "the host's access settings go with the call");
        $this->assertSame(1, $scrape->calls[0]['params']['js']);
    }

    public function test_the_custom_js_call_carries_the_script_and_waits_for_its_done_marker(): void
    {
        $s = new FakeScriptedScrape(static fn(): string => self::scriptPage());
        (new CustomJsRevealDriver($s, RevealVocabulary::installed()))->reveal('https://x.test/p/1', null, new RevealOptions(['contact', 'expand']));
        $p = $s->calls[0]['params'];

        $script = base64_decode($p['custom_js'], true);
        preg_match('/^#sj-reveal-([a-f0-9]+)\[/', $p['wait_for'], $m);
        $this->assertSame(RevealScript::build(RevealRecipe::auto(['contact', 'expand']), RevealVocabulary::installed(), [], null, $m[1]), $script);
        $this->assertMatchesRegularExpression('/^#sj-reveal-[a-f0-9]{16}\[data-state="done"\]$/', $p['wait_for'], 'the run\'s own marker');
        $this->assertSame(30, $p['wait_for_timeout'], 'the whole phase (20 s) and a margin');
        $this->assertSame('html', $p['response_type']);
    }

    public function test_the_scroll_call_carries_the_script_and_lets_a_scroll_wait_run_after_it(): void
    {
        $s = new FakeScriptedScrape(static fn(): string => self::scriptPage());
        $r = (new CustomJsScrollRevealDriver($s, RevealVocabulary::installed()))->reveal('https://x.test/p/1', null, new RevealOptions(['contact', 'expand'], ['auto_proxy' => 1]));
        $p = $s->calls[0]['params'];

        $script = (string) base64_decode($p['custom_js'], true);
        $this->assertSame(1, preg_match('/"nonce":"([a-f0-9]{16})"/', $script, $m), 'the run\'s own nonce rides in the script');
        $this->assertSame($m[1], $r->nonce);
        $this->assertSame(RevealScript::build(RevealRecipe::auto(['contact', 'expand']), RevealVocabulary::installed(), [], null, $m[1]), $script);
        $this->assertArrayNotHasKey('wait_for', $p, 'the API evaluates wait_for before custom_js runs: it never sees the done marker');
        $this->assertArrayNotHasKey('wait_for_timeout', $p);
        $this->assertSame(1, $p['scroll_down']);
        $this->assertSame(20000 + CustomJsScrollRevealDriver::MARGIN_MS, $p['scroll_wait'], 'the script\'s whole phase and a margin, after it runs');
        $this->assertSame('() => { var m = document.getElementById("sj-reveal-' . $m[1] . '"); return !!m && m.getAttribute("data-state") !== "done"; }',
            base64_decode($p['scroll_callback'], true), 'the scroll goes on only while this reveal runs: done or gone, it stops (no second wait)');
        $this->assertSame(1, $p['js']);
        $this->assertSame('html', $p['response_type']);
        $this->assertSame(1, $p['auto_proxy']);
        $this->assertGreaterThanOrEqual(90, $p['timeout']);
        $this->assertLessThan(\App\Lib\Harvester\Http\TransportFactory::REVEAL_TIMEOUT, $p['timeout'], 'the API answers before the client gives up');
        $this->assertTrue($r->complete);
        $this->assertFalse($r->left);
    }

    public function test_the_scroll_wait_is_capped_and_the_scripts_phase_shortened_to_end_inside_it(): void
    {
        $s = new FakeScriptedScrape(static fn(): string => self::scriptPage());
        $d = new CustomJsScrollRevealDriver($s, RevealVocabulary::installed());
        $d->reveal('https://x.test/p/1', null, new RevealOptions(['contact'], [], ['total_ms' => 120000, 'per_click_ms' => 4000]));
        $p = $s->calls[0]['params'];
        $config = self::configOf((string) base64_decode($p['custom_js'], true));

        $this->assertSame(CustomJsScrollRevealDriver::SCROLL_WAIT_MAX_MS, $p['scroll_wait']);
        $this->assertSame(CustomJsScrollRevealDriver::SCROLL_WAIT_MAX_MS - CustomJsScrollRevealDriver::MARGIN_MS, $config['limits']['total_ms'],
            'the script ends its clicks inside the one wait the scrape gives it');
        $this->assertSame(4000, $config['limits']['per_click_ms'], 'the other limits are the options\'');

        $short = new FakeScriptedScrape(static fn(): string => self::scriptPage());
        (new CustomJsScrollRevealDriver($short, RevealVocabulary::installed()))->reveal('https://x.test/p/1', null, new RevealOptions(['contact'], [], ['total_ms' => 6000]));
        $this->assertSame(6000 + CustomJsScrollRevealDriver::MARGIN_MS, $short->calls[0]['params']['scroll_wait'], 'a shorter phase waits less');
        $this->assertSame(6000, self::configOf((string) base64_decode($short->calls[0]['params']['custom_js'], true))['limits']['total_ms']);
    }

    public function test_a_scroll_reveal_reads_the_scripts_marker_done_not_done_or_gone(): void
    {
        $running = new FakeScriptedScrape(static fn(): string => str_replace('"state":"done"', '"state":"running"', self::scriptPage()));
        $r = (new CustomJsScrollRevealDriver($running, RevealVocabulary::installed()))->reveal('https://x.test/p/1', null, new RevealOptions());
        $this->assertFalse($r->complete, 'the wait ended before the script did: read, but not complete');
        $this->assertFalse($r->left);
        $this->assertSame(1, $r->changed());

        $gone = new FakeScriptedScrape(static fn(): string => '<html><body>another page</body></html>');
        $r = (new CustomJsScrollRevealDriver($gone, RevealVocabulary::installed()))->reveal('https://x.test/p/1', null, new RevealOptions());
        $this->assertTrue($r->left, 'no marker of this reveal: a click left the page');
        $this->assertFalse($r->complete);

        $forged = new FakeScriptedScrape(static fn(): string => str_replace('id="sj-reveal"', 'id="sj-reveal-0000000000000000"', self::scriptPage()));
        $this->assertTrue((new CustomJsScrollRevealDriver($forged, RevealVocabulary::installed()))->reveal('https://x.test/p/1', null, new RevealOptions())->left,
            'a marker with another nonce is the page\'s own, never read');
    }

    public function test_the_await_call_sends_the_script_awaited_and_neither_waits_nor_scrolls(): void
    {
        $s = new FakeScriptedScrape(static fn(): string => self::scriptPage());
        $r = (new CustomJsAwaitRevealDriver($s, RevealVocabulary::installed()))->reveal('https://x.test/p/1', null,
            new RevealOptions(['contact'], ['auto_proxy' => 1], ['total_ms' => 15000]));
        $p = $s->calls[0]['params'];

        $script = (string) base64_decode($p['custom_js'], true);
        $this->assertStringStartsWith('await ', $script, 'the API runs custom_js as an async function\'s body: a top-level await is waited for');
        $this->assertSame('await ' . RevealScript::build(RevealRecipe::auto(['contact']), RevealVocabulary::installed(), ['total_ms' => 15000], null, (string) $r->nonce), $script);
        foreach (['wait_for', 'wait_for_timeout', 'scroll_down', 'scroll_wait', 'scroll_callback'] as $k) {
            $this->assertArrayNotHasKey($k, $p, "$k: the page comes back once the script is done");
        }
        $this->assertSame([1, 'html', 1], [$p['js'], $p['response_type'], $p['auto_proxy']]);
        $this->assertGreaterThanOrEqual(90, $p['timeout']);
        $this->assertLessThan(\App\Lib\Harvester\Http\TransportFactory::REVEAL_TIMEOUT, $p['timeout'], 'the API answers before the client gives up');
        $this->assertTrue($r->complete);
    }

    /** The JSON value an assembled reveal script carries. @return array<string,mixed> */
    private static function configOf(string $script): array
    {
        [$before, $after] = explode(RevealScript::MARKER, (string) file_get_contents(RevealScript::path()));
        return json_decode(substr($script, strlen($before), strlen($script) - strlen($before) - strlen($after)), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_a_page_without_the_scripts_results_is_still_the_page(): void
    {
        $s = new FakeScriptedScrape(static fn(): string => '<html><body>left early</body></html>');
        $r = (new CustomJsRevealDriver($s, RevealVocabulary::installed()))->reveal('https://x.test/p/1', null, new RevealOptions());

        $this->assertFalse($r->complete);
        $this->assertSame([], $r->log);
        $this->assertSame('<html><body>left early</body></html>', $r->html);
    }

    public function test_the_actions_call_maps_the_recipe_and_carries_the_deny_list_limits_and_capture_caps(): void
    {
        $s = new FakeScriptedScrape(static fn(): string => self::actionsAnswer(), 7, ActionsRevealDriver::FIELDS);
        $v = RevealVocabulary::installed();
        $d = new ActionsRevealDriver($s, $v);

        $p = $d->params(RevealRecipe::fromArray(['click' => [['selector' => 'button#tel', 'role' => 'button'], ['text_pattern' => 'get the number']],
            'wait_for' => '.num', 'capture_glob' => '/api/*'], $v), new RevealOptions());
        $this->assertSame([['type' => 'click', 'selector' => 'button#tel', 'role' => 'button'], ['type' => 'wait_for', 'selector' => '.num'],
            ['type' => 'click', 'text' => 'get the number', 'text_match' => 'folded_words'], ['type' => 'wait_for', 'selector' => '.num']], $p['actions'],
            'a text pattern means what it means to the script: folded whole words');
        $this->assertSame(['url_glob' => '/api/*', 'max_responses' => 10, 'max_bytes' => 65536, 'same_origin' => true], $p['capture_network']);
        $this->assertSame(0, $p['reveal']['max_clicks'], 'a recipe naming its clicks adds no auto clicks');
        $this->assertSame($v->deny, $p['reveal']['deny']);
        $this->assertSame(['per_action_ms' => 5000, 'total_ms' => 20000], $p['reveal']['limits']);
        $this->assertSame(1, $p['json']);

        $auto = $d->params(null, new RevealOptions(['contact', 'load_more']));
        $this->assertSame(['contact', 'load_more'], $auto['reveal']['kinds']);
        $this->assertSame(8, $auto['reveal']['max_clicks']);
        $this->assertArrayNotHasKey('actions', $auto);
        $this->assertSame('*', $auto['capture_network']['url_glob']);
    }

    public function test_the_actions_drivers_barrier_codes_are_the_scripts(): void
    {
        foreach (['CAPTCHA' => 'captcha', 'LOGIN_WALL' => 'login', 'PAYWALL' => 'barrier_text', 'POLICY_BLOCKED' => 'barrier_text'] as $code => $barrier) {
            $s = new FakeScriptedScrape(static fn(): string => (string) json_encode(['status' => 'partial', 'html' => '<html></html>',
                'actions' => [['index' => 0, 'status' => 'blocked', 'code' => $code]]]), 7, ActionsRevealDriver::FIELDS);
            $r = (new ActionsRevealDriver($s, RevealVocabulary::installed()))->reveal('https://x.test/p', null, new RevealOptions());
            $this->assertSame($barrier, $r->barrier, $code);
            $this->assertContains($r->barrier, RevealResult::BARRIERS);
        }
    }

    public function test_the_driver_is_the_configured_one_and_page_actions_only_when_asked_for(): void
    {
        $v = RevealVocabulary::installed();
        $today = new FakeScriptedScrape(static fn(): string => '');
        $offered = new FakeScriptedScrape(static fn(): string => '', 7, ActionsRevealDriver::FIELDS);
        $this->assertInstanceOf(AwaitFallbackRevealDriver::class, RevealDrivers::for($offered, $v), 'the awaiting driver (its scroll fallback) by default, even where actions are offered');
        $this->assertInstanceOf(AwaitFallbackRevealDriver::class, RevealDrivers::for($offered, $v, 'custom_js_await'));
        $this->assertInstanceOf(CustomJsScrollRevealDriver::class, RevealDrivers::for($offered, $v, 'custom_js_scroll'), 'still selectable');
        $this->assertInstanceOf(CustomJsRevealDriver::class, RevealDrivers::for($offered, $v, 'custom_js'), 'still selectable');
        $this->assertSame('custom_js_scroll', HarvesterConfig::fromArray(['reveal' => ['driver' => 'custom_js_scroll']])->revealDriver());
        $this->assertInstanceOf(ActionsRevealDriver::class, RevealDrivers::for($today, $v, 'actions'), 'by explicit config only');
        $this->assertInstanceOf(ActionsRevealDriver::class, RevealDrivers::for($offered, $v, 'auto'));
        $this->assertInstanceOf(AwaitFallbackRevealDriver::class, RevealDrivers::for($today, $v, 'auto'));
        foreach (RevealDrivers::MODES as $mode) {
            $this->assertSame(RevealDrivers::for($today, $v, $mode)->name(), RevealDrivers::nameOf($mode), "the name a $mode reveal is saved under, without an API");
        }
        $this->assertSame('custom_js_await', HarvesterConfig::defaults()->revealDriver());
        $this->assertSame('custom_js_await', HarvesterConfig::fromFile(dirname(__DIR__, 2) . '/app/Config/harvester.yml')->revealDriver());
        $this->assertSame('actions', HarvesterConfig::fromArray(['reveal' => ['driver' => 'actions']])->revealDriver());
        $this->assertSame('custom_js', HarvesterConfig::fromArray(['reveal' => ['driver' => 'custom_js']])->revealDriver());
        $this->assertSame('custom_js_await', HarvesterConfig::fromArray(['reveal' => ['driver' => 'bogus']])->revealDriver());

        // The synced description of today's API lists custom_js and the scroll fields, not page actions.
        $provider = new UjeebuProvider(new ArrayHttpTransport(), new CostMeter(), 'q', 'http://gw.test', 'ApiKey', 'K', 1.0,
            UjeebuKnowledge::fromDir(dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu'));
        $this->assertInstanceOf(AwaitFallbackRevealDriver::class, RevealDrivers::for($provider, $v, 'auto'));
        $this->assertTrue($provider->accepts(CustomJsScrollRevealDriver::FIELDS));
    }

    public function test_the_provider_posts_the_reveal_as_a_json_body_and_meters_it(): void
    {
        // The API answers with the page the script left: its marker carries the nonce it was sent.
        $http = new class(self::scriptPage()) extends ArrayHttpTransport {
            public function __construct(private string $page) {}
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse
            {
                $this->requested[] = $url;
                $this->postedBodies[] = $body;
                $js = (string) base64_decode((string) (json_decode($body, true)['custom_js'] ?? ''));
                $nonce = preg_match('/"nonce":"([a-f0-9]+)"/', $js, $m) ? $m[1] : '';
                return new HttpResponse(200, str_replace('id="sj-reveal"', 'id="sj-reveal-' . $nonce . '"', $this->page), ['Ujb-credits' => '10']);
            }
        };
        $meter = new CostMeter();
        $provider = new UjeebuProvider($http, $meter, 'q', 'http://gw.test', 'ApiKey', 'K', 1.0,
            UjeebuKnowledge::fromDir(dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu'));
        $r = (new CustomJsRevealDriver($provider, RevealVocabulary::installed()))->reveal('https://x.test/p/42', null, new RevealOptions(['contact'], ['auto_proxy' => 1]));

        $this->assertSame(['http://gw.test/scrape'], $http->requested, 'POST, nothing in the query string');
        $body = json_decode($http->postedBodies[0], true);
        $this->assertSame('https://x.test/p/42', $body['url']);
        $this->assertSame(1, $body['js']);
        $this->assertSame(1, $body['auto_proxy']);
        $this->assertNotEmpty(base64_decode($body['custom_js'], true));
        $this->assertSame(10, $r->credits);
        $this->assertEqualsWithDelta(10.0, $meter->total(), 0.001);
        $this->assertSame(1, $r->changed());
    }

    public function test_the_provider_sends_the_scroll_fields_of_a_scroll_reveal(): void
    {
        $http = new class(self::scriptPage()) extends ArrayHttpTransport {
            public function __construct(private string $page) {}
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse
            {
                $this->postedBodies[] = $body;
                $js = (string) base64_decode((string) (json_decode($body, true)['custom_js'] ?? ''));
                $nonce = preg_match('/"nonce":"([a-f0-9]+)"/', $js, $m) ? $m[1] : '';
                return new HttpResponse(200, str_replace('id="sj-reveal"', 'id="sj-reveal-' . $nonce . '"', $this->page), ['Ujb-credits' => '5']);
            }
        };
        $provider = new UjeebuProvider($http, new CostMeter(), 'q', 'http://gw.test', 'ApiKey', 'K', 1.0,
            UjeebuKnowledge::fromDir(dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu'));
        $r = (new CustomJsScrollRevealDriver($provider, RevealVocabulary::installed()))->reveal('https://x.test/p/42', null, new RevealOptions());

        $body = json_decode($http->postedBodies[0], true);
        $this->assertSame([1, 20000 + CustomJsScrollRevealDriver::MARGIN_MS], [$body['scroll_down'], $body['scroll_wait']], 'the API takes both: none dropped');
        $this->assertArrayNotHasKey('wait_for', $body);
        $this->assertTrue($r->complete);
        $this->assertSame(5, $r->credits);
    }

    public function test_a_reveal_post_gets_a_longer_timeout_than_a_plain_scrape(): void
    {
        $t = new \App\Lib\Harvester\Http\CurlHttpTransport(45, 12, ['/serp' => 120], ['/scrape' => 100]);
        $timeout = new \ReflectionMethod($t, 'timeoutFor');
        $this->assertSame(45, $timeout->invoke($t, 'https://api.test/scrape?url=x'));
        $this->assertSame(100, $timeout->invoke($t, 'https://api.test/scrape', true));
        $this->assertSame(120, $timeout->invoke($t, 'https://api.test/serp/resolve', true));
    }
}
