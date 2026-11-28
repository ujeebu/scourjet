<?php
namespace App\Lib\Harvester\Http;

interface HttpTransport
{
    /** @param array<string,string> $headers */
    public function get(string $url, array $headers = []): HttpResponse;

    /** @param array<string,string> $headers */
    public function post(string $url, array $headers = [], string $body = ''): HttpResponse;
}
