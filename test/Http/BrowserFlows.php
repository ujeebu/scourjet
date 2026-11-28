<?php

namespace App\Test\Http;

use App\Test\Support\{TestDir, TestServer};

/**
 * Browser tests made of flows: the app on a real php -S server (serveApp), and a headless Chrome that opens each flow's
 * page at each of its widths and plays its steps (runFlows, test/Http/browser/flows.mjs: what the steps are, and the
 * report). A probe's value is read back as probes['<name>-<width>']. Offline: the server's and the browser's own
 * requests go to a closed proxy port. SJ_SKIP_BROWSER skips the test; SJ_FLOW_SHOTS=<dir> keeps the screenshots.
 */
trait BrowserFlows
{
    use ChromeBinary;

    /**
     * The app on php -S over $storage, the router steer-test-router.php (a RunService on the storage whose passes stay
     * queued and that reads no page) unless $router is given. Stop it in tearDown.
     *
     * @param array<string, string> $env added to the server's environment (a hosted one: SCOURJET_EDITION, ...)
     */
    protected function serveApp(string $storage, array $env = [], ?string $router = null): TestServer
    {
        $root = dirname(__DIR__, 2);
        // Each open page holds a worker with its stream until the server sees it gone.
        return new TestServer($root, $storage . '-server.log', $env + ['SCOURJET_STORAGE' => $storage, 'PATH' => (string) getenv('PATH'),
            'HOME' => dirname($storage), 'PHP_CLI_SERVER_WORKERS' => '12', 'http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9'],
            $router ?? $root . '/test/Support/steer-test-router.php');
    }

    /**
     * Plays $flows in one headless Chrome against $server, signed in with the session $cookie when given.
     *
     * @param list<array{name: string, path: string, widths?: list<array{0: int, 1: int}>, steps: list<array<string, mixed>>}> $flows
     * @return array{probes: array<string, mixed>, errors: list<string>, pageErrors: list<string>}
     */
    protected function runFlows(TestServer $server, array $flows, ?string $cookie = null): array
    {
        $chrome = $this->chromeOrSkip();
        $node = $this->nodeOrSkip();
        $dir = TestDir::make('sj_flows_');
        try {
            $shots = (string) getenv('SJ_FLOW_SHOTS');
            $plan = ['origin' => $server->url(), 'cookie' => $cookie, 'profile' => $dir . '/profile', 'flows' => $flows] + ($shots !== '' ? ['out' => $shots] : []);
            file_put_contents($dir . '/plan.json', (string) json_encode($plan, JSON_UNESCAPED_SLASHES));
            $driver = proc_open(['timeout', '600', $node, __DIR__ . '/browser/flows.mjs', $chrome, $dir . '/plan.json'], [1 => ['pipe', 'w'], 2 => ['file', $dir . '/driver.log', 'a']], $pipes);
            $json = (string) stream_get_contents($pipes[1]);
            proc_close($driver);
            $out = json_decode(trim($json), true);
            $this->assertIsArray($out, 'the driver answered: ' . $json . "\n" . @file_get_contents($dir . '/driver.log'));
            return ['probes' => (array) ($out['probes'] ?? []), 'errors' => array_values((array) ($out['errors'] ?? [])), 'pageErrors' => array_values((array) ($out['pageErrors'] ?? []))];
        } finally {
            TestDir::remove($dir, 'sj_flows_');
        }
    }
}
