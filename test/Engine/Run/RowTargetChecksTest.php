<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\EngineChoice;
use App\Lib\Engine\Run\SourceSamples;
use App\Lib\Engine\Run\V2Pass;
use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, LlmMeter, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Entity\GapFiller;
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
 * The row target on engine v2 counts only rows the pass end keeps (the live conferences canary of 2026-11-24): a source of
 * upcoming events lists conferences without their dates, its rows' own pages date them in 2026, and the request asks for
 * 2027. Its rows counted while their dates were unknown, so the pass stopped on the row target after its first step and the
 * pass end cut every row. Now a row a detail read shows outside the requested range counts no more, the pass goes on to the
 * next source, and that source's rows are worth nothing to its score. A step's pages stay bounded: pages_per_step listing
 * pages and detail.max_per_step detail pages.
 */
final class RowTargetChecksTest extends TestCase
{
    private string $dir;
    private FakePageReader $reader;
    /** Entries a listing page of the 2026 directory holds. */
    private int $perPage = 6;
    /** Detail reads: learn_after, missing_share, max_per_step. */
    private array $detail = [5, 0.8, 25];
    /** The judged samples' model (source_samples on), null: none. */
    private ?SampleKindJudge $judge = null;
    private string|false $parked;

    protected function setUp(): void
    {
        $this->dir = TempDir::make('sj_rowtarget_');
        $this->reader = new FakePageReader(fn(string $url): array => ['fetched' => true] + $this->answer($url));
        $this->parked = getenv('SJ_PARKED_ON');
    }

    protected function tearDown(): void
    {
        putenv($this->parked === false ? 'SJ_PARKED_ON' : 'SJ_PARKED_ON=' . $this->parked);
        TempDir::remove($this->dir, 'sj_rowtarget_');
    }

    /** dev.events as the canary met it: entries without dates, each dated on its own page in 2026; a second directory lists 2027's. */
    private function answer(string $url): array
    {
        if (preg_match('#^https://old\.example/p/(\d+)$#', $url, $m)) {
            return FakePageReader::page([['name' => "Old Summit {$m[1]}", 'start_date' => '2026-12-' . str_pad($m[1], 2, '0', STR_PAD_LEFT)]], 'markdown-llm', 'detail');
        }
        if (preg_match('#^https://old\.example/upcoming(?:\?page=(\d+))?$#', $url, $m)) {
            $p = (int) ($m[1] ?? 1);
            $entries = [];
            for ($j = 1; $j <= $this->perPage; $j++) {
                $e = ($p - 1) * $this->perPage + $j;
                $entries[] = ['name' => "Old Summit {$e}", 'city' => 'Berlin', '_detail_url' => "https://old.example/p/{$e}"];
            }
            return FakePageReader::page($entries);
        }
        if ($url === 'https://next.example/2027') {
            return FakePageReader::page(array_map(static fn(int $i): array => ['name' => "Next Conf {$i}", 'city' => 'Lisbon', 'start_date' => '2027-03-0' . $i], range(1, 6)));
        }
        return FakePageReader::page([]);
    }

    /** @return array{RunService, string} a v2 search of 2027's conferences, its plan the two directories in that order */
    private function ready(int $maxRows, array $sources = []): array
    {
        $exec = new class($this->reader, fn(): array => $this->detail) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader, private \Closure $detail) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
                $pager = new class implements Paginator {
                    public function next(string $u, int $p, ?string $h = null): ?string
                    {
                        return str_starts_with($u, 'https://old.example/upcoming') && $p < 3 ? 'https://old.example/upcoming?page=' . ($p + 1) : null;
                    }
                };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                $orch = new CampaignOrchestrator(new Discoverer($serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                    new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), new CostMeter(), $config);
                $orch->useGapFiller(new GapFiller($this->reader));
                $orch->gapFillShare(0.0);
                $orch->detailReads(...($this->detail)());
                return $orch;
            }
        };
        if ($this->judge !== null) {
            $judge = $this->judge;
            $exec->useV2(new V2Pass(null, null, '', null, null, static fn(?LlmMeter $m): Llm => $judge));
        }
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Tech conferences in Europe in 2027', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'city', 'type' => 'string', 'role' => 'contact'],
            ['name' => 'start_date', 'type' => 'date', 'role' => 'value'],
        ]);
        $svc->patchDataset($ds->id, static fn(\App\Lib\Harvester\Domain\Dataset $d): array => ['sources' => ['engine' => EngineChoice::V2] + $sources + $d->sources,
            'budget' => array_merge($d->budget, ['max_rows' => $maxRows, 'max_credits' => 2000, 'max_iterations' => 6])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['https://old.example/upcoming', 'https://next.example/2027']],
            PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    /** @return list<string> */
    private function urls(): array
    {
        return array_column($this->reader->calls, 'url');
    }

    public function test_rows_a_detail_read_dates_outside_the_requested_range_do_not_stop_the_pass(): void
    {
        [$svc, $id] = $this->ready(5);
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertContains('https://next.example/2027', $this->urls(), 'the pass went on to the next source');
        $kept = array_map(static fn($r): string => (string) $r->fields['name'], $svc->rows($id));
        sort($kept);
        $this->assertSame(['Next Conf 1', 'Next Conf 2', 'Next Conf 3', 'Next Conf 4', 'Next Conf 5'], $kept, "2027's rows are the results");
        $run = $svc->runs($id)[0];
        $this->assertSame('target_rows', $run->summary['stopReason'] ?? null, 'the row target, reached with rows that count');
        $families = array_column((array) ($run->summary['retrospective']['v2']['families'] ?? []), null, 'family');
        $this->assertSame(0.0, (float) $families['page:old.example']['value'], 'rows its own pages date outside the range are worth nothing to its score');
        $this->assertGreaterThan(0.0, (float) $families['page:next.example']['value']);
    }

    public function test_a_steps_pages_are_bounded_by_the_listing_pages_it_may_read_and_the_detail_reads_of_a_step(): void
    {
        // A listing of 12 entries a page and a step's detail reads capped at 4: the first step reads its 2 listing pages and 4 detail pages.
        $this->perPage = 12;
        $this->detail = [5, 0.8, 4];
        [$svc, $id] = $this->ready(40);
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $urls = $this->urls();
        $next = array_search('https://next.example/2027', $urls, true);
        $this->assertIsInt($next);
        $first = array_slice($urls, 0, $next);
        $this->assertSame(['https://old.example/upcoming', 'https://old.example/upcoming?page=2'],
            array_values(array_filter($first, static fn(string $u): bool => str_contains($u, '/upcoming'))), 'action.pages_per_step listing pages');
        $this->assertCount(4, array_filter($first, static fn(string $u): bool => str_contains($u, '/p/')), 'detail.max_per_step detail pages');
    }

    public function test_with_judged_samples_a_source_is_sampled_early_and_left_on_the_requested_range(): void
    {
        // source_samples on: the source's first step reads one listing page and its sample's detail pages only, the sample
        // fails on the requested range (in code: no AI asked for it), the source is left, its other rows' pages never read.
        putenv('SJ_PARKED_ON=' . SourceSamples::SWITCH);
        $this->judge = new SampleKindJudge();
        $rows = (int) \App\Lib\Engine\Thresholds::get('samples.rows');
        [$svc, $id] = $this->ready(5, ['entity_type' => 'tech conference']);
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $urls = $this->urls();
        $this->assertSame(['https://old.example/upcoming'], array_values(array_filter($urls, static fn(string $u): bool => str_contains($u, '/upcoming'))),
            'one listing page before its sample is judged');
        $this->assertCount($rows, array_filter($urls, static fn(string $u): bool => str_contains($u, 'old.example/p/')), "its sample's detail pages, and no other");
        $run = $svc->runs($id)[0];
        $samples = array_column((array) ($run->summary['retrospective']['v2']['samples']['sources'] ?? []), null, 'family');
        $this->assertSame('left', $samples['page:old.example']['action'] ?? null);
        $this->assertSame(['range' => $rows], $samples['page:old.example']['wrong_by'] ?? null, 'every row of its sample outside the requested range');
        $this->assertSame('kept', $samples['page:next.example']['action'] ?? null);
        $this->assertSame([['Next Conf 1', 'Next Conf 2', 'Next Conf 3']], $this->judge->asked, 'the AI checks the kind of the rows the code passed, never those it failed');
        $events = array_map(static fn($e): string => $e->message, $svc->runEvents($run->id));
        $this->assertContains("Stopped reading old.example's pages: $rows of the $rows rows checked are outside the requested range (start_date 2026-12-01)", $events);
        $kept = array_map(static fn($r): string => (string) $r->fields['name'], $svc->rows($id));
        sort($kept);
        $this->assertSame(['Next Conf 1', 'Next Conf 2', 'Next Conf 3', 'Next Conf 4', 'Next Conf 5'], $kept);
    }
}

/** The judged samples' model, scripted: every row it is asked about is the search's kind; the rows asked, by name, per call. */
final class SampleKindJudge implements Llm
{
    /** @var list<list<string>> */
    public array $asked = [];

    public function complete(array $messages, array $opts = []): string { return ''; }

    public function extract(array $schema, array $messages, array $opts = []): array
    {
        $rows = preg_match('/^ROWS: (.*)$/m', (string) ($messages[1]['content'] ?? ''), $m) ? (array) json_decode($m[1], true) : [];
        $this->asked[] = array_map(static fn(array $r): string => (string) ($r['data']['name'] ?? ''), $rows);
        return ['verdicts' => array_map(static fn(array $r): array => ['index' => $r['index'], 'row_kind' => 'tech conference', 'same_kind' => 'yes',
            'quote' => (string) ($r['data']['name'] ?? ''), 'confidence' => 0.9], $rows)];
    }
}
