<?php
namespace App\Test\Support;

use App\Lib\Harvester\Read\PageReader;

/**
 * Scripted PageReader for Discoverer/orchestrator tests. Each read() takes the next answer from
 * the queue (or asks the callable): an entries list, a full result array, or a Throwable to throw.
 */
final class FakePageReader implements PageReader
{
    /** @var list<array{url:string,mode:string,hints:array,schema:array}> */
    public array $calls = [];
    /** @var list<mixed> */
    private array $queue;
    /** @var ?callable(string,int):mixed */
    private $answer;

    /** @param list<mixed>|callable(string $url, int $call):mixed $answers */
    public function __construct(array|callable $answers = [])
    {
        if (is_callable($answers)) {
            $this->answer = $answers;
            $this->queue = [];
        } else {
            $this->answer = null;
            $this->queue = $answers;
        }
    }

    /** A listing answer with $entries read by $via. */
    public static function page(array $entries, string $via = 'recipe', ?string $pageType = 'listing', ?string $title = null, ?string $next = null): array
    {
        return ['entries' => $entries, 'page_type' => $pageType, 'via' => $via, 'credits' => 0, 'next_url' => $next, 'title' => $title, 'html' => null, 'errors' => []];
    }

    public function read(string $url, array $schema, string $mode, array $hints = []): array
    {
        $this->calls[] = ['url' => $url, 'mode' => $mode, 'hints' => $hints, 'schema' => $schema];
        $a = $this->answer !== null ? ($this->answer)($url, count($this->calls)) : array_shift($this->queue);
        if ($a instanceof \Throwable) {
            throw $a;
        }
        if ($a === null) {
            throw new \RuntimeException("FakePageReader: no answer queued for $url");
        }
        return isset($a['entries']) || isset($a['via']) ? $a + self::page([]) : self::page($a);
    }
}
