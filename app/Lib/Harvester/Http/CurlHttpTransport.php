<?php
namespace App\Lib\Harvester\Http;

final class CurlHttpTransport implements HttpTransport, ParallelTransport
{
    /**
     * @param int $timeout        total request timeout (s)
     * @param int $connectTimeout TCP connect timeout (s) — fails dead/unreachable hosts fast
     *                            instead of waiting the full $timeout, which is what makes a
     *                            walled-host escalation ladder waste minutes per URL.
     */
    /**
     * @param array<string,int> $pathTimeouts request-path prefix => total timeout (s), e.g. ['/serp' => 120]
     *                            for the slow search endpoint; other paths use $timeout
     * @param array<string,int> $postTimeouts the same for POST requests, before $pathTimeouts (a
     *                            scrape that runs a page reveal takes longer than a plain one)
     */
    public function __construct(
        private readonly int $timeout = 60,
        private readonly int $connectTimeout = 12,
        private readonly array $pathTimeouts = [],
        private readonly array $postTimeouts = [],
    ) {}

    private function timeoutFor(string $url, bool $post = false): int
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        foreach (($post ? $this->postTimeouts : []) + $this->pathTimeouts as $prefix => $secs) {
            if (str_starts_with($path, (string) $prefix)) {
                return (int) $secs;
            }
        }
        return $this->timeout;
    }

    public function get(string $url, array $headers = []): HttpResponse
    {
        \App\Lib\Net\NoNetwork::check($url, 'the HTTP transport');
        $ch = curl_init($url);
        $hdr = [];
        foreach ($headers as $k => $v) {
            $hdr[] = "$k: $v";
        }
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $hdr,
            CURLOPT_TIMEOUT => $this->timeoutFor($url),
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $respHeaders[trim($parts[0])] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException("HTTP GET failed for $url: $err");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return new HttpResponse($status, (string) $body, $respHeaders);
    }

    /**
     * GETs side by side through one curl multi handle (ParallelTransport): each request asked of
     * $gate before it goes out, at most $max in flight, each outcome given to $done as it completes.
     * Every request passes the network guard as get() does (a refused one is answered with the refusal).
     */
    public function getEach(array $requests, int $max, callable $gate, callable $done, ?callable $stop = null): void
    {
        $max = max(1, $max);
        $n = count($requests);
        $mh = curl_multi_init();
        /** @var array<int, array{0: int, 1: \CurlHandle, 2: \ArrayObject, 3: string}> handle id => [request, handle, headers, url] */
        $active = [];
        $next = 0;
        $wakeAt = 0.0;
        try {
            while ($next < $n || $active !== []) {
                $stopped = $stop !== null && $stop();
                while (!$stopped && $next < $n && count($active) < $max && \App\Lib\Clock::micro() >= $wakeAt) {
                    $w = $gate($next);
                    if ($w < 0) { $next++; continue; }
                    if ($w > 0) { $wakeAt = \App\Lib\Clock::micro() + min($w, 1.0); break; }
                    $i = $next++;
                    $url = (string) $requests[$i]['url'];
                    $headers = new \ArrayObject();
                    try {
                        \App\Lib\Net\NoNetwork::check($url, 'the HTTP transport');
                        $ch = curl_init($url);
                    } catch (\Throwable $e) {
                        $done($i, $e);
                        continue;
                    }
                    $hdr = [];
                    foreach ((array) ($requests[$i]['headers'] ?? []) as $k => $v) { $hdr[] = "$k: $v"; }
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_HTTPHEADER => $hdr,
                        CURLOPT_TIMEOUT => $this->timeoutFor($url),
                        CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
                        CURLOPT_HEADERFUNCTION => static function ($ch, $line) use ($headers) {
                            $parts = explode(':', $line, 2);
                            if (count($parts) === 2) { $headers[trim($parts[0])] = trim($parts[1]); }
                            return strlen($line);
                        },
                    ]);
                    curl_multi_add_handle($mh, $ch);
                    $active[spl_object_id($ch)] = [$i, $ch, $headers, $url];
                }
                if ($active === []) {
                    if ($stopped || $next >= $n) { break; }
                    usleep((int) round(max(0.01, min(0.2, $wakeAt - \App\Lib\Clock::micro())) * 1_000_000));
                    continue;
                }
                do { $status = curl_multi_exec($mh, $running); } while ($status === CURLM_CALL_MULTI_PERFORM);
                while (($info = curl_multi_info_read($mh)) !== false) {
                    $ch = $info['handle'];
                    [$i, , $headers, $url] = $active[spl_object_id($ch)];
                    unset($active[spl_object_id($ch)]);
                    $outcome = $info['result'] === CURLE_OK
                        ? new HttpResponse((int) curl_getinfo($ch, CURLINFO_HTTP_CODE), (string) curl_multi_getcontent($ch), $headers->getArrayCopy())
                        : new \RuntimeException("HTTP GET failed for $url: " . (curl_error($ch) ?: curl_strerror((int) $info['result'])));
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                    $done($i, $outcome);
                }
                if ($active !== []) { curl_multi_select($mh, 0.2); }
            }
        } finally {
            foreach ($active as [, $ch]) {
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);
        }
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        \App\Lib\Net\NoNetwork::check($url, 'the HTTP transport');
        $ch = curl_init($url);
        $hdr = [];
        foreach ($headers as $k => $v) { $hdr[] = "$k: $v"; }
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $hdr,
            CURLOPT_TIMEOUT => $this->timeoutFor($url, true),
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) { $respHeaders[trim($parts[0])] = trim($parts[1]); }
                return strlen($line);
            },
        ]);
        $resp = curl_exec($ch);
        if ($resp === false) { $err = curl_error($ch); curl_close($ch); throw new \RuntimeException("HTTP POST failed for $url: $err"); }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return new HttpResponse($status, (string) $resp, $respHeaders);
    }
}
