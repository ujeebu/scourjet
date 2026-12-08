<?php

namespace App\Test\Http;

use App\Lib\Local\SetupState;
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\TestCase;

/**
 * The self-hosted first run in a real headless Chrome against a real server (php -S, production mode, the gate on) on a
 * throwaway storage, at 1366 px and on a 390 px phone, each on a fresh install: the setup code, the installer's link, the
 * password, the keys and their free checks (against a stand-in for both providers on this machine: a refused key, an
 * accepted one, Ujeebu's credits left),
 * Later, the finish step, the demo search, Home with new searches off, the privacy page, sign-out and sign-in, and
 * Settings' Password and Your data. Driven by browser/local-setup.mjs. SJ_LOCAL_SHOTS=<dir> saves every screen.
 */
class LocalSetupBrowserTest extends TestCase
{
    private string $tmp;
    /** @var list<TestServer> */
    private array $servers = [];

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_local_browser_');
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $s) { $s->stop(); }
        TestDir::remove($this->tmp, 'sj_local_browser_');
    }

    public function test_the_first_run_at_desktop_and_phone_width(): void
    {
        $chrome = $this->binary(['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser']);
        $node = $this->binary(['node']);
        foreach ([[1366, 900, 'desktop'], [390, 844, 'phone']] as [$w, $h, $tag]) {
            $out = $this->walk($chrome, $node, $w, $h, $tag);
            $this->assertArrayNotHasKey('error', $out, $tag . ': ' . ($out['error'] ?? ''));
            $this->assertSame([], $out['pageErrors'], $tag);
            $this->assertSame([], $out['cspViolations'], $tag);
            foreach ($out['steps'] as $s) { $this->assertFalse($s['sideways'], 'no sideways scroll on ' . $s['name'] . ' at ' . $tag); }
            $h1 = array_column($out['steps'], 'h1', 'name');
            $this->assertSame('Set up ScourJet', $h1['setup-code']);
            $this->assertSame('ScourJet needs three things, each from the provider you choose:', $out['lead']);
            $this->assertSame('Choose the admin password', $h1['password']);
            $this->assertSame(['text disc'], $out['codeField'], 'the setup code: masked text');
            $this->assertSame(['text disc'], $out['keyFields'], 'every key: masked text, never a password field');
            $this->assertStringNotContainsString('#', $out['addressAfterLink'], 'the code is cleared from the address bar');
            $this->assertStringNotContainsString('sjs_', $out['addressAfterLink']);
            $this->assertSame('Choose your providers', $h1['keys']);
            $this->assertSame('Paste your Ujeebu key first.', $out['checkEmpty']);
            $this->assertSame('Anthropic refused this key: invalid x-api-key [your key].', $out['checkRefused'], 'the provider\'s reason, the key cut out');
            $this->assertSame('Anthropic accepts this key.', $out['checkAccepted']);
            $this->assertSame('Ujeebu accepts this key: 4,800 credits left.', $out['checkUjeebu']);
            $this->assertFalse($out['keyShown'], 'the key typed is never shown back');
            $this->assertSame(['block-scrapingbee', 'block-c_anthropic'], $out['chooseKeys'], 'ScrapingBee for search and pages: one key; the AI\'s');
            $this->assertSame([[['Search the web', 'block-scrapingbee'], ['The AI', 'block-c_anthropic']], ['Reads pages with the ScrapingBee key above.']],
                $out['chooseSame'], 'one provider for both: its key under Search the web, Read pages says it uses it');
            $this->assertSame([[['Search the web', 'block-c_ujeebu'], ['Read pages', 'block-scrapingbee'], ['The AI', 'block-c_anthropic']], []],
                $out['chooseMixed'], 'each key in the section its provider was chosen in');
            $this->assertTrue($out['limitPaid'], 'a paid AI shows the monthly AI limit');
            $this->assertSame([false, true], $out['limitCompatibleEmpty'], 'an empty endpoint (the localhost placeholder) is a model of your own: no limit');
            $this->assertSame([true, false], $out['limitPublic'], 'a public endpoint shows the limit and unticks the box the page ticked');
            $this->assertSame([false, true], $out['limitLan'], 'an endpoint on the local network ticks the box again');
            $this->assertSame([true, false], $out['limitUserUnticked'], 'once the person unticks the box, the page stops guessing');
            $this->assertTrue($out['limitBack'], 'back on a paid AI, the limit shows');
            $this->assertSame('ScourJet is ready', $h1['finish']);
            $this->assertSame(['demo' => true, 'examples' => 3, 'off' => 1, 'cost' => 'Planning spends a little AI before the plan card; passes spend nothing until Proceed.'], $out['finish']);
            $this->assertStringStartsWith('Demo: research papers on retrieval-augmented generation', $out['demoTitle']);
            $this->assertGreaterThan(0, $out['demoRows']);
            $this->assertStringContainsString('New searches start once you choose the AI and add a way to read pages.', $out['home']['why']);
            $this->assertTrue($out['home']['start'], 'Start is off');
            $this->assertSame('/first-run/keys', $out['home']['link']);
            $this->assertSame(['When a search plans or runs', 'On its own', 'When you install or upgrade', 'Never', 'Kept on this machine', 'Robots'], $out['privacy']);
            $this->assertContains('Sign out', $out['menu']);
            $this->assertContains('What leaves this machine', $out['menu']);
            $this->assertSame('You are signed out.', trim($out['signedOut']));
            $this->assertSame([['current', true, ''], ['password', true, ''], ['password_again', true, '']], $out['pwOnLoad'], 'nothing filled as the page loads');
            $this->assertSame([['current', false, 'typed'], ['password', false, 'tapped'], ['password_again', true, '']], $out['pwTyped'], 'focus or a tap, then typing');
            $this->assertSame(['The folder', 'Searches', 'Rows, runs, plans and their log', 'Costs', 'Settings and provider keys', 'Sign-in and setup state'], $out['dataPlaces']);
        }
    }

    /** One fresh install on its own server, walked at one width. @return array<string,mixed> */
    private function walk(string $chrome, string $node, int $w, int $h, string $tag): array
    {
        $storage = $this->tmp . '/storage-' . $tag;
        mkdir($storage);
        $token = (new SetupState($storage . '/meta'))->mint(\App\Lib\Clock::now());
        $root = dirname(__DIR__, 2);
        // The two providers the key checks ask, stood in for on this machine (the suite's network guard is on).
        $fake = new TestServer($root, $this->tmp . '/providers-' . $tag . '.log', ['PATH' => (string) getenv('PATH')], __DIR__ . '/../Support/keycheck-fake-router.php');
        $this->servers[] = $fake;
        $env = ['SJ_TEST_KEYCHECK_BASE' => $fake->url(), 'SCOURJET_STORAGE' => $storage, 'SCOURJET_MODE' => 'production', 'SCOURJET_HASH_SALT' => str_repeat('s', 48),
            'SCOURJET_APP_KEY' => bin2hex(random_bytes(32)), 'PATH' => (string) getenv('PATH'), 'HOME' => $this->tmp, 'PHP_CLI_SERVER_WORKERS' => '4'];
        $server = new TestServer($root, $this->tmp . '/server-' . $tag . '.log', $env);
        $this->servers[] = $server;
        mkdir($this->tmp . '/profile-' . $tag);
        $cmd = [$node, __DIR__ . '/browser/local-setup.mjs', $chrome, $server->url(), $server->url('/setup#t=' . $token), $this->tmp . '/profile-' . $tag, (string) $w, (string) $h, $tag];
        if (($shots = (string) getenv('SJ_LOCAL_SHOTS')) !== '') { $cmd[] = $shots; }
        $driver = proc_open(['timeout', '240', ...$cmd], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes, null, \App\Lib\Net\NoNetwork::childEnv(getenv()));
        $json = (string) stream_get_contents($pipes[1]);
        proc_close($driver);
        $out = json_decode(trim($json), true);
        $this->assertIsArray($out, 'the driver answered: ' . $json . "\n" . @file_get_contents($this->tmp . '/server-' . $tag . '.log'));
        return $out;
    }

    /** @param list<string> $names */
    private function binary(array $names): string
    {
        if (getenv('SJ_SKIP_BROWSER')) { $this->markTestSkipped('SJ_SKIP_BROWSER is set'); }
        foreach ($names as $bin) {
            $path = trim((string) shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null'));
            if ($path !== '' && !str_starts_with($path, '/snap/')) { return $path; }
        }
        $this->markTestSkipped('no ' . $names[0]);
    }
}
