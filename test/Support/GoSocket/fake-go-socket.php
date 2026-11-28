<?php
/**
 * The fake Go transport the PHP tests talk to (FakeGoSocket starts it): an HTTP/1.1 server on a unix socket, answering
 * each request with the next answer its script gives for the request's path, and logging every request.
 *
 *   php fake-go-socket.php SOCKET SCRIPT LOG
 *
 * SCRIPT (JSON, read again whenever it changes, its counters then starting over): path => list of answers, the last one
 * repeating; "*" for any other path. An answer: {"status": 200, "json": {...}}, or {"status": 200, "meta": {...},
 * "body": "..."} (a call's answer: the meta in X-Sj-Result), or {"close": true} (the connection closed unanswered).
 * LOG: one JSON line a request: method, path, json (its body decoded) or body.
 */
[, $socket, $scriptFile, $logFile] = $argv;
@unlink($socket);
$server = stream_socket_server('unix://' . $socket, $errno, $errstr);
if ($server === false) { fwrite(STDERR, "cannot listen on {$socket}: {$errstr}\n"); exit(1); }
chmod($socket, 0600);
$parent = posix_getppid();
$script = [];
$mtime = null;
$count = [];

while (true) {
    if (posix_getppid() !== $parent) { break; }   // the test process is gone
    $c = @stream_socket_accept($server, 0.5);
    if ($c === false) { continue; }
    clearstatcache(true, $scriptFile);
    $m = @filemtime($scriptFile) . ':' . @filesize($scriptFile) . ':' . md5((string) @file_get_contents($scriptFile));
    if ($m !== $mtime) {
        $mtime = $m;
        $script = (array) json_decode((string) @file_get_contents($scriptFile), true);
        $count = [];
    }
    stream_set_timeout($c, 5);
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && !feof($c)) {
        $line = fgets($c);
        if ($line === false) { break; }
        $head .= $line;
    }
    [$requestLine] = explode("\r\n", $head, 2);
    [$method, $target] = array_pad(explode(' ', $requestLine), 2, '');
    $len = preg_match('/^content-length:\s*(\d+)/mi', $head, $mm) === 1 ? (int) $mm[1] : 0;
    $body = '';
    while (strlen($body) < $len && !feof($c)) {
        $chunk = fread($c, $len - strlen($body));
        if ($chunk === false || $chunk === '') { break; }
        $body .= $chunk;
    }
    $path = (string) parse_url($target, PHP_URL_PATH);
    $decoded = json_decode($body, true);
    file_put_contents($logFile, json_encode(['method' => $method, 'path' => $path, 'query' => (string) parse_url($target, PHP_URL_QUERY)]
        + (is_array($decoded) ? ['json' => $decoded] : ['body' => $body])) . "\n", FILE_APPEND | LOCK_EX);

    $list = $script[$path] ?? $script['*'] ?? [['status' => 404, 'json' => ['error' => 'no route', 'code' => 'no_route']]];
    $list = array_is_list($list) ? $list : [$list];
    $i = $count[$path] ?? 0;
    $count[$path] = $i + 1;
    $a = $list[min($i, count($list) - 1)];
    if (!empty($a['close'])) { fclose($c); continue; }
    if (!empty($a['delay'])) { usleep((int) ($a['delay'] * 1_000_000)); }
    $status = (int) ($a['status'] ?? 200);
    $headers = [];
    if (isset($a['meta'])) {
        $out = (string) ($a['body'] ?? '');
        $headers[] = 'X-Sj-Result: ' . base64_encode((string) json_encode($a['meta']));
        $headers[] = 'Content-Type: application/octet-stream';
    } else {
        $out = (string) json_encode($a['json'] ?? new stdClass());
        $headers[] = 'Content-Type: application/json';
    }
    fwrite($c, "HTTP/1.1 {$status} X\r\nContent-Length: " . strlen($out) . "\r\nConnection: close\r\n" . implode("\r\n", $headers) . "\r\n\r\n" . $out);
    fclose($c);
}
@unlink($socket);
