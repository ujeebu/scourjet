<?php

declare(strict_types=1);

namespace App\Test\Engine\Scout;

use App\Lib\Engine\EngineChoice;
use App\Lib\Engine\Scout\Scout;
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
 * A v2 pass of a search whose plan holds a first answer's cited pages (v2.scout), end to end on the app's services and a
 * made-up web: with scout_answer on, the cited pages are read, the rows they show kept with them as source, the rows they do
 * not show dropped, and the pass's summary says what they gave (retrospective.v2.scout); off, the same plan reads none of them.
 */
final class ScoutPassTest extends TestCase
{
    use CommittedSwitches;

    private string $dir;
    private FakePageReader $reader;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->dir = TempDir::make('sj_scoutpass_');
        $this->reader = new FakePageReader(static fn(string $url): array => ['fetched' => true] + FakePageReader::page(match ($url) {
            'https://list.example/best' => [['name' => 'Alpha Tea', 'city' => 'Bonn'], ['name' => 'Beta Tea', 'city' => 'Kiel']],
            'https://own.example/' => [['name' => 'Own Shop', 'city' => 'Hanau']],
            'https://dir.example/tea' => [['name' => 'Dir Shop', 'city' => 'Berlin']],
            default => [],
        }));
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        TempDir::remove($this->dir, 'sj_scoutpass_');
    }

    /** @return array{RunService, string} */
    private function ready(): array
    {
        $exec = new class($this->reader) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
                $pager = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                return new CampaignOrchestrator(new Discoverer($serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                    new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), new CostMeter(), $config);
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Tea shops with their city', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'city', 'type' => 'string', 'role' => 'contact'],
        ]);
        $svc->patchDataset($ds->id, static fn(\App\Lib\Harvester\Domain\Dataset $d): array => ['sources' => ['engine' => EngineChoice::V2] + $d->sources,
            'budget' => array_merge($d->budget, ['max_rows' => 50, 'max_credits' => 2000, 'max_iterations' => 6])]);
        $body = ['queries' => ['https://dir.example/tea'], 'v2' => ['actions' => [['tool' => 'read_listing', 'url' => 'https://dir.example/tea']],
            'scout' => ['from' => 'chatgpt in run x', 'searched' => true, 'rows' => 3, 'pages' => [
                ['url' => 'https://list.example/best', 'rows' => ['Alpha Tea', 'Ghost Tea']],
                ['url' => 'https://own.example/', 'rows' => ['Own Shop']],
            ]]]];
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, $body, PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    /** @return array<string, string> each stored row's name => its source page */
    private static function rows(RunService $svc, string $id): array
    {
        $out = [];
        foreach ($svc->rows($id, ['includeCut' => true]) as $r) { $out[(string) $r->fields['name']] = (string) ($r->source['url'] ?? ''); }
        return $out;
    }

    public function test_on_the_cited_pages_are_read_their_rows_kept_from_them_and_the_pass_says_what_they_gave(): void
    {
        putenv('SJ_PARKED_ON=' . Scout::SWITCH);
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $urls = array_column($this->reader->calls, 'url');
        $this->assertContains('https://list.example/best', $urls);
        $this->assertContains('https://own.example/', $urls);
        $this->assertContains('https://dir.example/tea', $urls, "the plan's own source is read too");
        $rows = self::rows($svc, $id);
        $this->assertSame('https://list.example/best', $rows['Alpha Tea'] ?? null);
        $this->assertSame('https://list.example/best', $rows['Beta Tea'] ?? null);
        $this->assertSame('https://own.example/', $rows['Own Shop'] ?? null);
        $this->assertArrayNotHasKey('Ghost Tea', $rows);
        $scout = $svc->runs($id)[0]->summary['retrospective']['v2']['scout'] ?? null;
        $this->assertIsArray($scout, "the pass's summary says what the first answer's pages gave");
        $this->assertSame([2, 2, 1, 0], [$scout['pages_read'], $scout['on_page'], $scout['not_on_page'], $scout['unread']]);
    }

    public function test_off_the_same_plan_reads_none_of_the_cited_pages(): void
    {
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $urls = array_column($this->reader->calls, 'url');
        $this->assertNotContains('https://list.example/best', $urls);
        $this->assertNotContains('https://own.example/', $urls);
        $this->assertContains('https://dir.example/tea', $urls);
        $this->assertArrayNotHasKey('scout', $svc->runs($id)[0]->summary['retrospective']['v2'] ?? []);
    }
}
