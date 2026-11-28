<?php
namespace App\Lib\Harvester\Http;

use App\Lib\Net\OutboundUrl;

/**
 * The built-in fetcher's way out (Provider\BuiltinFetchProvider): plain HTTP GETs from this machine to the sites a search
 * reads, each address checked just before it is asked (Net\OutboundUrl: http or https on a standard port, a host whose
 * every address is public, never this server or a cloud metadata service) and the connection pinned to the addresses
 * just checked, so a name that answers otherwise a moment later (DNS rebinding) reaches nothing else. No redirect is
 * followed here (the fetcher checks each one), no proxy from the environment is used, and a body stops at $maxBytes (the
 * page is what was read by then). $allowPrivate (self-hosted, SCOURJET_FETCH_PRIVATE=1: an intranet's own sites) lets
 * private addresses and other ports through; the metadata services stay refused.
 */
final class PinnedFetchTransport implements HttpTransport
{
    /** The most bytes of a page read: past it the download stops. */
    public const MAX_BYTES = 5_000_000;

    public function __construct(
        private readonly int $timeout = 20,
        private readonly int $connectTimeout = 10,
        private readonly int $maxBytes = self::MAX_BYTES,
        private readonly bool $allowPrivate = false,
    ) {}

    public function get(string $url, array $headers = []): HttpResponse
    {
        $checked = OutboundUrl::inspect($url, $this->allowPrivate);
        if ($checked['why'] !== null) {
            throw new FetchRefused('the built-in fetcher does not read this address (' . rtrim($checked['why'], '.') . "): $url");
        }
        \App\Lib\Net\NoNetwork::check($url, 'the built-in fetcher');
        $ch = curl_init($url);
        $hdr = [];
        foreach ($headers as $k => $v) { $hdr[] = "$k: $v"; }
        $respHeaders = [];
        $body = '';
        $cut = false;
        $max = $this->maxBytes;
        curl_setopt_array($ch, OutboundUrl::curlOptions($checked) + [
            CURLOPT_HTTPHEADER => $hdr,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_ENCODING => '',   // gzip, deflate, br as curl takes them
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) { $respHeaders[trim($parts[0])] = trim($parts[1]); }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$cut, $max): int {
                $room = $max - strlen($body);
                if ($room <= 0) { $cut = true; return 0; }
                $body .= substr($chunk, 0, $room);
                if (strlen($chunk) > $room) { $cut = true; return 0; }
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($ok === false && !$cut) {
            throw new \RuntimeException("HTTP GET failed for $url: $err");
        }
        return new HttpResponse($status, $body, $respHeaders);
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        throw new FetchRefused("the built-in fetcher only reads pages: $url");
    }
}
