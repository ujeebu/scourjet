<?php
namespace App\Test\Support;

/**
 * The app on a real php -S server, for the browser tests. It binds port 0, so the kernel gives
 * it a free port as it binds, and its own log line names the port: nothing else can take the
 * port first (a free port picked beforehand and bound later can be taken in between, by a second
 * suite run side by side, and then the test talks to whoever holds it). Ready once that line is
 * in the log; a server that exits first, or says nothing for a minute, fails with its log.
 */
final class TestServer
{
    /** @var resource */
    private $proc;
    public readonly int $port;

    /**
     * @param array<string, string> $env the server's whole environment
     * @param ?string $router the router script (default: the app's own, app/Static/router.php)
     */
    public function __construct(string $root, string $log, array $env, ?string $router = null)
    {
        $this->proc = proc_open(['php', '-S', '127.0.0.1:0', '-t', $root . '/app/Static', $router ?? $root . '/app/Static/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $root, \App\Lib\Net\NoNetwork::childEnv($env));
        $deadline = microtime(true) + 60;
        while (preg_match('#Development Server \(http://127\.0\.0\.1:(\d+)\) started#', (string) @file_get_contents($log), $m) !== 1) {
            if (!proc_get_status($this->proc)['running'] || microtime(true) > $deadline) {
                $this->stop();
                throw new \RuntimeException('The server did not start: ' . @file_get_contents($log));
            }
            usleep(50000);
        }
        $this->port = (int) $m[1];
    }

    public function url(string $path = ''): string
    {
        return 'http://127.0.0.1:' . $this->port . $path;
    }

    public function stop(): void
    {
        if (is_resource($this->proc)) { proc_terminate($this->proc, 9); proc_close($this->proc); }
    }
}
