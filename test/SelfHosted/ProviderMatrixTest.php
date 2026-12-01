<?php
namespace App\Test\SelfHosted;

use App\Lib\Settings\Routing;
use App\Test\Support\TestDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A search on a self-hosted install, end to end, on each configuration the release gate names (SelfHostedSearch::
 * configurations: recommended, independent, URL only, mixed roles, and more): the install set up with its connections and
 * roles, the request planned (the setup, the source plan) and a pass run, every AI call answered by the stand-in of its
 * connection's API in its own wire format (FakeAi: recorded-shape answers from fixtures/answers.json), every page and search
 * by the providers' stand-ins and a made-up site (FakeWeb). Free: nothing leaves the machine.
 *
 * Each finds the listing's three bakeries with the phone and website its page shows; asks the planner's connection for the
 * plan and the reader's for the pages, each with its own model; searches and reads only through its roles' connections;
 * prices its AI from the price table or the connection's own rates, and leaves unknown rates unknown (tokens counted, no
 * dollars); the built-in fetcher keeps to robots.txt; with no web search the plan reads the page the request names.
 */
final class ProviderMatrixTest extends TestCase
{
    private const PHONES = ['+44 20 7946 0101', '+44 20 7946 0102', '+44 20 7946 0103'];
    private const PREFIX = 'sj_provider_matrix_';

    private static ?FakeAi $ai = null;
    private static string $aiDir = '';
    private string $dir = '';
    private string|false $loggedTo = false;

    public static function setUpBeforeClass(): void
    {
        self::$aiDir = TestDir::make(self::PREFIX . 'ai_');
        self::$ai = new FakeAi(self::$aiDir, (array) json_decode((string) file_get_contents(__DIR__ . '/fixtures/answers.json'), true));
    }

    public static function tearDownAfterClass(): void
    {
        self::$ai?->stop();
        self::$ai = null;
        TestDir::remove(self::$aiDir, self::PREFIX . 'ai_');
    }

    protected function setUp(): void
    {
        $this->loggedTo = ini_set('error_log', '/dev/null');
        $this->dir = TestDir::make(self::PREFIX);
        self::$ai?->forget();
    }

    protected function tearDown(): void
    {
        SelfHostedSearch::tearDown();
        TestDir::remove($this->dir, self::PREFIX);
        ini_set('error_log', (string) $this->loggedTo);
    }

    /** @return array<string, array{0: string}> */
    public static function configurations(): array
    {
        $names = ['recommended: Ujeebu and Anthropic', 'independent: Serper, the built-in fetcher, OpenAI',
            'independent: Serper, the built-in fetcher, a local endpoint', 'URL only: the built-in fetcher and a local endpoint, no key at all',
            'mixed: Serper then Ujeebu, the fetcher then Ujeebu, Anthropic plans, a gateway reads', 'Ujeebu with OpenAI', 'Ujeebu with a local endpoint',
            'Serper, the built-in fetcher, Anthropic', 'ScrapingBee for search and pages, Anthropic', 'SerpApi, ZenRows, OpenAI', 'Serper, Zyte API, Anthropic',
            'Serper, ScraperAPI, Anthropic', 'Firecrawl for search and pages, Anthropic', 'Bright Data for search and pages, Anthropic'];
        return array_combine($names, array_map(static fn(string $n): array => [$n], $names));
    }

    /** The path a connection's chat calls reach at the stand-in. */
    private static function pathOf(string $id): string
    {
        return match ($id) { 'anthropic' => '/v1/messages', 'openai' => '/v1/chat/completions', default => '/' . $id . '/v1/chat/completions' };
    }

    #[DataProvider('configurations')]
    public function test_a_search_is_planned_and_run_on_the_configuration(string $name): void
    {
        $config = SelfHostedSearch::configurations(self::$ai)[$name];
        SelfHostedSearch::configure($this->dir, $config);
        $web = new FakeWeb();
        $out = SelfHostedSearch::run(SelfHostedSearch::service($this->dir, $web));
        $events = $this->events();
        $roles = $config['roles'];

        // The rows: the listing's three bakeries, each value the page's.
        $this->assertNull($out['error'], (string) $out['error']);
        $phones = array_map(static fn(array $r): string => (string) ($r['phone'] ?? ''), $out['rows']);
        sort($phones);
        $this->assertSame(self::PHONES, $phones, "the listing's bakeries\n" . $events);
        $this->assertContains('https://ryehouse.bakeries.test/', array_column($out['rows'], 'website'));
        $this->assertArrayNotHasKey('fallback', (array) ($out['plan']?->body['v2'] ?? []), 'planned by the source planner on this AI');

        // The AI: the plan from the planner's connection, the pages read by the reader's, each with its own model.
        $calls = self::$ai->calls();
        $routing = Routing::forInstall($this->dir, []);
        [$planner, $plannerModel] = $routing->attempts('planner')[0];
        [$reader, $readerModel] = $routing->attempts('reader')[0];
        $plan = $this->call($calls, ['patterns', 'one_row', 'actions']);
        $this->assertSame([self::pathOf($planner->id), $plannerModel], [$plan['path'], $plan['model']], 'the source plan on the planner');
        $read = $this->call($calls, ['rows']);
        $this->assertSame([self::pathOf($reader->id), $readerModel], [$read['path'], $read['model']], 'the pages read by the reader');
        $used = array_values(array_unique(array_column($calls, 'path')));
        sort($used);
        $expected = array_values(array_unique([self::pathOf($planner->id), self::pathOf($reader->id)]));
        sort($expected);
        $this->assertSame($expected, $used, 'no other AI connection asked');
        $this->assertContains(['anthropic' => 'tools', 'openai' => 'response_format', 'compatible' => 'response_format'][$reader->adapter], $read['sent']);
        $this->assertSame($reader->key !== '', $read['auth'], 'a key sent only by a connection that has one');

        // Pages and search: only through the roles' connections.
        $adapters = static fn(array $ids): array => array_map(static fn(string $id): string => (string) $config['connections'][$id]['adapter'], $ids);
        $allowed = array_map(static fn(string $a): string => $a === 'builtin' ? 'site' : $a, $adapters([...$roles['serp'], ...$roles['page'], ...$roles['js_page']]));
        $this->assertSame([], array_values(array_diff($web->providersUsed(), $allowed)), 'no other page or search provider asked');
        $firstPage = $adapters($roles['page'])[0];
        $this->assertContains($firstPage === 'builtin' ? 'site' : $firstPage, $web->providersUsed(), 'pages read with the first page connection');
        if ($roles['serp'] !== []) { $this->assertContains($adapters($roles['serp'])[0], $web->providersUsed(), 'searched with the first search connection'); }
        // A page API's calls and dollars are kept with the pass (at the plan's rates), apart from Ujeebu's credits.
        if (!in_array($firstPage, ['ujeebu', 'builtin'], true)) {
            $providers = (array) (($this->summaries()[0] ?? [])['providers'] ?? []);
            $this->assertGreaterThan(0, (int) ($providers[$roles['page'][0]]['requests'] ?? 0), 'its pages read counted: ' . json_encode($providers));
            $this->assertGreaterThan(0.0, (float) ($providers[$roles['page'][0]]['usd'] ?? 0), 'and priced at providers.yml\'s rate');
        }

        // The AI priced: the table's rates, a connection's own (0 for a model of the person's own machine), or unknown.
        $meter = SelfHostedSearch::$executor?->passMeter();
        $this->assertNotNull($meter);
        if ($reader->adapter === 'compatible' && $reader->rates() === null) {
            $this->assertGreaterThan(0, $meter->unpricedTokens(), 'tokens counted');
            $this->assertStringContainsString('their dollars are unknown', $events);
        } elseif ($reader->adapter === 'compatible') {
            $this->assertSame([0.0, 0], [$meter->usdSpent(), $meter->unpricedTokens()], 'a model of your own machine costs nothing');
        } else {
            $this->assertGreaterThan(0.0, $meter->usdSpent(), 'priced at the table\'s rates');
        }

        // No web search: the plan reads the page the request names, and no search fails for want of one.
        if ($roles['serp'] === []) {
            $this->assertStringNotContainsString('search failed', $events);
            $this->assertSame([], (array) ($out['plan']?->body['queries'] ?? []), 'no web search planned');
        }
        // The built-in fetcher keeps to robots.txt: the page it disallows came back from a search, and was never requested.
        if ($firstPage === 'builtin') {
            $this->assertFalse($web->asked(FakeWeb::PRIVATE), 'robots.txt held, and no other page provider was asked to get round it');
            if ($roles['serp'] !== [] && $roles['page'] === ['fetcher']) { $this->assertStringContainsString('robots.txt disallows ' . FakeWeb::PRIVATE, $events); }
            foreach (array_filter($web->requests, static fn(array $r): bool => $r['to'] === 'site') as $r) {
                $this->assertStringStartsWith('Mozilla/5.0 (compatible; ScourJet/', (string) ($r['headers']['User-Agent'] ?? ''), $r['url']);
            }
        }
    }

    /** The first call whose schema names all of $keys. @param list<array<string, mixed>> $calls @param list<string> $keys @return array<string, mixed> */
    private function call(array $calls, array $keys): array
    {
        foreach ($calls as $c) {
            if (array_diff($keys, (array) $c['keys']) === []) { return $c; }
        }
        $this->fail('no call with ' . implode(', ', $keys));
    }

    /** The passes' summaries, as the runs kept them. @return list<array<string, mixed>> */
    private function summaries(): array
    {
        $out = [];
        foreach (glob($this->dir . '/runs/*.json') ?: [] as $f) {
            $r = json_decode((string) file_get_contents($f), true);
            if (is_array($r['summary'] ?? null)) { $out[] = $r['summary']; }
        }
        return $out;
    }

    /** What the passes said, one message a line, for failure messages. */
    private function events(): string
    {
        $out = '';
        foreach (glob($this->dir . '/events/*.jsonl') ?: [] as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES) ?: [] as $line) { $out .= (string) (json_decode($line, true)['message'] ?? '') . "\n"; }
        }
        return $out;
    }
}
