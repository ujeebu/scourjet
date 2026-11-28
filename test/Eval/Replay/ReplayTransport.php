<?php
namespace App\Test\Eval\Replay;

use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};

/**
 * The replay's only way out, and it goes nowhere: a search API call (/serp) is answered from what
 * the run saved (ReplayOracle::serp), a page the run saved from its copy at what it cost
 * (SavedPages, for a recorded run's replay); every other call (a page the run never saved, a scrape, a
 * resolve) is refused with an error status and counted. Nothing is ever sent.
 */
final class ReplayTransport implements HttpTransport
{
    /** @var list<string> the calls refused, in order */
    public array $refused = [];
    public int $searches = 0;

    public function __construct(private readonly ReplayOracle $oracle, private readonly ?SavedPages $pages = null) {}

    public function get(string $url, array $headers = []): HttpResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (str_ends_with($path, '/serp')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            $this->searches++;
            $answer = $this->oracle->serp((string) ($q['search'] ?? ''), (string) ($q['search_type'] ?? 'search'), max(1, (int) ($q['page'] ?? 1)));
            return new HttpResponse(200, (string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ['Content-Type' => 'application/json']);
        }
        // A page the run saved: its copy, at what it cost the run (a recorded run's replay, RunReplay).
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $saved = $this->pages?->answer($path, $q);
        if ($saved !== null) {
            return new HttpResponse(200, $saved['body'], ['Content-Type' => str_ends_with($path, '/markdown') || isset($q['recipe']) ? 'application/json' : 'text/html',
                'Ujb-credits' => (string) $saved['credits']]);
        }
        return $this->refuse($url);
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        return $this->refuse($url);
    }

    private function refuse(string $url): HttpResponse
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->refused[] = (string) parse_url($url, PHP_URL_PATH) . ' ' . (string) ($q['url'] ?? '');
        // 404, not a 5xx: no retry, no pause; the read fails as a missing page does.
        return new HttpResponse(404, 'replay: this page was not saved by the run, and a replay sends no request');
    }
}
