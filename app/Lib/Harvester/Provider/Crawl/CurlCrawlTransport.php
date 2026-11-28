<?php
namespace App\Lib\Harvester\Provider\Crawl;

use App\Lib\Harvester\Http\HttpResponse;

/** CrawlTransport over curl, TLS verified, no redirect followed. Never logs: a header carries the key. */
final class CurlCrawlTransport implements CrawlTransport
{
    /**
     * @param int $timeout total seconds a call may take (a page list carries up to 8 MB)
     * @param int $connectTimeout seconds to connect
     */
    public function __construct(private readonly int $timeout = 60, private readonly int $connectTimeout = 10) {}

    public function send(string $method, string $url, array $headers = [], string $body = ''): HttpResponse
    {
        $lines = [];
        foreach ($headers as $k => $v) { $lines[] = $k . ': ' . $v; }
        $respHeaders = [];
        \App\Lib\Net\NoNetwork::check($url, 'the crawl transport');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) { $respHeaders[trim($parts[0])] = trim($parts[1]); }
                return strlen($line);
            },
        ]);
        if ($body !== '') { curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            // The address only, never the headers: no key in a message.
            throw new \RuntimeException(strtoupper($method) . ' ' . self::withoutQuery($url) . " failed: {$err}");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return new HttpResponse($status, (string) $raw, $respHeaders);
    }

    /** A signed link's address without its signature. */
    public static function withoutQuery(string $url): string
    {
        $q = strpos($url, '?');
        return $q === false ? $url : substr($url, 0, $q);
    }
}
