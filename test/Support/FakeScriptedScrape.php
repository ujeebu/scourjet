<?php
namespace App\Test\Support;

use App\Lib\Harvester\Provider\ScriptedScrape;

/** A scripted scrape that answers from a callable (url, params => body) and records each call. */
final class FakeScriptedScrape implements ScriptedScrape
{
    /** @var list<array{url: string, params: array<string,mixed>}> */
    public array $calls = [];
    /** @var callable(string, array): string */
    private $answer;

    /**
     * @param callable(string $url, array $params): string $answer
     * @param list<string> $accepted the scrape fields the fake API takes beyond today's (e.g. actions)
     */
    public function __construct(callable $answer, private readonly int $credits = 7, private readonly array $accepted = [])
    {
        $this->answer = $answer;
    }

    public function scrapeScripted(string $url, array $params): array
    {
        $this->calls[] = ['url' => $url, 'params' => $params];
        $body = ($this->answer)($url, $params);
        // As the script does: its results carry the reveal's nonce (the marker the scrape waits for,
        // else the one the script itself was given).
        if (preg_match('/^#(sj-reveal-[a-f0-9]+)\[/', (string) ($params['wait_for'] ?? ''), $m)) {
            $body = str_replace('id="sj-reveal"', 'id="' . $m[1] . '"', $body);
        } elseif (preg_match('/"nonce":"([a-f0-9]+)"/', (string) base64_decode((string) ($params['custom_js'] ?? ''), true), $m)) {
            $body = str_replace('id="sj-reveal"', 'id="sj-reveal-' . $m[1] . '"', $body);
        }
        return ['body' => $body, 'credits' => $this->credits];
    }

    public function accepts(array $params): bool
    {
        return array_diff($params, array_merge(['custom_js', 'wait_for', 'js'], $this->accepted)) === [];
    }
}
