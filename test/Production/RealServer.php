<?php

namespace App\Test\Production;

/**
 * The app under `php -S` (app/Static/router.php, the deploy entry point) with an environment of
 * the test's choosing, on a free local port, its log in a file. No network beyond 127.0.0.1.
 */
final class RealServer
{
    /** @var resource|null */
    private $proc = null;
    public readonly int $port;
    public readonly string $log;

    /** @param array<string,string> $env */
    public function __construct(string $dir, array $env)
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($s, false);
        fclose($s);
        $this->port = (int) substr($name, strrpos($name, ':') + 1);
        $this->log = $dir . '/server-' . $this->port . '.log';
        $root = dirname(__DIR__, 2);
        $this->proc = proc_open(['php', '-S', '127.0.0.1:' . $this->port, '-t', $root . '/app/Static', $root . '/app/Static/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $this->log, 'a'], 2 => ['file', $this->log, 'a']], $pipes, $root,
            \App\Lib\Net\NoNetwork::childEnv($env + ['PATH' => (string) getenv('PATH'), 'HOME' => $dir]));
        for ($i = 0; $i < 50; $i++) {
            $c = @fsockopen('127.0.0.1', $this->port, $e, $m, 0.2);
            if ($c) { fclose($c); return; }
            usleep(100000);
        }
        throw new \RuntimeException('the server did not start: ' . @file_get_contents($this->log));
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int, headers:array<string,list<string>>, body:string}
     */
    public function request(string $method, string $path, array $headers = [], string $body = ''): array
    {
        $lines = [];
        foreach ($headers as $k => $v) { $lines[] = $k . ': ' . $v; }
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body,
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10]]);
        if (function_exists('http_clear_last_response_headers')) { http_clear_last_response_headers(); }
        $out = @file_get_contents('http://127.0.0.1:' . $this->port . $path, false, $ctx);
        // PHP 8.4's accessor: under the suite's network guard the http wrapper is its own
        // (App\Lib\Net\NoNetworkStream), which cannot fill $http_response_header here.
        $raw = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        $status = 0;
        $hs = [];
        foreach ($raw as $h) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m)) { $status = (int) $m[1]; $hs = []; continue; }
            [$k, $v] = array_pad(explode(':', $h, 2), 2, '');
            $hs[strtolower(trim($k))][] = trim($v);
        }
        return ['status' => $status, 'headers' => $hs, 'body' => (string) $out];
    }

    public function logText(): string { return (string) @file_get_contents($this->log); }

    public function stop(): void
    {
        if (is_resource($this->proc)) { proc_terminate($this->proc, 9); proc_close($this->proc); }
        $this->proc = null;
    }

    public function __destruct() { $this->stop(); }
}
