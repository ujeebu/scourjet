<?php
namespace App\Test\SelfHosted\Contract;

use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};

/**
 * A provider API's stand-in for the contract tests: its answers in order, each a recorded answer of the real API
 * (test/fixtures/providers/<name>.json: status, headers, body, recorded 2026-11-30 with the key taken out and long pages
 * cut), a made-up one, or a transport failure to throw; every request kept (address, headers, body). Nothing leaves the
 * process.
 */
final class ProviderTape implements HttpTransport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    public array $sent = [];

    /** @param list<HttpResponse|\Throwable> $answers */
    public function __construct(private array $answers) {}

    /** A recorded answer of a provider's API, by its fixture's name. */
    public static function recorded(string $name): HttpResponse
    {
        $f = dirname(__DIR__, 2) . '/fixtures/providers/' . $name . '.json';
        $a = json_decode((string) file_get_contents($f), true);
        if (!is_array($a)) { throw new \RuntimeException("no fixture $name"); }
        return new HttpResponse((int) $a['status'], (string) $a['body'], array_map('strval', (array) ($a['headers'] ?? [])));
    }

    /** @param list<string|HttpResponse|\Throwable> $answers fixture names, answers or failures, in the order they are given */
    public static function of(string|HttpResponse|\Throwable ...$answers): self
    {
        return new self(array_map(static fn($a) => is_string($a) ? self::recorded($a) : $a, $answers));
    }

    public function get(string $url, array $headers = []): HttpResponse
    {
        return $this->answer('GET', $url, $headers, '');
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        return $this->answer('POST', $url, $headers, $body);
    }

    private function answer(string $method, string $url, array $headers, string $body): HttpResponse
    {
        $this->sent[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $a = array_shift($this->answers) ?? throw new \LogicException("no answer left for $method $url");
        if ($a instanceof \Throwable) { throw $a; }
        return $a;
    }

    /** The query of the $i-th request. @return array<string, mixed> */
    public function query(int $i = 0): array
    {
        parse_str((string) parse_url($this->sent[$i]['url'], PHP_URL_QUERY), $q);
        return $q;
    }

    /** The JSON body of the $i-th request. @return array<string, mixed> */
    public function json(int $i = 0): array
    {
        return (array) json_decode($this->sent[$i]['body'], true);
    }
}
