<?php
namespace App\Test\Eval\Corpus;

use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Harvester\Llm\SearchCall;

/** A fixture's raw answer, given for every request (a transport error thrown again); each request kept by its options. @internal */
final class FixtureAnswer implements HttpTransport
{
    /** @var list<string> each request: its endpoint and the options that change a read */
    public array $requests = [];

    public function __construct(private readonly array $x) {}

    public function get(string $url, array $headers = []): HttpResponse
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $opts = array_intersect_key($q, array_flip(['js', 'proxy_type', 'wait', 'wait_for_selector', 'proxy_country']));
        ksort($opts);
        $this->requests[] = (string) parse_url($url, PHP_URL_PATH) . ($opts === [] ? '' : ' ' . http_build_query($opts));
        if (isset($this->x['error'])) { throw new \RuntimeException((string) ($this->x['error']['message'] ?? 'transport error')); }
        return SearchCall::fromRecord((array) $this->x['response']);
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        return $this->get($url, $headers);
    }
}
