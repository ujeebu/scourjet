<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{DataApis, DataApiTool};
use App\Lib\Engine\EngineChoice;
use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{EngineRunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Store\{ArrayRunRecorder, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Production\TempDir;
use App\Test\Support\{CommittedSwitches, FakePageReader};
use PHPUnit\Framework\TestCase;

/**
 * A data API's rows as a search stores them (the parked data_apis): a v2 pass of a plan that asks TED, on its recorded answers,
 * stores each kept notice as a row whose every value's source is the record (its API and id, the record's fields it came from,
 * the record's own writing of it), the record as used kept with the row (its source), its own page the row's link and source,
 * never read; the pass's trace says what the API gave. This is what the evidence gate checks a value against.
 */
final class DataApiStoredRowsTest extends TestCase
{
    use CommittedSwitches;

    private string $dir;

    protected function setUp(): void
    {
        $this->clearSwitches();
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $this->dir = TempDir::make('sj_dataapi_rows_');
    }

    protected function tearDown(): void
    {
        TempDir::remove($this->dir, 'sj_dataapi_rows_');
        $this->restoreSwitches();
    }

    /** @return array{RunService, string} */
    private function ready(array $body): array
    {
        $exec = new class($body) extends EngineRunExecutor {
            public function __construct(private array $body) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
                $pager = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                $reader = new FakePageReader(static fn(string $url): array => FakePageReader::page([]));
                $meter = new CostMeter();
                $orch = new CampaignOrchestrator(new Discoverer($serp, $reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                    new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), $meter, $config);
                $orch->gapFillShare(0.0);
                $orch->useDataApis(DataApiTool::forPass($this->body, new TapeTransport(), $config->schema(), $config->sources(), $meter, null, static function (float $s): void {}));
                return $orch;
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        // The request with no day (its deadline's bound is the pass end's range check's, apart: RequestRanges).
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), DataApiToolTest::TENDERS['objective'], DataApiToolTest::TENDERS['schema']);
        $svc->patchDataset($ds->id, static fn(\App\Lib\Harvester\Domain\Dataset $d): array => ['sources' => ['engine' => EngineChoice::V2, 'serp_lang' => 'en'] + $d->sources,
            'budget' => array_merge($d->budget, ['max_rows' => 30, 'max_credits' => 800, 'max_iterations' => 6])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, $body, PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    public function test_each_stored_value_s_source_is_its_record_and_the_record_is_kept_with_the_row(): void
    {
        $body = ['queries' => ['IT services tender 2027 public buyer'], 'data_apis' => [['api' => 'ted', 'filters' => DataApiToolTest::FILTERS, 'label' => 'x', 'why' => 'w']],
            'v2' => ['actions' => [['tool' => 'data_api', 'api' => 'ted', 'filters' => DataApiToolTest::FILTERS], ['tool' => 'web_search', 'query' => 'IT services tender 2027 public buyer']]]];
        [$svc, $id] = $this->ready($body);
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $rows = $svc->rows($id);
        $this->assertCount(30, $rows, 'the row target: TED\'s first page holds them');
        $byLink = [];
        foreach ($rows as $r) { $byLink[(string) $r->fields['link']] = $r; }
        $row = $byLink['https://ted.europa.eu/en/notice/-/detail/673057-2023'];
        $this->assertSame(['tender_title' => 'FK IT Konsultavtal ITP 2024', 'buyer' => 'Försäkringskassan', 'estimated_value' => '450000000', 'deadline' => '2028-07-31',
            'link' => 'https://ted.europa.eu/en/notice/-/detail/673057-2023'], $row->fields);
        $value = $row->fieldSources['estimated_value'][0];
        $this->assertSame(['api' => 'ted', 'version' => '1.0.0', 'id' => '673057-2023'], $value['record'], 'its source: the record');
        $this->assertSame(['estimated-value-proc', 'estimated-value-cur-proc'], $value['record_field']);
        $this->assertSame('450000000 SEK', $value['raw'], 'the value as the record writes it, its currency');
        $this->assertSame(['ted.europa.eu', 'https://ted.europa.eu/en/notice/-/detail/673057-2023', false], [$value['host'], $value['url'], $value['readable']]);
        $this->assertSame('2028-07-31+01:00', $row->fieldSources['deadline'][0]['raw']);
        $this->assertSame(['title-proc'], $row->fieldSources['tender_title'][0]['record_field']);
        $this->assertSame(['swe' => 'FK IT Konsultavtal ITP 2024'], $row->source['record']['fields']['title-proc'], 'the record as used, kept with the row');
        $this->assertSame(['450000000', 'SEK'], [$row->source['record']['fields']['estimated-value-proc'], $row->source['record']['fields']['estimated-value-cur-proc']]);
        $this->assertSame(['data_api', 'ted'], [$row->source['source'], $row->source['api']]);

        $run = $svc->runs($id)[0];
        $this->assertSame('target_rows', $run->summary['stopReason'] ?? null);
        $this->assertSame(['calls' => 1, 'records' => 50, 'candidates' => 50], array_intersect_key($run->summary['retrospective']['v2']['data_apis']['ted'] ?? [], ['calls' => 1, 'records' => 1, 'candidates' => 1]));
        $families = array_column((array) ($run->summary['retrospective']['v2']['families'] ?? []), null, 'family');
        $this->assertArrayHasKey('api:ted', $families);
        // The pass's accounting names its tool, and a row of it by its source (Campaign\ToolLedger).
        $cursor = DataApiTool::cursor(DataApis::installed()->get('ted'), DataApiToolTest::FILTERS);
        $this->assertSame('data_api:ted', \App\Lib\Harvester\Campaign\ToolLedger::rootTool($cursor));
        $this->assertSame('data_api:ted', \App\Lib\Harvester\Campaign\ToolLedger::rowTool(['searches' => ['data_api|' . $cursor->value => 'data_api:ted'], 'pages' => []],
            ['source' => 'data_api', 'query' => $cursor->value]));
    }
}
