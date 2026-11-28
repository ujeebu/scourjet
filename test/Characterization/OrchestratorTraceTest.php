<?php
namespace App\Test\Characterization;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, Plan, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Entity\GapFiller;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Frontier\FrontierStore;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{EngineRunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Store\{ArrayRunRecorder, InMemoryRowSink, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Characterization of whole passes: the activity events, the rounds recorded, what was read and
 * searched, and the summary, for a few representative passes. The traces were recorded before the
 * round loop was split (test/fixtures/traces); any change in ordering, emission points or credit
 * accounting shows here. Re-record with SJ_RECORD_TRACES=1 only for an intended behaviour change.
 */
final class OrchestratorTraceTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    /** @var list<string> */
    private array $log = [];
    private ?CostMeter $meter = null;
    private string $dir = '';

    /**
     * The traces were recorded with keep_accepted_rows and evidence_gate off (on as committed since the 1.0 defaults, each
     * with tests of its own): they stay off here, so the traces show the round loop as recorded.
     */
    protected function setUp(): void
    {
        $this->parked([], ['keep_accepted_rows', 'evidence_gate']);
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        if ($this->dir !== '' && is_dir($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    /** @return array<string, array{0: string, 1: array<string,mixed>}> */
    public static function searches(): array
    {
        return [
            'rounds, evaluator, errors and notices' => ['search-rounds', []],
            'row target met mid-page' => ['search-row-target', ['target_rows' => 5]],
            'discovery deadline on a moving clock' => ['search-deadline', ['deadline' => 16]],
            'credit cap mid-round' => ['search-credit-cap', ['max_credits' => 140]],
            'halted by the owner' => ['search-halted', ['halt_after' => 5]],
        ];
    }

    #[DataProvider('searches')]
    public function test_search_pass_trace(string $name, array $opts): void
    {
        $this->assertTrace($name, $this->searchPass($opts));
    }

    public function test_detail_reads_gap_fill_and_fill_only_pass_trace(): void
    {
        $this->assertTrace('detail-and-fill', $this->detailPasses());
    }

    public function test_merges_closing_fill_approval_threshold_and_find_more_over_a_rolled_over_frontier_trace(): void
    {
        $this->assertTrace('merges-relink-find-more', $this->findMorePasses());
    }

    private function assertTrace(string $name, array $trace): void
    {
        $file = dirname(__DIR__) . '/fixtures/traces/' . $name . '.json';
        $json = json_encode($trace, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        if (getenv('SJ_RECORD_TRACES') === '1') {
            @mkdir(dirname($file), 0777, true);
            file_put_contents($file, $json);
        }
        $this->assertFileExists($file);
        $this->assertSame(file_get_contents($file), $json);
    }

    // ── A search pass, straight on the orchestrator ──────────────────────────────

    private function searchPass(array $opts): array
    {
        $this->log = [];
        $meter = new CostMeter();
        $clock = 0;
        $log = &$this->log;
        $serp = new class($meter, $log) implements SerpProvider {
            public function __construct(private CostMeter $meter, private array &$log) {}
            public function search(string $query, array $opts = []): array
            {
                $this->log[] = 'search:' . $query;
                $this->meter->record('ujeebu', 'serp', 25, 0.0);
                $links = [
                    'q1' => ['https://a.test/list', 'https://b.test/list'],
                    'q2' => ['https://c.test/list', 'https://a.test/list', 'https://e.test/list'],
                    'q3' => ['https://d.test/list'],
                ][$query] ?? [];
                if ($query === 'q4') { throw new \RuntimeException('serp down'); }
                return array_map(static fn($u) => ['link' => $u, 'title' => $u], $links);
            }
        };
        $reader = new FakePageReader(function (string $url) use ($meter, &$clock, &$log): array {
            $log[] = 'read:' . $url;
            $clock += 2;
            $host = (string) parse_url($url, PHP_URL_HOST);
            $p = preg_match('/page=(\d+)/', $url, $m) ? (int) $m[1] : 1;
            if ($host === 'c.test') { throw new \RuntimeException('HTTP 500'); }
            $meter->record('ujeebu', 'markdown', 10, 0.0);
            if ($host === 'e.test') { return FakePageReader::page([]); }
            if ($host === 'b.test' && $p >= 2) { $p = 1; }   // b ignores its page param
            $letter = strtoupper($host[0]);
            if ($host === 'd.test') { $letter = 'A'; }        // d lists a's entries
            $entries = [];
            for ($j = 1; $j <= 3; $j++) {
                $entries[] = ['name' => "{$letter}{$p}-{$j} Clinic", 'phone' => '+1 512 555 0' . $p . '0' . $j];
            }
            return FakePageReader::page($entries);
        });
        $pager = new class implements Paginator {
            public function next(string $u, int $p, ?string $h = null): ?string
            {
                return $p >= 3 ? null : preg_replace('/\?page=\d+$/', '', $u) . '?page=' . ($p + 1);
            }
        };
        $config = JobConfig::fromArray([
            'objective' => 'Find clinics',
            'schema' => [
                ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
                ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ],
            'dedup_key' => ['name'],
            'budget' => ['max_credits' => $opts['max_credits'] ?? 100000, 'max_iterations' => 6,
                'target_rows' => $opts['target_rows'] ?? 0, 'plateau_tolerance_pct' => 100],
        ]);
        $evaluator = (new FakeLlm())
            ->pushExtract(['diminishing_returns' => false, 'next_queries' => ['q3', 'q4']])
            ->pushExtract(['diminishing_returns' => true, 'next_queries' => []]);
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $orch = new CampaignOrchestrator(new Discoverer($serp, $reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'), new CampaignEvaluator($evaluator, 'm'),
            new InMemoryRowSink(), $rec = new ArrayRunRecorder(), $meter, $config);
        $orch->useFrontierStore($store = FrontierStore::inMemory());
        $events = [];
        $orch->onActivity(static function (array $a) use (&$events): void { $events[] = $a; });
        $iterations = [];
        $orch->onIteration(static function (array $s) use (&$iterations): void { $iterations[] = $s; });
        $calls = 0;
        $orch->useNoticeSource(static function () use (&$calls): array { return ++$calls % 4 === 0 ? ["notice {$calls}"] : []; });
        $orch->pagesPerRound(2);
        if (isset($opts['halt_after'])) {
            $orch->haltWhen(fn(): bool => count(array_filter($this->log, static fn($l) => str_starts_with($l, 'read:'))) >= $opts['halt_after']);
        }
        $orch->queriesPerRound(2);

        $summary = $orch->run(Plan::fromArray(['seed_queries' => ['q1', 'q2']]), 'job',
            isset($opts['deadline']) ? (int) $opts['deadline'] : null, static function () use (&$clock): int { return $clock; });

        return [
            'log' => $this->log,
            'events' => $events,
            'iterations' => $iterations,
            'recorder' => ['run' => $rec->run, 'iterations' => $rec->iterations],
            'summary' => ['rows' => $summary->totalRows, 'credits' => $summary->totalCredits, 'stop' => $summary->stopReason,
                'iterations' => $summary->iterations, 'coverage' => $summary->coverage, 'retrospective' => $summary->retrospective],
            'meter' => ['total' => $meter->total(), 'by_step' => $meter->byStep()],
            'frontier' => $store->load()->toArray(),
        ];
    }

    // ── Detail reads, the gap fill and a fill-only pass, through the run service ──

    private function detailPasses(): array
    {
        $this->log = [];
        $this->dir = sys_get_temp_dir() . '/sj_trace_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $reader = new FakePageReader(function (string $url): array {
            $this->log[] = 'read:' . $url;
            $this->meter?->record('ujeebu', 'markdown', 3, 0.0);
            if (preg_match('#/p/(\d+)$#', $url, $m)) {
                $n = (int) $m[1];
                $entry = ['name' => "Entry {$n}"];
                if ($n % 4 !== 0) { $entry['phone'] = '+44 20 7946 0' . str_pad((string) $n, 3, '0', STR_PAD_LEFT); }
                if ($n % 3 === 0) { $entry['email'] = "entry{$n}@entry.example"; }
                return FakePageReader::page([$entry], 'markdown-llm', 'detail');
            }
            $p = preg_match('/page=(\d+)/', $url, $m) ? (int) $m[1] : 1;
            $entries = [];
            for ($j = 1; $j <= 3; $j++) {
                $e = ($p - 1) * 3 + $j;
                $entries[] = ['name' => "Entry {$e}", '_detail_url' => "https://dir.test/p/{$e}"];
            }
            return FakePageReader::page($entries);
        });
        $exec = new class($reader, fn(CostMeter $m) => $this->meter = $m) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader, private \Closure $onMeter) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
                $pager = new class implements Paginator {
                    public function next(string $u, int $p, ?string $h = null): ?string { return $p >= 4 ? null : 'https://dir.test/list?page=' . ($p + 1); }
                };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                $orch = new CampaignOrchestrator(new Discoverer($serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                    new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), $meter = new CostMeter(), $config);
                ($this->onMeter)($meter);
                $orch->useGapFiller(new GapFiller($this->reader));
                $orch->detailReads(3, 0.8, 4, 9);
                return $orch;
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'email', 'type' => 'email', 'role' => 'contact'],
        ]);
        $svc->updateDataset($ds->id, ['budget' => array_merge($ds->budget, ['max_iterations' => 2])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['https://dir.test/list']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);

        $loop = $svc->searchLoop();
        $loop->begin($ds->id, ['max_passes' => 1]);
        $loop->fill($ds->id, ['email']);

        return ['log' => $this->log] + self::passes($svc, $ds->id);
    }

    /**
     * A first search over two listings: dir.test (4 pages, its views drop every entry link, page 2
     * lists an entry twice) and other.test (one page that lists two of dir.test's entries again
     * with an email and links to their own pages, so they merge into the stored rows, and fifteen
     * more; its detail pages are read until the search's approval threshold, the gap fill reads
     * the rest). The pass ends on no_moves with a closing gap fill. Then Find more over the rolled-over frontier: dir.test's saved first page
     * gives three rows their links (attach), its other pages are read again for theirs (relink).
     */
    private function findMorePasses(): array
    {
        $this->log = [];
        $this->dir = sys_get_temp_dir() . '/sj_trace_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $links = false;
        $reader = new FakePageReader(function (string $url, int $call) use (&$links, &$reader): array {
            $this->log[] = 'read:' . $url;
            $this->meter?->record('ujeebu', 'markdown', 3, 0.0);
            if (preg_match('#/p/(\d+)$#', $url, $m)) {
                $n = (int) $m[1];
                return FakePageReader::page([['name' => "Entry {$n}", 'phone' => '+44 20 7946 0' . str_pad((string) $n, 3, '0', STR_PAD_LEFT)]], 'markdown-llm', 'detail');
            }
            if (str_contains($url, 'other.test')) {
                return FakePageReader::page(array_map(static fn($n) => ['name' => "Entry {$n}", 'email' => "entry{$n}@entry.example",
                    '_detail_url' => "https://other.test/p/{$n}"], [1, 2, ...range(21, 35)]));
            }
            $p = preg_match('/page=(\d+)/', $url, $m) ? (int) $m[1] : 1;
            $kept = $links || !empty($reader->calls[count($reader->calls) - 1]['hints']['links']);
            $entries = [];
            for ($j = 1; $j <= 3; $j++) {
                $e = ($p - 1) * 3 + $j;
                $entries[] = ['name' => "Entry {$e}"] + ($kept ? ['_detail_url' => "https://dir.test/p/{$e}"] : []);
            }
            if ($p === 2) { $entries[] = ['name' => 'Entry 4', 'email' => 'four@entry.example']; }
            return FakePageReader::page($entries);
        });
        $exec = new class($reader, fn(CostMeter $m) => $this->meter = $m) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader, private \Closure $onMeter) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
                $pager = new class implements Paginator {
                    public function next(string $u, int $p, ?string $h = null): ?string
                    {
                        return str_contains($u, 'other.test') || $p >= 4 ? null : 'https://dir.test/list?page=' . ($p + 1);
                    }
                };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                $orch = new CampaignOrchestrator(new Discoverer($serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                    new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), $meter = new CostMeter(), $config);
                ($this->onMeter)($meter);
                $orch->useGapFiller(new GapFiller($this->reader));
                $orch->detailReads(3, 0.8, 25, 50);
                return $orch;
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'email', 'type' => 'email', 'role' => 'contact'],
        ]);
        $svc->updateDataset($ds->id, ['budget' => array_merge($ds->budget, ['max_iterations' => 5]), 'dedupKey' => ['name'], 'dedupKeyUserSet' => true]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['https://dir.test/list', 'https://other.test/list']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);

        $loop = $svc->searchLoop();
        $loop->begin($ds->id, ['max_passes' => 1, 'ask_credits' => 21]);
        $this->log[] = 'find more';
        $svc->pageCache($svc->getDataset($ds->id))->put('https://dir.test/list', 'html-text;js',
            '<ul><li><a href="/p/1">Entry 1</a></li><li><a href="/p/2">Entry 2</a></li><li><a href="/p/3">Entry 3</a></li></ul>', 5, 'html');
        $loop->findMore($ds->id);

        return ['log' => $this->log] + self::passes($svc, $ds->id);
    }

    /** Each pass: its events (no ids or times), its summary; then the rows and the frontier. */
    private static function passes(RunService $svc, string $id): array
    {
        $runs = $svc->runs($id);
        usort($runs, static fn($a, $b) => $a->cycle <=> $b->cycle);
        $out = [];
        foreach ($runs as $run) {
            $events = array_map(static fn($e) => [$e->stage->value, $e->type, $e->message, $e->credits, $e->metrics], $svc->runEvents($run->id));
            $summary = $run->summary;
            // Volatile: the worker's pid, the search's id, who ended the pass and when (Pass\PassEnd).
            unset($summary['worker_pid'], $summary['search_id'], $summary[\App\Lib\Harvester\Service\Pass\PassEnd::KEY]);
            $out[] = ['status' => $run->status->value, 'halt' => $run->haltReason, 'summary' => $summary, 'events' => $events];
        }
        $rows = [];
        foreach ($svc->rows($id) as $r) {
            $rows[(string) $r->fields['name']] = $r->fields;
        }
        ksort($rows, SORT_NATURAL);
        $frontier = $svc->frontier($id);
        return ['runs' => $out, 'rows' => $rows, 'frontier_hosts' => $frontier['hosts'] ?? null,
            // A search id is random: only whether a cursor names one is kept.
            'cursors' => array_map(static fn($c) => array_replace(array_diff_key($c, ['updated_at' => 1]),
                isset($c['relink_search']) ? ['relink_search' => 'a search'] : []), $frontier['cursors'] ?? [])];
    }
}
