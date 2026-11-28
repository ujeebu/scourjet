<?php
namespace Test\Service\Engine;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\ConfigSynthesizer;
use App\Lib\Harvester\Domain\{Dataset, DatasetStatus, PlanStatus, PlanVersion};
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Service\ConfigDatasetSynthesizer;
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Service\EngineRunExecutor;
use App\Lib\Harvester\Store\{ArrayRunRecorder, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * A synthesized config's site_searches and a plan body's structured inputs reach the Discoverer
 * through EngineRunExecutor: both site searches are read with their result recipes.
 */
final class SiteSearchRunTest extends TestCase
{
    public function test_site_searches_from_config_and_plan_inputs_reach_the_discoverer(): void
    {
        $k = UjeebuKnowledge::fromDir(__DIR__ . '/../../fixtures/knowledge/bundle');
        $llm = (new FakeLlm())->pushExtract([
            'objective' => 'Analyst jobs',
            'schema' => [['name' => 'title', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            'sources' => ['site_searches' => [['site' => 'linkedin.com', 'search' => ['query' => 'analyst']], ['site' => 'ebay.com', 'search' => ['q' => 'x']]]],
        ]);
        $synth = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm'), null, $k))->synthesize('Analyst jobs', null);

        $ds = new Dataset('d1', 'w', 'n', 't', $synth['objective'], $synth['schema'], $synth['sources'], [], [], ['title'], [], DatasetStatus::Draft, []);
        $pv = new PlanVersion('p1', 'd1', 1, 1, ['queries' => [], 'inputs' => [['site' => 'play.google.com', 'search' => ['query' => 'vpn']]]], PlanStatus::Approved, [], [], [], null, null);

        $reader = new FakePageReader(fn(string $url, int $n) => FakePageReader::page([['title' => "Item {$n}a"], ['title' => "Item {$n}b"]]));
        $exec = new class($reader, $k) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader, private UjeebuKnowledge $k) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
                $none = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                $disc = new Discoverer($serp, $this->reader, $none);
                $disc->useKnowledge($this->k);
                return new CampaignOrchestrator($disc, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'),
                    new RowEnricher($scrape, 'off'), new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), new CostMeter(), $config);
            }
        };
        $rows = [];
        $exec->execute($ds, $pv, fn() => null, function (array $f) use (&$rows): void { $rows[] = $f['title']; });

        $this->assertSame([['site' => 'linkedin.com', 'search' => ['query' => 'analyst']]], $synth['sources']['site_searches'], 'the blocked site is never planned');
        $read = array_map(fn($c) => [$c['url'], $c['hints']['recipe'] ?? null], $reader->calls);
        $this->assertContains(['https://www.linkedin.com/jobs/search?keywords=analyst&location=United%20States', 'linkedin/listing'], $read);
        $this->assertCount(1, array_filter($read, fn($r) => str_starts_with($r[0], 'https://play.google.com/store/search') && $r[1] === 'google-play/listing'));
        $this->assertCount(4, $rows);
    }
}
