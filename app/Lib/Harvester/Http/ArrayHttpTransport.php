<?php
namespace App\Lib\Harvester\Http;

class ArrayHttpTransport implements HttpTransport
{
    /** @var list<array{match:?string,response:HttpResponse}> */
    private array $queue = [];
    /** @var list<string> */
    public array $requested = [];
    /** @var list<string> */
    public array $postedBodies = [];

    public function on(?string $urlContains, HttpResponse $response): self
    {
        $this->queue[] = ['match' => $urlContains, 'response' => $response];
        return $this;
    }

    public function get(string $url, array $headers = []): HttpResponse
    {
        $this->requested[] = $url;
        foreach ($this->queue as $i => $entry) {
            if ($entry['match'] === null || str_contains($url, $entry['match'])) {
                unset($this->queue[$i]);
                return $entry['response'];
            }
        }
        throw new \RuntimeException("ArrayHttpTransport: no queued response for $url");
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        $this->postedBodies[] = $body;
        return $this->get($url, $headers);
    }
}
