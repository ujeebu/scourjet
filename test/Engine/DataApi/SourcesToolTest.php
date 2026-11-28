<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{DataApis, DataApiTool};
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmRecorder, LlmReplay};
use App\Test\Engine\Run\LoopRig;
use App\Test\Support\{CommittedSwitches, TestDir};
use PHPUnit\Framework\TestCase;

/**
 * The generic tool on GitHub's, arXiv's and YouTube's tapes (the parked data_apis): a GET is recorded by its address and params,
 * never with its key, and a replay answers it; the key goes only to the API's own host; paging by an offset (arXiv) and by the
 * token the previous answer gave (YouTube); a page's records completed with the details a column takes (YouTube's channels by
 * batch, a repository's latest release one by one, none when the API has none), never asked when no column takes them, never
 * asked twice in a pass, not asked again once refused; an API whose key the server does not hold is offered to no search and its
 * planned action is not read. No network: the tapes answer.
 */
final class SourcesToolTest extends TestCase
{
    use CommittedSwitches;

    private const TOKEN = 'test-github-token-not-real';
    private const YT_KEY = 'test-youtube-key-not-real';

    private string $dir = '';
    private float $now = 1000.0;
    /** @var list<float> */
    private array $slept = [];

    protected function setUp(): void
    {
        $this->clearSwitches();
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        putenv('SJ_GITHUB_TOKEN=' . self::TOKEN);
        putenv('SJ_YOUTUBE_API_KEY=' . self::YT_KEY);
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
        if ($this->dir !== '') { TestDir::remove($this->dir, 'sj_dataapi_src_'); }
        putenv('SJ_GITHUB_TOKEN');
        putenv('SJ_YOUTUBE_API_KEY');
        $this->restoreSwitches();
    }

    /** @param list<array<string, mixed>> $schema @param list<array{api: string, filters: array<string, mixed>}> $actions */
    private function tool(TapeTransport $http, array $schema, array $actions): DataApiTool
    {
        $body = ['data_apis' => array_map(static fn(array $a): array => $a + ['label' => 'x', 'why' => 'w'], $actions)];
        $tool = DataApiTool::forPass($body, $http, $schema, ['serp_lang' => 'en'], null, null,
            function (float $s): void { $this->slept[] = $s; $this->now += $s; }, fn(): float => $this->now);
        $this->assertNotNull($tool);
        return $tool;
    }

    /** @return array{0: \Closure, 1: \ArrayObject} */
    private static function keeper(): array
    {
        $kept = new \ArrayObject();
        return [static function (array $candidates, array $meta) use ($kept): int { foreach ($candidates as $c) { $kept[] = $c; } return count($candidates); }, $kept];
    }

    private static function rig(array $schema): LoopRig
    {
        return LoopRig::make([], [], [], null, ['objective' => 'x', 'schema' => $schema, 'dedup_key' => []]);
    }

    public function test_a_get_is_recorded_without_its_key_the_key_goes_to_its_own_host_and_a_replay_needs_no_network(): void
    {
        $this->dir = TestDir::make('sj_dataapi_src_');
        $schema = array_slice(SourcesMapperTest::LIBRARIES, 0, 4);
        $rig = self::rig($schema);
        $rec = LlmRecorder::open($this->dir, 'ds1', 'run1', 10 << 20, 90, 100 << 20);
        ActiveLlmTape::swap($rec);
        $http = new TapeTransport('github');
        $tool = $this->tool($http, $schema, [['api' => 'github', 'filters' => ['text' => 'pdf table', 'language' => ['python'], 'sort' => ['stars']]]]);
        [$deliver, $live] = self::keeper();
        $tool->step($tool->roots()[0], 1, $deliver, $rig->events);
        ActiveLlmTape::swap(null);
        $this->assertCount(30, $live);
        $this->assertCount(1, $http->requests, 'no column takes a release: no detail call');
        $this->assertSame('Bearer ' . self::TOKEN, $http->requests[0]['headers']['Authorization']);
        $this->assertSame(TapeTransport::url('pdf-table-p1', 'github'), $http->requests[0]['url']);
        $raw = (string) file_get_contents(LlmRecorder::file($this->dir, 'ds1', 'run1'));
        $recorded = str_starts_with($raw, "\x1f\x8b") ? (string) gzdecode($raw) : $raw;
        $this->assertStringContainsString('"path":"https://api.github.com/search/repositories","params":{"q":"pdf table language:python"', $recorded, 'by its address and params');
        $this->assertStringNotContainsString(self::TOKEN, $recorded, 'the recording never holds the key');
        $this->assertStringNotContainsString('Authorization', $recorded);

        $replay = LlmReplay::fromFiles([LlmRecorder::file($this->dir, 'ds1', 'run1')], LlmReplay::EXACT);
        ActiveLlmTape::swap($replay);
        $offline = new TapeTransport('none');
        [$deliver2, $again] = self::keeper();
        $tool = $this->tool($offline, $schema, [['api' => 'github', 'filters' => ['text' => 'pdf table', 'language' => ['python'], 'sort' => ['stars']]]]);
        $tool->step($tool->roots()[0], 1, $deliver2, $rig->events);
        $this->assertSame([], $offline->requests, 'answered from the recording');
        $this->assertSame(array_map(static fn($c) => $c['data'], $live->getArrayCopy()), array_map(static fn($c) => $c['data'], $again->getArrayCopy()));
    }

    public function test_a_youtube_search_pages_by_its_token_and_completes_each_page_by_one_batched_details_call(): void
    {
        $schema = SourcesMapperTest::CHANNELS;
        $rig = self::rig($schema);
        $http = new TapeTransport('youtube');
        $tool = $this->tool($http, $schema, [['api' => 'youtube', 'filters' => ['text' => 'home espresso']]]);
        $c = $tool->roots()[0];
        [$deliver, $kept] = self::keeper();
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame([Cursor::OPEN, 'CBQQAA', 2], [$c->state, $c->next, $c->page], 'the next page\'s token kept on the action');
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame(Cursor::EXHAUSTED, $c->state, 'no next token: its records end');
        $this->assertSame([TapeTransport::url('espresso-p1', 'youtube'), TapeTransport::url('channels-1', 'youtube'), TapeTransport::url('espresso-p2', 'youtube'),
            TapeTransport::url('channels-2', 'youtube')], array_map([TapeTransport::class, 'withoutKey'], array_column($http->requests, 'url')));
        foreach ($http->requests as $r) {
            $this->assertStringEndsWith('&key=' . self::YT_KEY, $r['url'], 'its key, as a param, on every call to its host');
            $this->assertStringStartsWith('https://www.googleapis.com/youtube/v3/', $r['url']);
        }
        $this->assertCount(23, $kept, '20 and 4, James Hoffmann\'s second listing not given twice by the action');
        $this->assertSame(['calls' => 4, 'records' => 24, 'candidates' => 23, 'rows' => 23, 'failures' => 0, 'total' => 1000000, 'details' => 2], $tool->trace()['youtube']);
        $byName = [];
        foreach ($kept as $k) { $byName[$k['data']['Channel']] = $k['data']; }
        $this->assertSame(['Channel' => 'Lance Hedrick', 'Channel link' => 'https://www.youtube.com/@lancehedrick', 'Subscribers' => '548000', 'Country' => 'United States'], $byName['Lance Hedrick']);
        $this->assertContains('YouTube gave 24 of its 1,000,000 records for text "home espresso", free and structured, each checked as any row', $rig->notices);
    }

    public function test_a_repository_s_latest_release_is_asked_one_by_one_only_when_a_column_takes_it_and_never_twice_in_a_pass(): void
    {
        $schema = SourcesMapperTest::LIBRARIES;
        $rig = self::rig($schema);
        // 18 of the first search's 30 releases were recorded; the others answer as unrecorded (404: no release).
        $http = (new TapeTransport('github'))->otherwise('#/releases/latest$#', new HttpResponse(404, '{"message":"Not Found"}'));
        $tool = $this->tool($http, $schema, [['api' => 'github', 'filters' => ['text' => 'pdf table', 'language' => ['python'], 'sort' => ['stars']]],
            ['api' => 'github', 'filters' => ['text' => 'pdf tables', 'language' => ['python'], 'sort' => ['stars']]]]);
        [$a, $b] = $tool->roots();
        [$deliver, $kept] = self::keeper();
        $tool->step($a, 1, $deliver, $rig->events);
        $this->assertCount(31, $http->requests, 'the search, then one release call a repository');
        $this->assertSame(['https://api.github.com/repos/datalab-to/surya/releases/latest', 'https://api.github.com/repos/jsvine/pdfplumber/releases/latest'],
            [$http->requests[1]['url'], $http->requests[2]['url']]);
        $this->assertCount(12, $http->unrecorded);
        $releases = array_values(array_filter(array_map(static fn($c) => $c['data']['Latest release'] ?? null, $kept->getArrayCopy())));
        $this->assertCount(12, $releases, 'the 12 of the 18 recorded that have a release; 6 have none (404)');
        $this->assertSame(['2026-11-13', '2026-11-21', '2019-01-17'], array_slice($releases, 0, 3));
        $this->assertSame([0.25], array_values(array_unique(array_slice($this->slept, 0, 5))), 'release calls spaced by their own interval');
        $this->assertSame([], array_filter($rig->notices, static fn(string $n): bool => str_contains($n, 'details')), 'a repository with no release is no failure');

        $before = count($http->requests);
        $tool->step($b, 1, $deliver, $rig->events);
        $this->assertSame(1 + 2, count($http->requests) - $before, 'the second search, and releases only for its 2 repositories the first did not give');
        $this->assertSame(['https://api.github.com/repos/docling-project/docling/releases/latest', 'https://api.github.com/repos/NanoNets/docstrange/releases/latest'],
            array_column(array_slice($http->requests, $before + 1), 'url'));
        foreach ($http->requests as $r) { $this->assertSame('Bearer ' . self::TOKEN, $r['headers']['Authorization']); }
    }

    public function test_details_an_api_refuses_are_not_asked_again_and_its_records_are_kept_without_them(): void
    {
        $schema = SourcesMapperTest::CHANNELS;
        $rig = self::rig($schema);
        $quota = (string) json_encode(TapeTransport::answer('quota-exceeded', 'youtube'));
        $http = new TapeTransport('youtube');
        $tool = $this->tool($http, $schema, [['api' => 'youtube', 'filters' => ['text' => 'home espresso']]]);
        $c = $tool->roots()[0];
        [$deliver, $kept] = self::keeper();
        // The search answers from its tape, the channels call is refused (a spent quota).
        $http->then(new HttpResponse(200, (string) json_encode(TapeTransport::answer('espresso-p1', 'youtube'))))->then(new HttpResponse(403, $quota));
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertCount(20, $kept, 'its records kept');
        $this->assertSame(['Channel' => 'James Hoffmann', 'Channel link' => 'https://www.youtube.com/channel/UCMb0O2CdPBNi-QqPk5T3gsQ'], $kept[0]['data']);
        $this->assertContains('YouTube refused its channel details: HTTP 403 (quotaExceeded: The request cannot be completed because you have exceeded your <a href="/youtube/v3/getting-started#quota">quota</a>.); its records are kept without them for the rest of the pass', $rig->notices);
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame([false], array_values(array_unique(array_map(static fn(array $r): bool => str_contains($r['url'], '/channels'), array_slice($http->requests, 2)))), 'not asked again');
    }

    public function test_a_detail_still_failing_after_its_retry_leaves_the_page_s_other_records_unasked(): void
    {
        $schema = SourcesMapperTest::LIBRARIES;
        $rig = self::rig($schema);
        $limited = (string) json_encode(TapeTransport::answer('rate-limited', 'github'));
        $http = (new TapeTransport('github'))->then(new HttpResponse(200, (string) json_encode(TapeTransport::answer('pdf-table-p1', 'github'))))
            ->then(new HttpResponse(403, $limited))->then(new HttpResponse(403, $limited));
        $tool = $this->tool($http, $schema, [['api' => 'github', 'filters' => ['text' => 'pdf table', 'language' => ['python'], 'sort' => ['stars']]]]);
        [$deliver, $kept] = self::keeper();
        $tool->step($tool->roots()[0], 1, $deliver, $rig->events);
        $this->assertCount(3, $http->requests, 'the search, a release call and its retry: no other release asked while GitHub limits the rate');
        $this->assertSame([10.0], array_values(array_filter($this->slept, static fn(float $s): bool => $s > 1)), 'its backoff once');
        $this->assertCount(30, $kept, 'the records kept without their release');
        $this->assertContains('GitHub\'s latest release details for page 1 could not be read (HTTP 403 (API rate limit exceeded for 203.0.113.10. (But here\'s the good news: Authenticated requests get a higher rate limit. Check out the documentation for more details.)), tried twice): the page\'s records are kept without them', $rig->notices);
    }

    public function test_an_error_that_repeats_the_address_never_carries_the_key_into_a_notice(): void
    {
        $schema = SourcesMapperTest::CHANNELS;
        $rig = self::rig($schema);
        $http = (new TapeTransport('youtube'))
            ->then(new \RuntimeException('HTTP GET failed for https://www.googleapis.com/youtube/v3/search?q=x&key=' . self::YT_KEY . ': timeout'))
            ->then(new \RuntimeException('HTTP GET failed for https://www.googleapis.com/youtube/v3/search?q=x&key=' . self::YT_KEY . ': timeout'));
        $tool = $this->tool($http, $schema, [['api' => 'youtube', 'filters' => ['text' => 'home espresso']]]);
        $c = $tool->roots()[0];
        [$deliver] = self::keeper();
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame('YouTube: HTTP GET failed for https://www.googleapis.com/youtube/v3/search?q=x&key=[key]: timeout', $c->lastError);
        $this->assertStringNotContainsString(self::YT_KEY, implode("\n", $rig->notices));
    }

    public function test_arxiv_pages_by_its_offset_spaced_three_seconds_apart(): void
    {
        $schema = SourcesMapperTest::PAPERS;
        $rig = self::rig($schema);
        $http = new TapeTransport('arxiv');
        $tool = $this->tool($http, $schema, [['api' => 'arxiv', 'filters' => ['phrase' => 'retrieval augmented generation', 'words' => 'question answering',
            'submitted' => ['from' => '2023-01-01', 'to' => '2025-12-31']]]]);
        $c = $tool->roots()[0];
        [$deliver, $kept] = self::keeper();
        $tool->step($c, 2, $deliver, $rig->events);
        $this->assertSame([TapeTransport::url('rag-qa-p1', 'arxiv'), TapeTransport::url('rag-qa-p2', 'arxiv')], array_column($http->requests, 'url'));
        $this->assertSame([3.0], $this->slept, 'its terms: one call every three seconds');
        $this->assertCount(100, $kept);
        $this->assertSame([Cursor::OPEN, 3], [$c->state, $c->page], '1,043 in all: more pages to read');
        $this->assertArrayNotHasKey('Authorization', $http->requests[0]['headers'], 'it takes no key');

        // A 500 with an error feed is tried once more, then said.
        $failing = (new TapeTransport('arxiv'))->then(new HttpResponse(500, TapeTransport::raw('server-error', 'arxiv')))->then(new HttpResponse(500, TapeTransport::raw('server-error', 'arxiv')));
        $tool = $this->tool($failing, $schema, [['api' => 'arxiv', 'filters' => ['category' => ['cs.CL']]]]);
        $c = $tool->roots()[0];
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame(1, $c->failures);
        $this->assertStringContainsString('arXiv\'s page 1 of category cs.CL could not be read (HTTP 500 (Error: The server encountered an internal error', implode("\n", $rig->notices));
    }

    public function test_without_its_key_an_api_is_offered_to_no_search_and_a_planned_action_on_it_is_not_read(): void
    {
        $body = ['data_apis' => [['api' => 'youtube', 'filters' => ['text' => 'home espresso'], 'label' => 'x', 'why' => 'w'],
            ['api' => 'arxiv', 'filters' => ['category' => ['cs.CL']], 'label' => 'x', 'why' => 'w']]];
        $this->assertSame(['youtube', 'arxiv'], array_column(DataApiTool::planned($body), 'api'));
        putenv('SJ_YOUTUBE_API_KEY');
        $this->assertSame(['arxiv'], array_column(DataApiTool::planned($body), 'api'), 'the key gone: its action is left');
    }
}
