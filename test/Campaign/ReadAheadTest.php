<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\CampaignOrchestrator;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport, ParallelTransport, RetryingTransport};
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Read\{RecipeFieldMapper, UjeebuPageReader};
use App\Lib\Harvester\{Row, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Store\{ArrayRunRecorder, InMemoryRowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The parked change parallel_reads through a whole pass: a listing page's rows' detail pages are
 * read side by side, then the rows are enriched one by one as before. The rows, their values, the
 * Log and the pages paid for are the same with it on and off; only how many pages are out at once
 * differs. The credit cap and the row target bound what is read ahead.
 */
final class ReadAheadTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void { $this->clearSwitches(); }

    protected function tearDown(): void { $this->restoreSwitches(); }

    /** A transport answering the search, the listing and each row's detail page (its phone), side by side when asked. */
    private function transport(): object
    {
        return new class implements HttpTransport, ParallelTransport {
            public int $most = 0;
            /** @var list<string> */
            public array $scrapes = [];
            public function get(string $url, array $headers = []): HttpResponse
            {
                if (str_contains($url, '/serp')) {
                    return new HttpResponse(200, json_encode(['organic_results' => [['title' => 'Dir', 'link' => 'https://dir.test/d', 'position' => 1]]]), ['Ujb-credits' => '5']);
                }
                if (str_contains($url, '/markdown')) {
                    return new HttpResponse(200, json_encode(['markdown' => "- Clinic A | 1 Main St\n- Clinic B | 2 Oak Ave\n- Clinic C | 3 Elm Rd\n- Clinic D | 4 Pine Ln"]), ['Ujb-credits' => '10']);
                }
                $this->scrapes[] = $url;
                preg_match('#dir\.test%2F(\w)#', $url, $m);
                $n = ['a' => '1', 'b' => '2', 'c' => '3', 'd' => '4'][$m[1] ?? 'a'] ?? '9';
                return new HttpResponse(200, '<ul itemprop="telephone"><li><a href="tel:+1512555000' . $n . '">call</a></li></ul>' . str_repeat(' ', 10), ['Ujb-credits' => '5']);
            }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url, $headers); }
            public function getEach(array $requests, int $max, callable $gate, callable $done, ?callable $stop = null): void
            {
                $next = 0;
                $out = [];
                while ($next < count($requests) || $out !== []) {
                    while (!($stop !== null && $stop()) && $next < count($requests) && count($out) < $max) {
                        $w = $gate($next);
                        if ($w < 0) { $next++; continue; }
                        if ($w > 0) { break; }
                        $out[] = $next++;
                        $this->most = max($this->most, count($out));
                    }
                    if ($out === []) { break; }
                    $i = array_shift($out);
                    $done($i, $this->get($requests[$i]['url']));
                }
            }
        };
    }

    /** @return array{0: array<string, string>, 1: list<string>, 2: object, 3: CostMeter} the rows' phones by name, the Log's enrichment lines, the transport, the meter */
    private function pass(int $maxCredits = 100000, int $targetRows = 0): array
    {
        $http = $this->transport();
        $meter = new CostMeter();
        $uj = new UjeebuProvider(new RetryingTransport($http, static function (float $s): void {}, 3, 0.0), $meter, 'ujeebu-test', 'http://gw.test', 'ApiKey', 'K', 0.0);
        $entries = [];
        foreach (['A' => 'Main St', 'B' => 'Oak Ave', 'C' => 'Elm Rd', 'D' => 'Pine Ln'] as $k => $street) {
            $entries[] = ['name' => "Clinic $k", 'address' => '1 ' . $street, 'url' => 'https://dir.test/' . strtolower($k)];
        }
        $config = JobConfig::fromArray([
            'objective' => 'Find clinics',
            'schema' => [
                ['name' => 'name', 'type' => 'string', 'required' => true, 'priority' => 'high'],
                ['name' => 'phone', 'type' => 'phone', 'required' => false, 'priority' => 'high', 'role' => 'contact'],
                ['name' => 'address', 'type' => 'string', 'required' => false, 'priority' => 'med'],
                ['name' => 'url', 'type' => 'string', 'required' => false, 'priority' => 'low'],
            ],
            'dedup_key' => ['name'],
            'budget' => ['max_credits' => $maxCredits, 'max_iterations' => 1, 'target_rows' => $targetRows],
        ]);
        $reader = new UjeebuPageReader($uj, null, new LlmExtractor((new FakeLlm())->pushExtract(['rows' => $entries]), 'm'), new RecipeFieldMapper(null, 'm', null));
        $log = [];
        $orch = new CampaignOrchestrator(new Discoverer($uj, $reader), new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'),
            new RowEnricher($uj), new CampaignEvaluator(new FakeLlm(), 'm'), $sink = new InMemoryRowSink(), new ArrayRunRecorder(), $meter, $config);
        $orch->onActivity(function (array $a) use (&$log): void { if (str_starts_with((string) $a['activity'], 'enriching')) { $log[] = $a['activity']; } });
        $orch->run(Plan::fromArray(['seed_queries' => ['clinic directory']]), 'clinics');
        $phones = [];
        foreach ($sink->rows as $row) { $phones[(string) $row->data['name']] = (string) ($row->data['phone'] ?? ''); }
        ksort($phones);
        return [$phones, $log, $http, $meter];
    }

    public function test_on_the_rows_values_log_and_pages_paid_for_are_as_off_with_the_pages_read_side_by_side(): void
    {
        [$offPhones, $offLog, $offHttp, $offMeter] = $this->pass();
        putenv('SJ_PARKED_ON=parallel_reads');
        [$onPhones, $onLog, $onHttp, $onMeter] = $this->pass();

        $this->assertSame(['Clinic A' => '+15125550001', 'Clinic B' => '+15125550002', 'Clinic C' => '+15125550003', 'Clinic D' => '+15125550004'], $offPhones);
        $this->assertSame($offPhones, $onPhones, 'the same values');
        $this->assertSame(['enriching: Clinic A', 'enriching: Clinic B', 'enriching: Clinic C', 'enriching: Clinic D'], $offLog);
        $this->assertSame($offLog, $onLog, 'the same Log, in the same order');
        $this->assertCount(4, $onHttp->scrapes, 'each page paid for once');
        $this->assertSame($offMeter->total(), $onMeter->total(), 'the same credits');
        $this->assertSame(0, $offHttp->most, 'off: one at a time');
        $this->assertSame(4, $onHttp->most, 'on: side by side');
    }

    public function test_the_credit_cap_and_the_row_target_bound_what_is_read_ahead(): void
    {
        putenv('SJ_PARKED_ON=parallel_reads');
        // 5 (search) + 10 (listing) = 15 spent: 20 left covers no detail page at its worst price, so none is read ahead,
        // and the rows are enriched one at a time until the cap stops them, as off.
        [, , $http] = $this->pass(35);
        $this->assertSame(0, $http->most, 'nothing read ahead past what the cap covers');

        [$phones, , $http] = $this->pass(100000, 2);
        $this->assertLessThanOrEqual(2, $http->most, 'never more pages ahead than the rows the pass still needs');
        $this->assertSame(2, count(array_filter($phones)), 'the target met, as off');
    }

    public function test_a_page_read_ahead_that_failed_is_read_by_its_row_and_one_no_row_took_is_saved(): void
    {
        $dir = sys_get_temp_dir() . '/sj_readahead_' . bin2hex(random_bytes(4));
        $cache = new \App\Lib\Harvester\Read\PageCache($dir);
        $calls = [];
        $scraper = new class($calls) implements \App\Lib\Harvester\Provider\ScrapeProvider, \App\Lib\Harvester\Provider\ParallelScrape {
            public function __construct(public array $calls) {}
            public function fetch(string $url, array $opts = []): string { $this->calls[] = "one:$url"; return '<a href="tel:+15125550009">c</a>' . str_repeat(' ', 10); }
            public function fetchEach(array $requests, int $max, callable $done, ?callable $stop = null): bool
            {
                foreach ($requests as $i => $r) {
                    $this->calls[] = 'side:' . $r['url'];
                    $done($i, str_ends_with($r['url'], '/b') ? null
                        : '<html><body><a href="tel:+1512555000' . $i . '">c</a>' . str_repeat('<p>The clinic, its team, its hours and how to find it.</p>', 40) . '</body></html>');
                }
                return true;
            }
        };
        $e = new RowEnricher($scraper);
        $e->useCache($cache);
        $phone = [new Field(name: 'phone', type: 'phone', role: 'contact')];
        $row = static fn(string $k): Row => new Row(data: ['name' => $k], provenance: ['url' => 'https://dir.test/list', 'detail_url' => "https://dir.test/$k"], missingFields: ['phone']);
        $done = new Row(data: ['name' => 'z', 'phone' => '+15125559999'], provenance: ['detail_url' => 'https://dir.test/z']);

        $this->assertNull($e->plannedFetch($done, $phone), 'nothing missing: nothing to read');
        $this->assertSame(2, $e->prefetch([$row('a'), $row('b'), $row('c'), $done], $phone), 'a and c read ahead, b failed');
        $this->assertSame('+15125550000', $e->enrich($row('a'), $phone)->data['phone'] ?? null);
        $this->assertSame('+15125550009', $e->enrich($row('b'), $phone)->data['phone'] ?? null, 'the failed one read again by its row');
        $e->settlePrefetched();
        $this->assertNotNull($cache->get('https://dir.test/c', RowEnricher::CACHE_MODE), 'paid for, no row took it: saved');
        $this->assertSame(['side:https://dir.test/a', 'side:https://dir.test/b', 'side:https://dir.test/c', 'one:https://dir.test/b'], $scraper->calls);
        $this->assertSame(0, $e->prefetch([$row('c')], $phone), 'saved already: nothing to read');
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { @unlink($f); } }
        @rmdir($dir);
    }

    /**
     * A1's rules through the read ahead: the site's own 4xx answer to a page read ahead is final (its row never reads it
     * again, nor does a later row this pass); a refusal (403) gets the one step up the one-at-a-time read would send, never
     * the same request again; a failure that names no site answer (a timeout) is read again by its row, as before.
     */
    public function test_a_4xx_read_ahead_is_final_for_its_row_and_a_refusal_gets_only_its_step_up(): void
    {
        $inner = new class implements \App\Lib\Harvester\Provider\ScrapeProvider, \App\Lib\Harvester\Provider\ParallelScrape {
            /** @var list<string> */
            public array $calls = [];
            public function fetch(string $url, array $opts = []): string
            {
                $stepped = !empty($opts['auto_proxy']) || !empty($opts['premium_proxy']);
                $this->calls[] = 'one:' . $url . ($stepped ? ' stepped up' : '');
                if (str_ends_with($url, '/forbidden') && !$stepped) { throw new \RuntimeException('Ujeebu /scrape returned HTTP 400: {"error_code": 403}'); }
                return '<a href="tel:+15125550007">call</a>' . str_repeat(' ', 10);
            }
            public function fetchEach(array $requests, int $max, callable $done, ?callable $stop = null): bool
            {
                foreach ($requests as $i => $r) {
                    $this->calls[] = 'side:' . $r['url'];
                    $error = match (true) {
                        str_ends_with($r['url'], '/gone') => 'Ujeebu /scrape returned HTTP 400: {"error": "Invalid status code from URL: 404"}',
                        str_ends_with($r['url'], '/forbidden') => 'Ujeebu /scrape returned HTTP 400: {"error_code": 403}',
                        default => 'HTTP GET failed for https://api.test/scrape: Operation timed out',
                    };
                    $done($i, null, $error);
                }
                return true;
            }
        };
        $ladder = [['auto_proxy' => 1], ['auto_proxy' => 1, 'premium_proxy' => 1]];
        $e = new RowEnricher(new \App\Lib\Harvester\Provider\EscalatingScrapeProvider(new \App\Lib\Harvester\Provider\FallbackScrapeProvider([$inner]), $ladder));
        $phone = [new Field(name: 'phone', type: 'phone', role: 'contact')];
        $row = static fn(string $k): Row => new Row(data: ['name' => $k], provenance: ['url' => 'https://dir.test/list', 'detail_url' => "https://dir.test/$k"], missingFields: ['phone']);

        $e->prefetch([$row('gone'), $row('forbidden'), $row('slow')], $phone);
        $this->assertNull($e->enrich($row('gone'), $phone)->data['phone'] ?? null, 'final: not read again');
        $this->assertSame('+15125550007', $e->enrich($row('forbidden'), $phone)->data['phone'] ?? null, 'its one step up');
        $this->assertSame('+15125550007', $e->enrich($row('slow'), $phone)->data['phone'] ?? null, 'a timeout is read again, as one at a time');
        $this->assertNull($e->enrich($row('gone'), $phone)->data['phone'] ?? null);
        $this->assertSame([
            'side:https://dir.test/gone', 'side:https://dir.test/forbidden', 'side:https://dir.test/slow',
            'one:https://dir.test/forbidden stepped up',   // never the base request again
            'one:https://dir.test/slow',
        ], $inner->calls);
    }

    public function test_a_refusal_ahead_whose_step_up_is_refused_too_is_final_for_the_pass(): void
    {
        $inner = new class implements \App\Lib\Harvester\Provider\ScrapeProvider, \App\Lib\Harvester\Provider\ParallelScrape {
            public int $one = 0;
            public function fetch(string $url, array $opts = []): string { $this->one++; throw new \RuntimeException('Ujeebu /scrape returned HTTP 400: {"error_code": 403}'); }
            public function fetchEach(array $requests, int $max, callable $done, ?callable $stop = null): bool
            {
                foreach ($requests as $i => $r) { $done($i, null, 'Ujeebu /scrape returned HTTP 400: {"error_code": 403}'); }
                return true;
            }
        };
        $e = new RowEnricher(new \App\Lib\Harvester\Provider\EscalatingScrapeProvider($inner, [['auto_proxy' => 1], ['auto_proxy' => 1, 'premium_proxy' => 1]]));
        $phone = [new Field(name: 'phone', type: 'phone', role: 'contact')];
        $row = static fn(string $k): Row => new Row(data: ['name' => $k], provenance: ['url' => 'https://dir.test/list', 'detail_url' => "https://dir.test/$k"], missingFields: ['phone']);
        $e->prefetch([$row('a'), $row('b')], $phone);
        $e->enrich($row('a'), $phone);
        $e->enrich($row('a'), $phone);
        $this->assertSame(1, $inner->one, 'one step up, then final for the pass');
    }
}
