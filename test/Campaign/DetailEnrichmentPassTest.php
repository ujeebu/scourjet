<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\CampaignOrchestrator;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport, RetryingTransport};
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Read\{RecipeFieldMapper, UjeebuPageReader};
use App\Lib\Harvester\{RowEnricher, RowNormalizer};
use App\Lib\Harvester\Store\{ArrayRunRecorder, InMemoryRowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A whole pass's enrichment: a listing page's rows are enriched one by one, in their order, each
 * from its own detail page, read once and paid for once.
 */
final class DetailEnrichmentPassTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void { $this->clearSwitches(); }

    protected function tearDown(): void { $this->restoreSwitches(); }

    /** A transport answering the search, the listing and each row's detail page (its phone). */
    private function transport(): object
    {
        return new class implements HttpTransport {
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
        };
    }

    /** @return array{0: array<string, string>, 1: list<string>, 2: object, 3: CostMeter} the rows' phones by name, the Log's enrichment lines, the transport, the meter */
    private function pass(): array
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
            'budget' => ['max_credits' => 100000, 'max_iterations' => 1, 'target_rows' => 0],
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

    public function test_the_rows_are_enriched_one_by_one_in_their_order_each_page_paid_for_once(): void
    {
        [$phones, $log, $http] = $this->pass();

        $this->assertSame(['Clinic A' => '+15125550001', 'Clinic B' => '+15125550002', 'Clinic C' => '+15125550003', 'Clinic D' => '+15125550004'], $phones);
        $this->assertSame(['enriching: Clinic A', 'enriching: Clinic B', 'enriching: Clinic C', 'enriching: Clinic D'], $log);
        $this->assertCount(4, $http->scrapes, 'each page paid for once');
    }
}
