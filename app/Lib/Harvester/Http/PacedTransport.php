<?php
namespace App\Lib\Harvester\Http;

/** A transport whose every request waits for its site's turn first (HostPacer). */
final class PacedTransport implements HttpTransport
{
    public function __construct(private readonly HttpTransport $inner, private readonly HostPacer $pacer) {}

    public function get(string $url, array $headers = []): HttpResponse
    {
        $this->pacer->turn((string) parse_url($url, PHP_URL_HOST));
        return $this->inner->get($url, $headers);
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        $this->pacer->turn((string) parse_url($url, PHP_URL_HOST));
        return $this->inner->post($url, $headers, $body);
    }
}
