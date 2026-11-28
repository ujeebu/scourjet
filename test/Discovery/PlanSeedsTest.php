<?php
namespace Test\Discovery;

use App\Lib\Harvester\Discovery\{DiscoveryComposer, SeedUrlsStrategy};
use App\Lib\Harvester\Domain\{Dataset, DatasetStatus, PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FilePlanVersionRepository;
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Service\{EngineRunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Store\RowSink;
use App\Lib\Harvester\{JobConfig, Plan, RunSummary};
use PHPUnit\Framework\TestCase;
use App\Test\Support\TestDir;

final class PlanSeedsTest extends TestCase
{
    private string $dir = '';

    protected function tearDown(): void
    {
        if ($this->dir !== '') { TestDir::remove($this->dir, 'sj_seeds_'); $this->dir = ''; }
    }

    /** @param array<string,mixed> $sources */
    private function dataset(array $sources): Dataset
    {
        return new Dataset('d1', 'w', 'n', 't', 'find dentists', [['name' => 'name']], $sources, [], [], [], [], DatasetStatus::Draft, []);
    }

    /** @param array<string,mixed> $body */
    private function planVersion(array $body, string $dataset = 'd1'): PlanVersion
    {
        return new PlanVersion('p1', $dataset, 1, 1, $body, PlanStatus::Approved, [], [], [], null, null);
    }

    /** The JobConfig and Plan the engine builds for the pass (EngineRunExecutor's own path, nothing run). @return array{0: JobConfig, 1: Plan} */
    private function captured(Dataset $ds, PlanVersion $pv): array
    {
        $got = [null, null];
        $exec = new class($got) extends EngineRunExecutor {
            public function __construct(private array &$got) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner {
                $this->got[0] = $config;
                return new class($this->got) implements OrchestratorRunner {
                    public function __construct(private array &$got) {}
                    public function run(Plan $plan, string $job, ?int $deadline = null, ?callable $now = null): RunSummary { $this->got[1] = $plan; return new RunSummary(0, 0, 0, 'complete', [], [], []); }
                    public function onActivity(callable $cb): void {}
                    public function onIteration(callable $cb): void {}
                };
            }
        };
        $exec->execute($ds, $pv, fn() => null, fn() => null);
        return $got;
    }

    /** @return list<string> kind:value of each discovery input the engine composes for $pv */
    private function inputs(Dataset $ds, PlanVersion $pv): array
    {
        [$config, $plan] = $this->captured($ds, $pv);
        return array_map(static fn($i): string => $i->kind . ':' . $i->value, DiscoveryComposer::fromConfig($config)->compose($config, $plan, null));
    }

    /** @return array<string,mixed> */
    private function body(): array
    {
        return ['queries' => ['dentists casablanca'], 'seeds' => ['https://dir.example/dentists', 'https://annuaire.example/maroc'],
            'sources' => [['tool' => 'scrape.css', 'params' => ['url' => 'https://dir.example/dentists'], 'purpose' => 'listing'],
                          ['tool' => 'scrape.css', 'params' => ['url' => 'https://annuaire.example/maroc'], 'purpose' => 'listing'],
                          ['tool' => 'serp.search', 'params' => [], 'purpose' => 'find']]];
    }

    /** @return array{0: RunService, 1: Dataset, 2: PlanVersion} a real service with a dataset holding one seed and the drafter's plan saved */
    private function withSeedService(string $datasetSeed = 'https://dir.example/dentists'): array
    {
        $this->dir = TestDir::make('sj_seeds_');
        $svc = RunServiceFactory::fileBacked($this->dir);
        $ds = $svc->createCustomDataset(new WorkspaceContext('ws_seeds', 'local'), 'Dentists in Casablanca',
            [['name' => 'name', 'type' => 'string', 'required' => true]], ['seed_urls' => [$datasetSeed]]);
        $pv = $this->planVersion($this->body(), $ds->id);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        return [$svc, $ds, $pv];
    }

    public function test_the_drafters_seed_urls_give_one_discovery_input_each(): void
    {
        $this->assertSame(['url:https://dir.example/dentists', 'url:https://annuaire.example/maroc', 'query:dentists casablanca'],
            $this->inputs($this->dataset([]), $this->planVersion($this->body())));
    }

    public function test_a_setup_edit_of_the_seeds_gives_one_input_per_url(): void
    {
        [$svc, $ds, $pv] = $this->withSeedService();
        $out = $svc->editPlanTerms($pv->id, ['dentists casablanca'], ['https://dir.example/dentists', 'https://annuaire.example/maroc', 'https://dir2.example/list']);
        $this->assertSame(['url:https://dir.example/dentists', 'url:https://annuaire.example/maroc', 'url:https://dir2.example/list', 'query:dentists casablanca'],
            $this->inputs($svc->getDataset($ds->id), $out));
    }

    public function test_a_seed_removed_in_setup_is_not_read_even_when_the_drafter_named_it(): void
    {
        [$svc, $ds, $pv] = $this->withSeedService();
        $out = $svc->editPlanTerms($pv->id, ['dentists casablanca'], ['https://annuaire.example/maroc']);
        $now = $svc->getDataset($ds->id);
        $this->assertSame(['url:https://annuaire.example/maroc', 'query:dentists casablanca'], $this->inputs($now, $out));
        $this->assertSame([], $now->sources['seed_urls']);
    }

    /** The PlanWorkflow behind a RunService (reviseForChange is the one path a change is applied by). */
    private function workflow(RunService $svc): \App\Lib\Harvester\Service\PlanWorkflow
    {
        $p = new \ReflectionProperty($svc, 'plans');
        return $p->getValue($svc);
    }

    public function test_a_seed_removed_through_a_change_is_not_run(): void
    {
        [$svc, $ds, $pv] = $this->withSeedService();
        $out = $this->workflow($svc)->reviseForChange($ds->id, array_replace($pv->body, ['seeds' => ['https://annuaire.example/maroc']]));
        $now = $svc->getDataset($ds->id);
        $this->assertSame([], $now->sources['seed_urls']);
        $this->assertSame(['url:https://annuaire.example/maroc', 'query:dentists casablanca'], $this->inputs($now, $out));
    }

    public function test_a_change_that_leaves_the_seeds_alone_keeps_the_datasets_seed_urls(): void
    {
        [$svc, $ds, $pv] = $this->withSeedService();
        $this->workflow($svc)->reviseForChange($ds->id, array_replace($pv->body, ['queries' => ['dentists rabat']]));
        $this->assertSame(['https://dir.example/dentists'], $svc->getDataset($ds->id)->sources['seed_urls']);
    }

    public function test_a_seed_typed_without_its_scheme_is_read_over_https(): void
    {
        $steps = array_map(static fn(string $u): array => ['tool' => 'scrape.css', 'params' => ['url' => $u], 'purpose' => 'listing'],
            ['dir2.example/list', 'not a url', 'ftp://x.example/a', 'HTTPS://B.example/x', 'https://b.example/x/']);
        $plan = new Plan('search', $steps, [], [], [], 0, '');
        $this->assertSame(['https://dir2.example/list', 'https://b.example/x'], SeedUrlsStrategy::planSeeds($plan));
    }

    public function test_a_search_with_no_seeds_composes_exactly_what_it_did_before(): void
    {
        $shapes = [
            ['seeds' => ['2' => ''], 'sources' => [['tool' => 'scrape.css', 'params' => [], 'purpose' => 'listing']]],
            ['seeds' => []],
            [],
        ];
        foreach ($shapes as $shape) {
            foreach ([[], ['discovery' => ['serp-queries', 'site-search']]] as $sources) {
                $this->assertSame(['query:dentists casablanca', 'query:dentistes maroc'],
                    $this->inputs($this->dataset($sources), $this->planVersion($shape + ['queries' => ['dentists casablanca', 'dentistes maroc']])));
            }
        }
    }

    public function test_a_discovery_list_that_leaves_seed_urls_out_still_reads_the_plans_seeds(): void
    {
        $in = $this->inputs($this->dataset(['discovery' => ['serp-queries']]), $this->planVersion($this->body()));
        $this->assertSame('url:https://dir.example/dentists', $in[0]);
    }

    public function test_a_url_named_twice_is_one_input(): void
    {
        $body = $this->body();
        $body['sources'][] = $body['sources'][0];
        $in = $this->inputs($this->dataset(['seed_urls' => ['https://dir.example/dentists']]), $this->planVersion($body));
        $this->assertSame(1, count(array_keys($in, 'url:https://dir.example/dentists', true)));
    }

    public function test_a_seed_removed_in_setup_is_dropped_when_the_dataset_spells_it_differently(): void
    {
        [$svc, $ds, $pv] = $this->withSeedService('HTTPS://Dir.example/dentists/');
        $out = $svc->editPlanTerms($pv->id, ['dentists casablanca'], ['https://annuaire.example/maroc']);
        $now = $svc->getDataset($ds->id);
        $this->assertSame([], $now->sources['seed_urls']);
        $this->assertSame(['url:https://annuaire.example/maroc', 'query:dentists casablanca'], $this->inputs($now, $out));
    }

    public function test_addresses_that_are_not_public_pages_are_not_read(): void
    {
        $steps = array_map(static fn(string $u): array => ['tool' => 'scrape.css', 'params' => ['url' => $u], 'purpose' => 'listing'],
            ['http://127.0.0.1/a', 'http://[::1]/a', 'https://10.0.0.5/x', '192.168.1.1/list', 'http://localhost:8080/a', 'localhost/x', 'http://127.1/a', 'http://0x7f.1/a', 'http://2130706433/a', 'https://dir.example/ok']);
        $this->assertSame(['https://dir.example/ok'], SeedUrlsStrategy::planSeeds(new Plan('search', $steps, [], [], [], 0, '')));
    }

    public function test_a_plan_seed_spelled_differently_from_the_datasets_is_one_input(): void
    {
        $in = $this->inputs($this->dataset(['seed_urls' => ['https://dir.example/dentists/']]), $this->planVersion($this->body()));
        $this->assertSame(1, count(array_filter($in, static fn(string $i): bool => str_starts_with($i, 'url:https://dir.example/dentists'))));
    }

    public function test_a_seed_is_fetched_as_the_person_typed_its_path(): void
    {
        $steps = [['tool' => 'scrape.css', 'params' => ['url' => 'HTTPS://X.example/list/'], 'purpose' => 'listing']];
        $this->assertSame(['https://x.example/list/'], SeedUrlsStrategy::planSeeds(new Plan('search', $steps, [], [], [], 0, '')));
    }
}
