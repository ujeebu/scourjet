<?php
namespace Test\Service;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Enrich\AttemptRecord;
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
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * Gap fill in a search: after each round the stored rows' empty fields are read from their own
 * pages; a column added while the search runs joins the next round; on a finished search a
 * fill-only pass fills a new column without discovering anything.
 */
final class GapFillPassTest extends TestCase
{
    private string $dir;
    private FakePageReader $reader;
    /** @var ?callable(string $url): void called before each detail page is answered */
    private $onDetail = null;
    /** Credits each page read costs (recorded on the pass's meter). */
    private int $pageCredits = 0;
    private ?CostMeter $meter = null;
    /** @var list<string> pages answered from the search's saved copies (no fetch) */
    private array $savedCopies = [];
    /** @var list<string> pages whose read fails */
    private array $failing = [];
    /** Entries each listing page lists. */
    private int $perPage = 1;
    /** Listing pages past page 2 list nothing (a source that runs dry). */
    private bool $dry = false;
    /** The gap fill's share of the pass's credit cap (null: the engine default). */
    private ?float $fillShare = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_gapfill_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->reader = new FakePageReader(function (string $url): array {
            if (in_array($url, $this->failing, true)) { throw new \RuntimeException('HTTP 500'); }
            $saved = in_array($url, $this->savedCopies, true);
            if ($this->pageCredits > 0 && !$saved) { $this->meter?->record('ujeebu', 'markdown', $this->pageCredits, 0.0); }
            return ['fetched' => !$saved] + $this->answer($url);
        });
    }

    private function answer(string $url): array
    {
        if (preg_match('#/p/(\d+)$#', $url, $m)) {
            if ($this->onDetail !== null) { ($this->onDetail)($url); }
            return FakePageReader::page([['name' => "Entry {$m[1]}", 'phone' => '+44 20 7946 00' . str_pad($m[1], 2, '0', STR_PAD_LEFT),
                'email' => "entry{$m[1]}@entry.example"]], 'markdown-llm', 'detail');
        }
        $p = preg_match('/page=(\d+)/', $url, $m) ? (int) $m[1] : 1;
        if ($this->dry && $p > 2) { return FakePageReader::page([]); }
        $entries = [];
        for ($j = 1; $j <= $this->perPage; $j++) {
            $e = ($p - 1) * $this->perPage + $j;
            $entries[] = ['name' => "Entry {$e}", '_detail_url' => "https://dir.test/p/{$e}"];
        }
        return FakePageReader::page($entries);
    }

    /** @return array{RunService, string} */
    private function ready(): array
    {
        $reader = $this->reader;
        $exec = new class($reader, fn(CostMeter $m) => $this->meter = $m, fn() => $this->fillShare) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader, private \Closure $onMeter, private \Closure $share) {}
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
                if (($this->share)() !== null) { $orch->gapFillShare(($this->share)()); }
                return $orch;
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ]);
        // Two rounds per pass: pages 1-2, then pages 3-4.
        $svc->updateDataset($ds->id, ['budget' => array_merge($ds->budget, ['max_iterations' => 2])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['https://dir.test/list']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    /** The search's recent credits per page read (passLog). */
    private static function perPage(RunService $svc, string $id): float
    {
        $log = SearchState::fromArray($svc->getDataset($id)->search)->passLog;
        return array_sum(array_column($log, 'credits')) / max(1, array_sum(array_column($log, 'pages')));
    }

    private static function addEmail(RunService $svc, string $id): void
    {
        $svc->patchDataset($id, static fn($d): array => ['schema' => array_merge($d->schema, [['name' => 'email', 'type' => 'email', 'role' => 'contact']])]);
    }

    /** @return array<string, array<string,mixed>> name => fields */
    private static function byName(RunService $svc, string $id): array
    {
        $out = [];
        foreach ($svc->rows($id) as $r) { $out[(string) $r->fields['name']] = $r; }
        ksort($out);
        return $out;
    }

    public function test_rows_are_filled_after_each_round(): void
    {
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $rows = self::byName($svc, $id);
        $this->assertSame(['Entry 1', 'Entry 2', 'Entry 3', 'Entry 4'], array_keys($rows));
        foreach ($rows as $r) {
            $this->assertNotSame('', (string) ($r->fields['phone'] ?? ''), 'filled from its detail page');
            $this->assertSame('fill', $r->fieldSources['phone'][0]['via']);
        }
        $urls = array_column($this->reader->calls, 'url');
        $this->assertSame(['https://dir.test/list', 'https://dir.test/list?page=2', 'https://dir.test/p/1', 'https://dir.test/p/2',
            'https://dir.test/list?page=3', 'https://dir.test/list?page=4', 'https://dir.test/p/3', 'https://dir.test/p/4'], $urls,
            'each round reads its listings, then fills the rows once');
        $run = $svc->runs($id)[0];
        $this->assertSame(4, $run->summary['filled']);
        $this->assertSame(8, $run->summary['pages']);
    }

    public function test_pages_count_only_fresh_reads_not_saved_copies_or_failures(): void
    {
        [$svc, $id] = $this->ready();
        $this->pageCredits = 3;
        $this->savedCopies = ['https://dir.test/list?page=2', 'https://dir.test/p/1'];
        $this->failing = ['https://dir.test/p/3'];

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $run = $svc->runs($id)[0];
        $this->assertCount(8, $this->reader->calls, 'eight reads were made');
        $this->assertSame(5, $run->summary['pages'], 'two saved copies and one failed read are not pages paid for');
        $this->assertEqualsWithDelta(3.0, self::perPage($svc, $id), 0.001, 'credits per page is the price of a fetched page');
    }

    public function test_new_column_on_running_search_is_filled_next_round(): void
    {
        [$svc, $id] = $this->ready();
        // The user adds a column while the first round's gap fill runs.
        $this->onDetail = function (string $url) use ($svc, $id): void {
            if ($url === 'https://dir.test/p/2') { self::addEmail($svc, $id); $this->onDetail = null; }
        };

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $rows = self::byName($svc, $id);
        foreach (['Entry 1', 'Entry 2'] as $name) {
            $this->assertSame(strtolower(str_replace(' ', '', $name)) . '@entry.example', $rows[$name]->fields['email'] ?? null, "$name gets the new column");
        }
        $sid = SearchState::fromArray($svc->getDataset($id)->search)->id;
        $this->assertSame($sid, AttemptRecord::of($rows['Entry 1'])['phone'][AttemptRecord::FILL][AttemptRecord::READ] ?? null);
        $this->assertSame($sid, AttemptRecord::of($rows['Entry 1'])['email'][AttemptRecord::FILL][AttemptRecord::READ] ?? null);
        // Round 2's fill reads as many pages as its discovery did (2): the rows tried before the
        // column joined come first; the new rows wait for a later round.
        $this->assertSame(['https://dir.test/p/1', 'https://dir.test/p/2', 'https://dir.test/p/1', 'https://dir.test/p/2'], $this->detailReads(),
            'the rows tried before the column joined are read again for it in the next round');
    }

    public function test_fill_now_runs_fill_only_pass_without_discovery(): void
    {
        [$svc, $id] = $this->ready();
        $loop = $svc->searchLoop();
        $loop->begin($id, ['max_passes' => 1]);
        $before = SearchState::fromArray($svc->getDataset($id)->search);
        $this->assertSame('done', $before->status);
        $frontier = $svc->frontier($id);
        $rev = $svc->rowRev($id);
        $this->reader->calls = [];

        self::addEmail($svc, $id);
        $loop->fill($id, ['email']);

        $this->assertSame(['https://dir.test/p/1', 'https://dir.test/p/2', 'https://dir.test/p/3', 'https://dir.test/p/4'],
            array_column($this->reader->calls, 'url'), 'only the rows\' own pages, no listing, no search');
        foreach (self::byName($svc, $id) as $r) {
            $this->assertNotEmpty($r->fields['email']);
            $this->assertGreaterThan($rev, $r->rev, 'each filled row is streamed as a row update');
        }
        $after = SearchState::fromArray($svc->getDataset($id)->search);
        $this->assertSame(['done', $before->stopReason, $before->id, $before->passes + 1, 4],
            [$after->status, $after->stopReason, $after->id, $after->passes, $after->rows], 'finished again as it was, no rows added');
        $this->assertSame($frontier, $svc->frontier($id), 'the frontier is untouched');
        $run = $svc->runs($id)[0];
        $this->assertSame(['email'], $run->summary['fill']);
        $this->assertSame('fill_complete', $run->summary['stopReason']);
    }

    public function test_fill_pass_asks_before_crossing_the_approval_threshold(): void
    {
        [$svc, $id] = $this->ready();
        $this->pageCredits = 1;   // 8 pages, 8 credits: 1 credit per page
        $loop = $svc->searchLoop();
        $loop->begin($id, ['max_passes' => 1, 'ask_credits' => 10]);
        $this->reader->calls = [];
        self::addEmail($svc, $id);

        $state = $loop->fill($id, ['email']);

        $this->assertSame('waiting', $state->status);
        $this->assertSame(['email'], $state->pending['fill']);
        $this->assertSame('Filling Email', $state->pending['step']);
        $est = $svc->fillEstimate($id, ['email']);
        $this->assertSame(4, $est['pages']);
        $this->assertSame((float) $est['credits'], $state->pending['est_credits'], 'Ujeebu credits only');
        $this->assertSame((int) ceil(4 * self::perPage($svc, $id)), $est['credits'], '4 detail pages at the recent credits per page');
        $this->assertSame(0.028, $state->pending['llm_usd'], 'the reading LLM is priced apart (4 reads at $0.007)');
        $this->assertSame([], $this->reader->calls, 'nothing is read before the user says go');

        $loop->approve($id);
        $this->assertCount(4, $this->reader->calls);
        $this->assertSame('done', SearchState::fromArray($svc->getDataset($id)->search)->status);

        // Declining (Finish here) leaves the search as it ended.
        $svc->patchDataset($id, static fn($d): array => ['schema' => array_merge($d->schema, [['name' => 'site', 'type' => 'url', 'role' => 'contact']])]);
        $ended = SearchState::fromArray($svc->getDataset($id)->search)->stopReason;
        $svc->updateDataset($id, ['search' => array_merge($svc->getDataset($id)->search, ['credits' => 1000])]);
        $this->assertSame('waiting', $loop->fill($id, ['site'])->status);
        $finished = $loop->finish($id);
        $this->assertSame(['done', $ended], [$finished->status, $finished->stopReason]);
    }

    public function test_find_more_reads_pages_fresh(): void
    {
        [$svc, $id] = $this->ready();
        $loop = $svc->searchLoop();
        $loop->begin($id, ['max_passes' => 1]);
        $this->assertFalse(SearchState::fromArray($svc->getDataset($id)->search)->freshReads);
        $loop->findMore($id);
        $state = SearchState::fromArray($svc->getDataset($id)->search);
        $this->assertTrue($state->freshReads, 'Find more exists to find changes: saved pages from before it are not read (PageCacheTest)');
    }

    public function test_fill_estimate_counts_rows_with_a_usable_source(): void
    {
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        self::addEmail($svc, $id);
        $est = $svc->fillEstimate($id, ['email']);
        // 4 rows with a detail link: one page each; the pass read 8 pages for 0 credits.
        $this->assertSame(['rows' => 4, 'usable' => 4, 'pages' => 4, 'credits' => 0, 'llm_usd' => round(4 * RunService::LLM_USD_PER_READ, 4)],
            array_intersect_key($est, ['rows' => 1, 'usable' => 1, 'pages' => 1, 'credits' => 1, 'llm_usd' => 1]));
    }

    public function test_estimate_counts_three_pages_for_a_row_with_an_own_site(): void
    {
        [$svc, $id] = $this->ready();
        $this->pageCredits = 1;
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);
        // Two rows also have their own site; the new Email column is read there too.
        $svc->patchDataset($id, static fn($d): array => ['schema' => array_merge($d->schema, [['name' => 'website', 'type' => 'url', 'role' => 'contact']])]);
        foreach (array_slice($svc->rows($id), 0, 2) as $i => $r) {
            $svc->updateRow($id, $r->id, static fn($row) => $row->with(['fields' => ['website' => "https://own{$i}.example"] + $row->fields]));
        }
        self::addEmail($svc, $id);

        $est = $svc->fillEstimate($id, ['email']);

        // 2 rows × (detail + home + contact) + 2 rows × detail = 8 pages at the recent credits per page.
        $this->assertSame(['usable' => 4, 'cached' => 0, 'fresh' => 4, 'pages' => 8, 'credits' => (int) ceil(8 * self::perPage($svc, $id))],
            array_intersect_key($est, ['usable' => 1, 'pages' => 1, 'credits' => 1, 'cached' => 1, 'fresh' => 1]));
        $this->assertSame(round(8 * RunService::LLM_USD_PER_READ, 4), $est['llm_usd'], 'one LLM read per page');

        // A row is from saved pages only when all its pages are saved.
        $cache = $svc->pageCache($svc->getDataset($id));
        $cache->put('https://dir.test/p/1', 'markdown', '# Entry 1', 1, 'markdown');
        $cache->put('https://dir.test/p/2', 'markdown', '# Entry 2', 1, 'markdown');
        $cache->put('https://own0.example', 'markdown', '# Own', 1, 'markdown');
        $est = $svc->fillEstimate($id, ['email']);
        $withSite = array_values(array_filter($svc->rows($id), static fn($r) => !empty($r->fields['website'])));
        $this->assertSame(2, count($withSite));
        $this->assertGreaterThanOrEqual(1, $est['cached']);
        $this->assertLessThan(4, $est['cached'], 'a row whose own site is not saved still needs a fresh read');
    }

    public function test_fill_refused_at_the_credit_cap_and_bounded_by_what_is_left(): void
    {
        [$svc, $id] = $this->ready();
        $loop = $svc->searchLoop();
        $loop->begin($id, ['max_passes' => 1, 'max_credits' => 100, 'ask_credits' => 100]);
        self::addEmail($svc, $id);
        $this->reader->calls = [];

        // Done at its cap: the fill is refused, the search stays done.
        $svc->updateDataset($id, ['search' => array_merge($svc->getDataset($id)->search, ['credits' => 100, 'stopReason' => 'max_credits'])]);
        $state = $loop->fill($id, ['email']);
        $this->assertSame(['done', 'max_credits'], [$state->status, $state->stopReason]);
        $this->assertSame([], $this->reader->calls);

        // Less than one credit left: no fill pass runs (a 1-credit pass would go past the cap).
        $svc->updateDataset($id, ['search' => array_merge($svc->getDataset($id)->search, ['credits' => 99.5])]);
        $runs = count($svc->runs($id));
        $state = $loop->fill($id, ['email']);
        $this->assertSame(['done', 'max_credits'], [$state->status, $state->stopReason]);
        $this->assertCount($runs, $svc->runs($id), 'no pass started');
        $this->assertSame([], $this->reader->calls);
        $this->assertSame(0, \App\Lib\Harvester\Service\EngineRunExecutor::passBudget($svc->getDataset($id), true)['max_credits'],
            'and a fill pass started anyway would get no credits to spend');

        // Near the cap: the fill pass spends only what is left (2 credits: two pages).
        $svc->updateDataset($id, ['search' => array_merge($svc->getDataset($id)->search, ['credits' => 98])]);
        $this->pageCredits = 1;
        $loop->fill($id, ['email']);
        $this->assertCount(2, $this->reader->calls);
        $this->assertSame('max_credits', $svc->runs($id)[0]->summary['stopReason']);
        $this->assertSame('done', SearchState::fromArray($svc->getDataset($id)->search)->status);
    }

    public function test_automatic_fill_reads_only_this_search_rows(): void
    {
        [$svc, $id] = $this->ready();
        // 200 sparse rows from an earlier search, each with a detail page.
        $repo = new \App\Lib\Harvester\Repository\File\FileRowRepository($this->dir . '/rows');
        for ($i = 0; $i < 200; $i++) {
            $rid = sprintf('%013x', 1000 + $i) . 'abc';
            $repo->save(new \App\Lib\Harvester\Domain\DatasetRow($rid, $id, 0, ['name' => "Old {$i}"],
                ['source' => 'extract', 'host' => 'old.test', 'url' => 'https://old.test/list', 'detail_url' => "https://old.test/p/{$i}"],
                [], 50, 'pending', null, $rid, updatedAt: '2026-01-01T00:00:00Z'));
        }
        $loop = $svc->searchLoop();
        $loop->begin($id, ['max_passes' => 1]);
        $loop->findMore($id);

        $old = array_filter(array_column($this->reader->calls, 'url'), static fn($u) => str_contains($u, 'old.test'));
        $this->assertSame([], array_values($old), 'rows the search never touched wait for Fill now');
        $this->assertSame(['https://dir.test/p/1', 'https://dir.test/p/2', 'https://dir.test/p/3', 'https://dir.test/p/4'],
            array_values(array_filter(array_column($this->reader->calls, 'url'), static fn($u) => str_contains($u, '/p/'))));

        // Fill now takes every row.
        self::addEmail($svc, $id);
        $this->reader->calls = [];
        $svc->updateDataset($id, ['search' => array_merge($svc->getDataset($id)->search, ['status' => 'done'])]);
        $loop->fill($id, ['email']);
        $this->assertCount(204, $this->reader->calls);
    }

    public function test_a_pass_counts_its_credits_once(): void
    {
        [$svc, $id] = $this->ready();
        $this->pageCredits = 1;   // 4 listing pages + 4 detail pages, 1 credit each
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $run = $svc->runs($id)[0];
        $state = SearchState::fromArray($svc->getDataset($id)->search);
        $this->assertSame(8.0, (float) $run->summary['credits'], 'run summary');
        $this->assertSame(8.0, $state->credits, 'search totals (the approval threshold reads these)');
        $this->assertSame(8.0, (float) $state->passLog[$run->id]['credits'], 'pass log');
        $this->assertSame(8.0, (float) $svc->getDataset($id)->stats['credits'], 'dataset stats');
        $this->assertSame(8.0, (float) $svc->cost('dataset', $id)->used, 'Usage page: the cost lines');
        $this->assertSame(1.0, self::perPage($svc, $id));
    }

    public function test_merged_in_this_search_holds_in_any_server_timezone(): void
    {
        $tz = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
        try {
            [$svc, $id] = $this->ready();
            $svc->searchLoop()->begin($id, ['max_passes' => 1]);
            $run = $svc->runs($id)[0];
            $row = $svc->rows($id)[0];
            foreach ([$run->startedAt, $run->finishedAt, $row->updatedAt] as $ts) {
                $this->assertMatchesRegularExpression('/Z$/', (string) $ts);
                $this->assertLessThan(120, abs(strtotime((string) $ts) - time()), "{$ts} is real UTC");
            }
            // A row merged in the search (updated after it started) is filled in its next round.
            $searchStart = strtotime(SearchState::fromArray($svc->getDataset($id)->search)->startedAt);
            $this->assertGreaterThanOrEqual($searchStart, strtotime((string) $row->updatedAt));
        } finally {
            date_default_timezone_set($tz);
        }
    }

    public function test_fill_estimate_is_fast_on_a_large_dataset(): void
    {
        [$svc, $id] = $this->ready();
        $svc->updateDataset($id, ['search' => ['id' => 's1', 'status' => 'done', 'startedAt' => gmdate('c')]]);
        $repo = new \App\Lib\Harvester\Repository\File\FileRowRepository($this->dir . '/rows');
        $cache = $svc->pageCache($svc->getDataset($id));
        for ($i = 0; $i < 2000; $i++) {
            $rid = sprintf('%013x', 5000 + $i) . 'abc';
            $repo->save(new \App\Lib\Harvester\Domain\DatasetRow($rid, $id, 1, ['name' => "Row {$i}", 'website' => "https://own{$i}.example"],
                ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list', 'detail_url' => "https://dir.test/p/{$i}"],
                [], 50, 'pending', null, $rid));
            if ($i % 2 === 0) { $cache->put("https://dir.test/p/{$i}", 'markdown', "# Row {$i}", 1, 'markdown'); }
        }
        $svc->patchDataset($id, static fn($d): array => ['schema' => array_merge($d->schema,
            [['name' => 'website', 'type' => 'url', 'role' => 'contact'], ['name' => 'email', 'type' => 'email', 'role' => 'contact']])]);

        // The estimate's own work, as CPU time: on a loaded machine the wall clock also counts the time it waited for a CPU.
        $cpu = static function (): float {
            $u = getrusage();
            return $u['ru_utime.tv_sec'] + $u['ru_utime.tv_usec'] / 1e6 + $u['ru_stime.tv_sec'] + $u['ru_stime.tv_usec'] / 1e6;
        };
        $t = $cpu();
        $est = $svc->fillEstimate($id, ['email']);
        $this->assertLessThan(1.0, $cpu() - $t, '2000 rows estimate in under a second of CPU');
        $this->assertSame([2000, 6000], [$est['usable'], $est['pages']]);
    }

    /** @return list<string> the detail pages read, in order */
    private function detailReads(): array
    {
        return array_values(array_filter(array_column($this->reader->calls, 'url'), static fn($u) => str_contains($u, '/p/')));
    }

    public function test_gap_fill_never_starves_the_next_round(): void
    {
        // Ten entries a listing page: the fill of a round's rows costs ten times its discovery.
        [$svc, $id] = $this->ready();
        $this->perPage = 10;
        $this->pageCredits = 3;
        $svc->updateDataset($id, ['budget' => array_merge($svc->getDataset($id)->budget, ['max_credits' => 60, 'ask_credits' => 60])]);

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $urls = array_column($this->reader->calls, 'url');
        $this->assertContains('https://dir.test/list?page=3', $urls, 'round 2 still reads its listings');
        $this->assertContains('https://dir.test/list?page=4', $urls);
        $this->assertSame(['https://dir.test/list', 'https://dir.test/list?page=2', 'https://dir.test/p/1', 'https://dir.test/p/2',
            'https://dir.test/list?page=3', 'https://dir.test/list?page=4', 'https://dir.test/p/3', 'https://dir.test/p/4'], $urls,
            'each round fills at most as many pages as its discovery read');
        $run = $svc->runs($id)[0];
        $this->assertSame(40, $run->summary['newRows']);
        $this->assertLessThanOrEqual(60.0, (float) $run->summary['credits']);
    }

    public function test_gap_fill_spends_at_most_its_share_of_the_pass(): void
    {
        [$svc, $id] = $this->ready();
        $this->perPage = 10;
        $this->pageCredits = 3;
        $this->fillShare = 0.1;   // 6 of 60 credits: two detail pages in the whole pass
        $svc->updateDataset($id, ['budget' => array_merge($svc->getDataset($id)->budget, ['max_credits' => 60, 'ask_credits' => 60])]);

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame(['https://dir.test/p/1', 'https://dir.test/p/2'], $this->detailReads());
        $this->assertContains('https://dir.test/list?page=4', array_column($this->reader->calls, 'url'));
    }

    public function test_a_closing_fill_reaches_the_rows_the_rounds_left_within_the_share(): void
    {
        // 40 rows over two rounds; each round may fill 2 pages. Discovery then runs dry (a third
        // round finds nothing to read), and a closing round fills on until the share is spent:
        // 0.3 of 60 credits = 18 credits = 6 pages of 3.
        [$svc, $id] = $this->ready();
        $this->perPage = 10;
        $this->pageCredits = 3;
        $this->fillShare = 0.3;
        $svc->updateDataset($id, ['budget' => array_merge($svc->getDataset($id)->budget, ['max_credits' => 60, 'ask_credits' => 60, 'max_iterations' => 3])]);

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $urls = array_column($this->reader->calls, 'url');
        $this->assertSame(['https://dir.test/list', 'https://dir.test/list?page=2', 'https://dir.test/p/1', 'https://dir.test/p/2',
            'https://dir.test/list?page=3', 'https://dir.test/list?page=4', 'https://dir.test/p/3', 'https://dir.test/p/4',
            'https://dir.test/p/5', 'https://dir.test/p/6'], $urls, 'the closing round fills past the per-round limit');
        $run = $svc->runs($id)[0];
        $this->assertSame('no_moves', $run->summary['stopReason']);
        $this->assertSame(6, $run->summary['filled']);
        $this->assertSame(12.0 + 18.0, (float) $run->summary['credits'], 'the fill spent its 18-credit share, no more');
    }

    public function test_a_closing_fill_also_follows_sources_that_ran_dry(): void
    {
        // Round 2's listing pages are empty: the pass ends as unproductive, then the
        // closing round fills on within the share (0.3 of 60 = 18 credits = 6 pages of 3).
        [$svc, $id] = $this->ready();
        $this->perPage = 10;
        $this->pageCredits = 3;
        $this->fillShare = 0.3;
        $this->dry = true;
        $svc->updateDataset($id, ['budget' => array_merge($svc->getDataset($id)->budget, ['max_credits' => 60, 'ask_credits' => 60, 'max_iterations' => 5])]);

        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $run = $svc->runs($id)[0];
        $this->assertSame('unproductive_sources', $run->summary['stopReason']);
        $this->assertSame(['https://dir.test/p/1', 'https://dir.test/p/2', 'https://dir.test/p/3', 'https://dir.test/p/4',
            'https://dir.test/p/5', 'https://dir.test/p/6'], $this->detailReads());
        $this->assertLessThanOrEqual(18.0, (float) $run->summary['credits'] - 3.0 * 4, 'the fill stays within its share');
    }

    public function test_fill_now_is_not_limited_by_the_fill_share(): void
    {
        [$svc, $id] = $this->ready();
        $this->perPage = 10;
        $this->fillShare = 0.0;
        $loop = $svc->searchLoop();
        $loop->begin($id, ['max_passes' => 1]);
        $this->assertSame([], $this->detailReads(), 'no share: the automatic fill reads nothing');
        self::addEmail($svc, $id);
        $this->reader->calls = [];

        $loop->fill($id, ['email']);

        $this->assertCount(40, $this->detailReads());
    }

    public function test_a_fill_pass_stops_at_the_monthly_cap(): void
    {
        [$svc, $id] = $this->ready();
        $this->pageCredits = 1;
        $loop = $svc->searchLoop();
        $loop->begin($id, ['max_passes' => 1]);   // 8 credits spent this month
        self::addEmail($svc, $id);
        $svc->updateDataset($id, ['budget' => array_merge($svc->getDataset($id)->budget, ['max_credits_monthly' => 10])]);
        $this->reader->calls = [];

        $loop->fill($id, ['email']);

        $this->assertCount(2, $this->reader->calls, 'the month leaves 2 credits: two pages');
        $run = $svc->runs($id)[0];
        $this->assertSame('credit_cap', $run->haltReason);
        $this->assertSame(10.0, (float) $svc->cost('dataset', $id)->used);
    }

    public function test_a_pass_stops_at_the_monthly_cap_on_every_paid_read(): void
    {
        [$svc, $id] = $this->ready();
        $this->pageCredits = 1;
        $svc->updateDataset($id, ['budget' => array_merge($svc->getDataset($id)->budget, ['max_credits_monthly' => 3])]);

        $state = $svc->searchLoop()->begin($id, ['max_passes' => 3]);

        $this->assertCount(3, $this->reader->calls, 'listings and fills together stop at the 3 credits the month allows');
        $this->assertSame(['stopped', 'monthly_cap'], [$state->status, $state->stopReason]);
        $this->assertSame('credit_cap', $svc->runs($id)[0]->haltReason);
        $this->assertSame(['max_credits' => 3], array_intersect_key(EngineRunExecutor::passBudget($svc->getDataset($id), false, 3), ['max_credits' => 1]));
        $this->assertSame(0, EngineRunExecutor::passBudget($svc->getDataset($id), true, 0)['max_credits']);
    }

    public function test_fill_is_refused_when_out_of_credits(): void
    {
        [$svc, $id] = $this->ready();
        $loop = $svc->searchLoop();
        $loop->begin($id, ['max_passes' => 1]);
        self::addEmail($svc, $id);
        (new \App\Lib\Settings\SettingsStore($this->dir))->save('default', ['providers' => ['ujeebu' => 'k']]);
        @mkdir($this->dir . '/cache', 0777, true);
        file_put_contents($this->dir . '/cache/credits-default.json', json_encode(['plan' => 'x', 'used' => 100, 'quota' => 100, 'remaining' => 0]));
        $runs = count($svc->runs($id));
        $this->reader->calls = [];

        $state = $loop->fill($id, ['email']);

        $this->assertSame('out_of_credits', $state->error);
        $this->assertCount($runs, $svc->runs($id), 'no pass started');
        $this->assertSame([], $this->reader->calls);
        $this->assertSame('done', SearchState::fromArray($svc->getDataset($id)->search)->status, 'the search stays as it ended');
    }
}
