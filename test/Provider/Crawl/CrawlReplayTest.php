<?php
namespace App\Test\Provider\Crawl;

use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmRecorder, LlmReplay, SearchReplayMiss};
use App\Lib\Harvester\Provider\Crawl\{CrawlAccess, CrawlRequest, CrawlTransport, TapedCrawlTransport, UjeebuCrawlClient};
use App\Lib\Harvester\Service\EngineRunExecutor;
use PHPUnit\Framework\TestCase;

/**
 * Crawl answers in a run's recording, so a replay is exact: live, every crawl call is kept with
 * the run's recording (as a search's answer is); a replay answers it from there in the run's order
 * and never reaches the network; a recording made without the crawl tool never has it used in its
 * replay, so a frozen search replays the same with the parked switch on as with it off.
 */
final class CrawlReplayTest extends TestCase
{
    private string $dir = '';
    private string|false $parked = false;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_crawlreplay_' . getmypid() . '_' . bin2hex(random_bytes(3));
        mkdir($this->dir, 0777, true);
        $this->parked = getenv(\App\Lib\Harvester\Parked::ENV);
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
        putenv($this->parked === false ? \App\Lib\Harvester\Parked::ENV : \App\Lib\Harvester\Parked::ENV . '=' . $this->parked);
        if ($this->dir !== '' && str_starts_with($this->dir, sys_get_temp_dir() . '/sj_crawlreplay_')) { exec('rm -rf ' . escapeshellarg($this->dir)); }
    }

    private static function client(CrawlTransport $http): UjeebuCrawlClient
    {
        return new UjeebuCrawlClient(new TapedCrawlTransport($http), 'https://api.example.test', 'KEY', 'ApiKey', new CrawlAccess());
    }

    /** One job: quote, start, two page lists (one still running), its status. @return list<mixed> what the client read */
    private static function job(UjeebuCrawlClient $c): array
    {
        $req = new CrawlRequest(['https://books.example.test/'], maxPages: 3, maxCredits: 30, filter: 'raw');
        $out = [$c->quote($req)->creditsCeiling, $c->start($req, 'sj-key-00000001')->jobId];
        $out[] = array_map(static fn($p): string => $p->state, $c->pages('c_note0001', 0, 50)->pages);
        $out[] = array_map(static fn($p): string => $p->state, $c->pages('c_note0001', 0, 50)->pages);
        $out[] = $c->status('c_note0001')->creditsUsed;
        return $out;
    }

    public function test_a_recorded_crawl_replays_from_the_recording_in_the_run_s_order_and_never_reaches_out(): void
    {
        $live = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', 'note/quote')
            ->on('POST', '/crawl', 'note/start')
            ->on('GET', '/crawl/c_note0001/pages', 'note/pages_running')
            ->on('GET', '/crawl/c_note0001/pages', 'note/pages_1')
            ->on('GET', '/crawl/c_note0001', 'note/status_completed');
        $rec = LlmRecorder::open($this->dir, 'ds1', 'run1', 10 << 20, 90, 100 << 20);
        ActiveLlmTape::swap($rec);
        $rec->state(['search_id' => 's1', 'crawl_tool' => true]);
        $wanted = self::job(self::client($live));
        ActiveLlmTape::swap(null);
        $this->assertCount(5, $live->sent);
        $raw = (string) gzdecode((string) file_get_contents(LlmRecorder::file($this->dir, 'ds1', 'run1')));
        $this->assertStringNotContainsString('KEY', str_replace(['"key"', 'Idempotency'], '', $raw), 'no header, no key in the recording');
        $this->assertStringNotContainsString('sj-key-00000001', $raw, 'the idempotency key travels in a header: not kept');

        $replay = LlmReplay::fromFiles([LlmRecorder::file($this->dir, 'ds1', 'run1')], LlmReplay::EXACT);
        ActiveLlmTape::swap($replay);
        $offline = new class implements CrawlTransport {
            public int $calls = 0;
            public function send(string $method, string $url, array $headers = [], string $body = ''): HttpResponse { $this->calls++; throw new \RuntimeException('network'); }
        };
        $this->assertSame($wanted, self::job(self::client($offline)), 'the same answers, in the order the run got them');
        $this->assertSame(0, $offline->calls, 'never reached the network');
        $this->assertSame(5, $replay->stats()['search']['answered_exact']);
        $this->assertSame(0, $replay->stats()['search']['misses']);

        // A crawl call the run never made is a miss, never a call out.
        try {
            self::client($offline)->status('c_other');
            $this->fail('a miss');
        } catch (\App\Lib\Harvester\Provider\Crawl\CrawlError $e) {
            $this->assertSame(0, $offline->calls);
        }
        $this->assertSame(1, $replay->stats()['search']['misses']);
    }

    public function test_the_crawl_tool_is_used_live_with_the_switch_on_and_in_a_replay_only_of_a_recording_made_with_it(): void
    {
        // Off (SJ_PARKED_OFF): never, whatever parked.json says (on since 2026-11-23).
        putenv(\App\Lib\Harvester\Parked::ENV . '=');
        putenv(\App\Lib\Harvester\Parked::OFF_ENV . '=crawl_tool');
        $this->assertFalse(EngineRunExecutor::crawlOn(null, true), 'switched off');
        putenv(\App\Lib\Harvester\Parked::OFF_ENV . '=');
        putenv(\App\Lib\Harvester\Parked::ENV . '=crawl_tool');
        $this->assertTrue(EngineRunExecutor::crawlOn(null, true), 'live, switch on');
        $this->assertFalse(EngineRunExecutor::crawlOn(null, false), 'a process with no network (run 3\'s stand-in replay, no recording): never');
        $rec = LlmRecorder::open($this->dir, 'ds1', 'live', 10 << 20, 90, 100 << 20);
        $this->assertTrue(EngineRunExecutor::crawlOn($rec, true), 'recording a live pass');

        // A frozen search recorded before the switch existed: its passes' states say nothing of it.
        $old = LlmRecorder::open($this->dir, 'ds1', 'old', 10 << 20, 90, 100 << 20);
        $old->state(['search_id' => 's1', 'host_knowledge' => []]);
        $this->assertFalse(EngineRunExecutor::crawlOn(LlmReplay::fromFiles([LlmRecorder::file($this->dir, 'ds1', 'old')])),
            'replayed with the switch on, it never reaches for crawl answers it does not hold: exact as with the switch off');
        $new = LlmRecorder::open($this->dir, 'ds1', 'new', 10 << 20, 90, 100 << 20);
        $new->state(['search_id' => 's1', 'crawl_tool' => true]);
        $this->assertTrue(EngineRunExecutor::crawlOn(LlmReplay::fromFiles([LlmRecorder::file($this->dir, 'ds1', 'new')]), false), 'its answers are in the recording: no network needed');
        putenv(\App\Lib\Harvester\Parked::ENV . '=');
        putenv(\App\Lib\Harvester\Parked::OFF_ENV . '=crawl_tool');
        $this->assertFalse(EngineRunExecutor::crawlOn(LlmReplay::fromFiles([LlmRecorder::file($this->dir, 'ds1', 'new')])), 'switch off: never, whatever the recording');
        putenv(\App\Lib\Harvester\Parked::OFF_ENV . '=');
        // The app's own no-network guard, which the phpunit run turns on (only it sets it: NoNetworkCoverageTest): no live
        // crawl, and a recording with its answers still replays.
        if (\App\Lib\Net\NoNetwork::active()) {
            $this->assertFalse(EngineRunExecutor::crawlOn(null), 'no network: no live crawl');
            $this->assertTrue(EngineRunExecutor::crawlOn(LlmReplay::fromFiles([LlmRecorder::file($this->dir, 'ds1', 'new')])), 'its answers are in the recording');
        }
    }

    public function test_the_request_s_own_words_are_its_subject_and_place_folded_as_an_address_writes_them(): void
    {
        $c = \App\Lib\Harvester\JobConfig::fromArray(['objective' => 'Cabinets d\'expertise comptable à Lyon', 'schema' => [['name' => 'name', 'type' => 'string']],
            'sources' => ['terms' => [['language' => 'fr', 'subject' => ['expertise comptable']], ['language' => 'en', 'subject' => ['accounting']]], 'serp_location' => 'Lyon, Auvergne-Rhône-Alpes, France']]);
        $this->assertSame(['expertise', 'comptable', 'accounting', 'lyon', 'auvergne', 'rhone', 'alpes', 'france'], EngineRunExecutor::requestWords($c));
        $bare = \App\Lib\Harvester\JobConfig::fromArray(['objective' => 'Tech conferences in 2027', 'schema' => [['name' => 'name', 'type' => 'string']]]);
        $this->assertSame(['tech', 'conferences', '2027'], EngineRunExecutor::requestWords($bare), 'no terms, no place: the request\'s own words, and its year');
        $this->assertSame(['conference', 'edge', 'and', 'distributed', 'copenhagen', 'denmark', 'jan', '2027'],
            \App\Lib\Harvester\Campaign\CrawlTool::urlWords('https://x.test/conference/edge-ai-and-distributed-copenhagen-denmark-jan-2027-3191304'), 'an id is no word; a year is');
    }
}
