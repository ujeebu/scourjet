<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\DataApiTool;
use App\Lib\Engine\EngineChoice;
use App\Lib\Engine\Plan\{Arsenal, SourcePlanDrafter};
use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ProviderCatalog, ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{EngineRunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Store\{ArrayRunRecorder, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Eval\Battery\{Battery, Scorer, StoredSearch};
use App\Test\Support\FakePageReader;

/**
 * A battery case's search, offline and free, as a data API plan reads it (the measurement of docs/data-apis.md): the planner's
 * answer faked, drafted into the plan by the v2 planner (its arsenal lists only the APIs that fit, its plan check takes their
 * filters), one v2 pass of that plan on a web where every search finds nothing and every page is empty, the data APIs answered
 * by their tapes; its rows stored as a search stores them (the duplicate check, the evidence gate when on) and scored by the
 * battery's own scorer, as battery run 3's searches were.
 */
final class CasePass
{
    /**
     * @param list<array<string, mixed>> $schema the case's columns as the setup drafted them
     * @param array<string, mixed> $sources the search's sources (its kind, its language)
     * @param array<string, mixed> $answer the planner's answer (SourcePlanPrompt's shape)
     * @param array<string, mixed> $budget
     * @return array{body: array<string, mixed>, search: StoredSearch, score: array<string, mixed>, service: RunService, dataset: string}
     */
    public static function run(string $case, array $schema, array $sources, array $answer, TapeTransport $http, array $budget, string $dir): array
    {
        $battery = Battery::load(dirname(__DIR__, 3) . '/' . Battery::FILE);
        $c = $battery->case($case);
        $request = (string) $c['request'];
        $body = self::plan($request, $schema, $sources, $answer);
        $exec = new class($body, $http) extends EngineRunExecutor {
            public function __construct(private array $body, private TapeTransport $http) {}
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
                $orch->useDataApis(DataApiTool::forPass($this->body, $this->http, $config->schema(), $config->sources(), $meter, null, static function (float $s): void {}));
                return $orch;
            }
        };
        $svc = RunServiceFactory::fileBacked($dir, null, $exec, false, new FileCancellationStore($dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), $request, $schema);
        $svc->patchDataset($ds->id, static fn(Dataset $d): array => ['sources' => ['engine' => EngineChoice::V2] + $sources + $d->sources,
            'budget' => array_merge($d->budget, $budget + ['max_iterations' => 6])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, $body, PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        $svc->searchLoop()->begin($ds->id, ['max_passes' => 1]);
        $search = StoredSearch::fromStorage($dir, $ds->id);
        return ['body' => $body, 'search' => $search, 'score' => Scorer::score($c, $search, $battery->shared()), 'service' => $svc, 'dataset' => $ds->id];
    }

    /** The plan the v2 planner drafts from the faked answer for the case's request (its arsenal: the APIs that fit it). @return array<string, mixed> */
    public static function plan(string $request, array $schema, array $sources, array $answer): array
    {
        $root = dirname(__DIR__, 3);
        $k = UjeebuKnowledge::fromDir($root . '/app/Config/knowledge/ujeebu');
        $arsenal = new Arsenal($k, ToolCatalog::fromParts($k, ToolCatalog::curatedFile()), null, null, ProviderCatalog::fromFile($root . '/app/Config/providers.yml'));
        $llm = new class($answer) implements \App\Lib\Harvester\Llm\Llm {
            public function __construct(private array $answer) {}
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array { return $this->answer; }
        };
        $fallback = new class implements \App\Lib\Harvester\Service\PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array { return []; }
        };
        return (new SourcePlanDrafter($llm, 'm', $fallback, $arsenal))->draft(self::dataset($request, $schema, $sources));
    }

    /** The case's search as the setup left it (its columns, its kind, its language). */
    public static function dataset(string $request, array $schema, array $sources): Dataset
    {
        return Dataset::fromArray(['id' => 'ds1', 'workspaceId' => 'w1', 'name' => 'x', 'templateKey' => 'custom', 'objective' => $request, 'providers' => [], 'dedupKey' => [],
            'output' => [], 'status' => \App\Lib\Harvester\Domain\DatasetStatus::cases()[0]->value, 'stats' => [], 'schema' => $schema, 'sources' => $sources + ['engine' => 'v2'],
            'budget' => ['max_credits' => 600, 'max_rows' => 30]]);
    }

    /**
     * What the measurement reads of a scored search: its rows kept, the scorer's duplicates, wrong (another kind, place or year, a
     * number out of range) and correct rows (no flag but a doubt), each column's fill, its known entities found.
     *
     * @return array{rows: int, duplicates: int, wrong: int, correct: int, fill: array<string, float>, known: string}
     */
    public static function figures(array $score): array
    {
        $flags = (array) ($score['flags'] ?? []);
        $bad = array_filter($flags, static fn(array $fs): bool => array_diff($fs, ['doubtful']) !== []);
        $wrong = array_filter($flags, static fn(array $fs): bool => array_diff($fs, ['doubtful', 'duplicate']) !== []);
        $fill = [];
        foreach ((array) $score['fill'] as $col => $f) { $fill[(string) $col] = round((float) (is_array($f) ? ($f['share'] ?? 0) : $f), 3); }
        $recall = (array) ($score['recall'] ?? []);
        return ['rows' => (int) $score['rows']['kept'], 'duplicates' => (int) $score['duplicates']['rows'], 'wrong' => count($wrong),
            'correct' => (int) $score['rows']['kept'] - count($bad), 'fill' => $fill,
            'known' => $recall === [] ? '-' : count((array) $recall['found']) . ' of ' . (int) $recall['asked']];
    }
}
