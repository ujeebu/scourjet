<?php
namespace App\Test\Support;

use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};

/**
 * Made-up web sites for a fetcher's tests: an answer per address (status, body, headers), every request kept with its
 * headers, any other address a 404. Nothing leaves the process.
 */
final class FakeSites implements HttpTransport
{
    /** @var array<string, HttpResponse> */
    private array $pages = [];
    /** @var list<array{url: string, headers: array<string, string>}> */
    public array $requests = [];

    /** @param array<string, string> $headers */
    public function page(string $url, string $body, int $status = 200, array $headers = ['Content-Type' => 'text/html']): self
    {
        $this->pages[$url] = new HttpResponse($status, $body, $headers);
        return $this;
    }

    public function redirect(string $from, string $to, int $status = 301): self
    {
        return $this->page($from, '', $status, ['Location' => $to]);
    }

    /** @return list<string> the addresses asked, in order */
    public function asked(): array
    {
        return array_column($this->requests, 'url');
    }

    public function get(string $url, array $headers = []): HttpResponse
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers];
        return $this->pages[$url] ?? new HttpResponse(404, 'not found', ['Content-Type' => 'text/plain']);
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        throw new \LogicException("FakeSites: no POST ($url)");
    }

    /** A plain HTML page with $text in its body. */
    public static function html(string $title, string $text): string
    {
        return '<!doctype html><html><head><title>' . htmlspecialchars($title) . '</title></head><body><main><h1>'
            . htmlspecialchars($title) . '</h1><p>' . $text . '</p></main></body></html>';
    }
}
