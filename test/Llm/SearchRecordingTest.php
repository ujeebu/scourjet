<?php
namespace App\Test\Llm;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{ArrayHttpTransport, HttpResponse, HttpTransport};
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmRecorder, LlmReplay, SearchCall, SearchReplayMiss};
use App\Lib\Harvester\Provider\{SerperProvider, UjeebuProvider};
use PHPUnit\Framework\TestCase;

/**
 * A run's recording also holds every search-provider answer (Ujeebu /serp of every type and
 * /serp/resolve, Serper) and the state a pass started from; a replay serves the answers back by
 * request, without the transport, and a search it does not hold fails loudly.
 */
final class SearchRecordingTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_searchrec_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function recorder(): LlmRecorder
    {
        return LlmRecorder::open($this->dir, 'ds1', 'run1', 10 * 1048576, 90, 2048 * 1048576);
    }

    private static function ujeebu(HttpTransport $http, CostMeter $meter): UjeebuProvider
    {
        return new UjeebuProvider($http, $meter, 'ujeebu-prod', 'http://gw.test', 'ApiKey', 'KEY-secret-0123456789', 1.0);
    }

    /** A transport that must not be reached. */
    private static function nowhere(): HttpTransport
    {
        return new class implements HttpTransport {
            public function get(string $url, array $headers = []): HttpResponse { throw new \LogicException("the replay reached the network: $url"); }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { throw new \LogicException("the replay reached the network: $url"); }
        };
    }

    public function test_searches_and_their_resolve_are_recorded_and_replayed_without_the_transport(): void
    {
        $http = (new ArrayHttpTransport())
            ->on('/serp/resolve', new HttpResponse(200, json_encode(['organic_results' => [['title' => 'A', 'link' => 'https://a.test/list', 'position' => 1]]])))
            ->on('search_type=maps', new HttpResponse(200, json_encode(['results' => [['title' => 'Dr. Amal', 'phone' => '+212 537 000 001', 'cid' => '42']]]), ['Ujb-credits' => '25']))
            ->on('/serp', new HttpResponse(200, json_encode(['organic_results' => [['title' => 'A', 'link' => 'https://www.google.com/url?q=https://a.test/list', 'position' => 1]]]), ['Ujb-credits' => '10']));
        $rec = $this->recorder();
        ActiveLlmTape::swap($rec);
        $meter = new CostMeter();
        $p = self::ujeebu($http, $meter);
        $live = [$p->search('dentists rabat'), $p->search('dentists rabat', ['search_type' => 'maps'])];
        ActiveLlmTape::swap(null);
        $this->assertSame('https://a.test/list', $live[0][0]['link']);

        $replay = LlmReplay::fromFiles([$rec->path()]);
        ActiveLlmTape::swap($replay);
        $meter2 = new CostMeter();
        $p2 = self::ujeebu(self::nowhere(), $meter2);
        $again = [$p2->search('dentists rabat'), $p2->search('dentists rabat', ['search_type' => 'maps'])];

        $this->assertSame($live, $again);
        $this->assertSame($meter->total(), $meter2->total(), 'the recorded credits are metered again');
        $s = $replay->stats()['search'];
        $this->assertSame(3, $s['answered'], 'the web search, its resolve and the maps search');
        $this->assertSame(0, $s['misses']);

        $entries = array_values(array_filter(LlmReplay::read($rec->path()), static fn(array $e): bool => ($e['type'] ?? '') === 'search'));
        $this->assertSame(['/serp', '/serp/resolve', '/serp'], array_column($entries, 'path'));
        $this->assertSame(10, $entries[0]['response']['credits']);
        $this->assertSame('A', $entries[0]['response']['parsed']['organic_results'][0]['title']);
        $this->assertSame(64, strlen($entries[0]['key']));
    }

    public function test_a_search_not_in_the_recording_fails_loudly_and_is_counted(): void
    {
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, json_encode(['organic_results' => []])));
        $rec = $this->recorder();
        ActiveLlmTape::swap($rec);
        self::ujeebu($http, new CostMeter())->search('dentists rabat');
        $replay = LlmReplay::fromFiles([$rec->path()]);
        ActiveLlmTape::swap($replay);
        try {
            self::ujeebu(self::nowhere(), new CostMeter())->search('dentists fes');
            $this->fail('a search miss must throw');
        } catch (SearchReplayMiss $e) {
            $this->assertStringContainsString('/serp', $e->getMessage());
        }
        $s = $replay->stats()['search'];
        $this->assertSame(1, $s['misses']);
        $this->assertSame(['/serp' => 1], $s['missed_by_path']);
        $this->assertSame(['/serp' => 1], $s['unused_by_path']);
    }

    public function test_a_search_asked_with_other_parameters_is_answered_by_its_words_and_type_and_counted_apart(): void
    {
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(200, json_encode(['organic_results' => [['title' => 'A', 'link' => 'https://a.test/list', 'position' => 1]]])));
        $rec = $this->recorder();
        ActiveLlmTape::swap($rec);
        $live = self::ujeebu($http, new CostMeter())->search('dentists rabat', ['lang' => 'fr']);

        $strict = LlmReplay::fromFiles([$rec->path()], LlmReplay::EXACT);
        ActiveLlmTape::swap($strict);
        try {
            self::ujeebu(self::nowhere(), new CostMeter())->search('dentists rabat', ['lang' => 'fr', 'device' => 'mobile']);
            $this->fail('exact mode never falls back');
        } catch (SearchReplayMiss) {
        }

        $replay = LlmReplay::fromFiles([$rec->path()], LlmReplay::CONTENT);
        ActiveLlmTape::swap($replay);
        $this->assertSame($live, self::ujeebu(self::nowhere(), new CostMeter())->search('dentists rabat', ['lang' => 'fr', 'device' => 'mobile']));
        try {
            self::ujeebu(self::nowhere(), new CostMeter())->search('dentists rabat', ['search_type' => 'maps']);
            $this->fail('another search type is another search');
        } catch (SearchReplayMiss) {
        }
        $s = $replay->stats()['search'];
        $this->assertSame(1, $s['answered_query']);
        $this->assertSame(0, $s['answered_exact']);
        $this->assertSame(1, $s['misses']);
    }

    public function test_the_key_is_the_normalised_request_and_no_key_or_header_is_stored(): void
    {
        $http = (new ArrayHttpTransport())
            ->on('/serp', new HttpResponse(200, json_encode(['organic_results' => []])))
            ->on('google.serper.dev', new HttpResponse(200, json_encode(['organic' => [['title' => 'S', 'link' => 'https://s.test/', 'position' => 1]]])));
        $rec = $this->recorder();
        ActiveLlmTape::swap($rec);
        self::ujeebu($http, new CostMeter())->search('dentists rabat', ['lang' => 'fr', 'location' => 'Morocco']);
        $serper = (new SerperProvider($http, new CostMeter(), 'serper', 'serper-secret-0123456789'))->search('dentists rabat');
        $raw = (string) gzdecode((string) file_get_contents($rec->path()));
        $this->assertStringNotContainsString('KEY-secret-0123456789', implode('', array_map('json_encode', LlmReplay::read($rec->path()))));
        $this->assertStringNotContainsString('serper-secret-0123456789', implode('', array_map('json_encode', LlmReplay::read($rec->path()))));
        $this->assertStringNotContainsString('X-API-KEY', implode('', array_map('json_encode', LlmReplay::read($rec->path()))));

        // The same request with its parameters in another order is the same key.
        ActiveLlmTape::swap(LlmReplay::fromFiles([$rec->path()]));
        $this->assertSame([], self::ujeebu(self::nowhere(), new CostMeter())->search('dentists rabat', ['location' => 'Morocco', 'lang' => 'fr']));
        $this->assertSame($serper, (new SerperProvider(self::nowhere(), new CostMeter(), 'serper', 'another-key'))->search('dentists rabat'));
    }

    public function test_a_resolve_body_is_keyed_and_kept_whole(): void
    {
        $a = new SearchCall('ujeebu-prod', 'POST', '/serp/resolve', [], json_encode(['token' => 'pending-1', 'organic_results' => []]));
        $b = new SearchCall('ujeebu-prod', 'POST', '/serp/resolve', [], json_encode(['organic_results' => [], 'token' => 'pending-2']));
        $this->assertNotSame($a->key(), $b->key(), 'two pending answers are two requests');
        $this->assertSame(['token' => 'pending-1', 'organic_results' => []], $a->body());
        $c = new SearchCall('ujeebu-prod', 'GET', '/serp', ['search' => 'x', 'api_key' => 'k1', 'key' => 'k2', 'page' => 2]);
        $this->assertSame(['search' => 'x', 'page' => 2], $c->params(), 'only the known credential parameters are left out');
    }

    public function test_a_failed_search_fails_the_same_way_in_the_replay(): void
    {
        $http = (new ArrayHttpTransport())->on('/serp', new HttpResponse(500, 'upstream down'));
        $rec = $this->recorder();
        ActiveLlmTape::swap($rec);
        try { self::ujeebu($http, new CostMeter())->search('dentists rabat'); $this->fail('a 500 throws'); } catch (\RuntimeException $live) {}
        ActiveLlmTape::swap(LlmReplay::fromFiles([$rec->path()]));
        try {
            self::ujeebu(self::nowhere(), new CostMeter())->search('dentists rabat');
            $this->fail('the replayed 500 throws');
        } catch (SearchReplayMiss) {
            $this->fail('a recorded answer is not a miss');
        } catch (\RuntimeException $e) {
            $this->assertSame($live->getMessage(), $e->getMessage());
        }
    }

    public function test_the_state_a_pass_started_from_is_recorded_and_read_back(): void
    {
        $rec = $this->recorder();
        $rec->state(['host_knowledge' => ['a.test' => ['detail' => ['phone']]], 'steering' => ['guidance' => 'only dentists'], 'frontier' => ['cursors' => []]]);
        $states = LlmReplay::fromFiles([$rec->path()])->states();
        $this->assertCount(1, $states);
        $this->assertSame(['guidance' => 'only dentists'], $states[0]['steering']);
        $this->assertSame(['a.test' => ['detail' => ['phone']]], $states[0]['host_knowledge']);
    }
}
