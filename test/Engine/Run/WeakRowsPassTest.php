<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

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
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * Battery run 1's startups-paris-ai, in small: the plan's first source lists startups with their names, websites and city only
 * (as the Maps search did: no founding year, no funding stage), its second is a directory with every column. The first source's
 * rows met the row target and the pass stopped before the directory was read. With weak_rows_wait on, the weak rows count up
 * to half the target and then wait, the directory is read, and its rows count; a weak source alone still meets the target
 * once nothing else is left to read.
 */
final class WeakRowsPassTest extends TestCase
{
    private string $dir;
    private FakePageReader $reader;
    private string|false $parked;

    protected function setUp(): void
    {
        $this->dir = TempDir::make('sj_weakrows_');
        $this->reader = new FakePageReader(fn(string $url): array => ['fetched' => true] + self::answer($url));
        $this->parked = getenv('SJ_PARKED_ON');
    }

    protected function tearDown(): void
    {
        putenv($this->parked === false ? 'SJ_PARKED_ON' : 'SJ_PARKED_ON=' . $this->parked);
        TempDir::remove($this->dir, 'sj_weakrows_');
    }

    private static function answer(string $url): array
    {
        if (preg_match('#^https://places\.example/list(?:\?page=(\d+))?$#', $url, $m)) {
            $p = (int) ($m[1] ?? 1);
            return FakePageReader::page(array_map(static fn(int $j): array => ['name' => 'Place ' . (($p - 1) * 6 + $j), 'website' => 'https://place' . (($p - 1) * 6 + $j) . '.example',
                'city' => 'Paris'], range(1, 6)));
        }
        if ($url === 'https://dir.example/startups') {
            return FakePageReader::page(array_map(static fn(int $i): array => ['name' => "Dir Co $i", 'website' => "https://co$i.example", 'city' => 'Paris',
                'founding_year' => (string) (2015 + $i), 'stage' => 'Seed'], range(1, 6)));
        }
        return FakePageReader::page([]);
    }

    /** @param list<string> $seeds @return array{RunService, string} */
    private function ready(array $seeds, int $maxRows): array
    {
        $exec = new class($this->reader) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
                $pager = new class implements Paginator {
                    public function next(string $u, int $p, ?string $h = null): ?string
                    {
                        return str_starts_with($u, 'https://places.example/list') && $p < 3 ? 'https://places.example/list?page=' . ($p + 1) : null;
                    }
                };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                return new CampaignOrchestrator(new Discoverer($serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                    new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), new CostMeter(), $config);
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'AI startups in a city with website, founding year and funding stage', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'website', 'type' => 'url', 'role' => 'meta'],
            ['name' => 'city', 'type' => 'string', 'role' => 'contact'],
            ['name' => 'founding_year', 'type' => 'number', 'role' => 'value'],
            ['name' => 'stage', 'type' => 'string', 'role' => 'value'],
        ]);
        $svc->patchDataset($ds->id, static fn(\App\Lib\Harvester\Domain\Dataset $d): array => ['sources' => ['engine' => EngineChoice::V2] + $d->sources,
            'budget' => array_merge($d->budget, ['max_rows' => $maxRows, 'max_credits' => 2000, 'max_iterations' => 6])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => $seeds], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    /** @return list<string> */
    private function urls(): array
    {
        return array_column($this->reader->calls, 'url');
    }

    /** @return list<string> the names of every row stored, cut ones too */
    private static function names(RunService $svc, string $id): array
    {
        return array_map(static fn($r): string => (string) $r->fields['name'], $svc->rows($id, ['includeCut' => true]));
    }

    public function test_off_the_weak_sources_rows_meet_the_target_and_the_directory_is_never_read(): void
    {
        putenv('SJ_PARKED_ON');
        [$svc, $id] = $this->ready(['https://places.example/list', 'https://dir.example/startups'], 6);
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertNotContains('https://dir.example/startups', $this->urls(), 'as in battery run 1: the target was met first');
        $this->assertSame([], array_values(array_filter(self::names($svc, $id), static fn(string $n): bool => str_starts_with($n, 'Dir Co'))));
    }

    public function test_on_the_weak_rows_wait_and_the_directory_is_read_before_the_target_stops_the_pass(): void
    {
        putenv('SJ_PARKED_ON=weak_rows_wait');
        [$svc, $id] = $this->ready(['https://places.example/list', 'https://dir.example/startups'], 6);
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertContains('https://dir.example/startups', $this->urls());
        $dir = array_values(array_filter(self::names($svc, $id), static fn(string $n): bool => str_starts_with($n, 'Dir Co')));
        $this->assertGreaterThanOrEqual(3, count($dir), "the directory's rows count toward what the weak rows left of the target");
        $notices = $this->notices($svc, $id);
        $this->assertNotEmpty(array_filter($notices, static fn(string $n): bool => str_contains($n, "Rows of places.example's pages wait to count toward the target")), implode("\n", $notices));
    }

    public function test_on_a_weak_source_alone_still_meets_the_target_once_nothing_else_is_left(): void
    {
        putenv('SJ_PARKED_ON=weak_rows_wait');
        [$svc, $id] = $this->ready(['https://places.example/list'], 6);
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        $this->assertSame('target_rows', $svc->runs($id)[0]->summary['stopReason'] ?? null);
        $this->assertNotEmpty(array_filter($this->notices($svc, $id), static fn(string $n): bool => str_contains($n, 'count now') && str_contains($n, 'no other source is left to read')));
    }

    /** @return list<string> the search's notices */
    private function notices(RunService $svc, string $id): array
    {
        $out = [];
        foreach ($svc->runs($id) as $run) {
            foreach ($svc->runEvents($run->id) as $e) {
                $e = is_array($e) ? $e : $e->toArray();
                if (($e['type'] ?? '') === 'notice') { $out[] = (string) $e['message']; }
            }
        }
        return $out;
    }
}
