<?php
namespace Test\Frontier;

use App\Lib\Account\{AiRefusal, AiRefused};
use App\Lib\Harvester\CampaignOrchestrator;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Frontier\{Cursor, Frontier, FrontierStore};
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\{AiProviderFailure, FakeLlm, Llm};
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\RowEnricher;
use App\Lib\Harvester\RowNormalizer;
use App\Lib\Harvester\RunSummary;
use App\Lib\Harvester\Store\{ArrayRunRecorder, InMemoryRowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\{AiException, AiRateLimitException};

/**
 * The AI provider could not serve ScourJet (prod, 2026-12-10: its account ran out of credit and every call answered 400
 * "Your credit balance is too low"): that is the pass's failure, never the source's. A read that failed so leaves its
 * cursor as it was (failures, state, last error, position), and the pass halts on a refusal; sources blocked before this
 * was told apart open again by themselves when the frontier is next loaded for a pass, once, said in the log.
 */
final class AiProviderPauseTest extends TestCase
{
    private const BILLING = 'Your credit balance is too low to access the Anthropic API. Please go to Plans & Billing to upgrade or purchase credits.';

    private string $log = '';
    private string $oldLog = '';

    protected function setUp(): void
    {
        AiRefusal::reset();
        AiProviderFailure::reset();
        $this->log = sys_get_temp_dir() . '/sj_aipause_' . bin2hex(random_bytes(6)) . '.log';
        $this->oldLog = (string) ini_get('error_log');
        ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        AiRefusal::reset();
        ini_set('error_log', $this->oldLog);
        @unlink($this->log);
    }

    private function logged(): string
    {
        return (string) @file_get_contents($this->log);
    }

    /** What the page reader throws when the AI read of the page failed on $cause (UjeebuPageReader keeps it as the cause). */
    private static function readFailed(\Throwable $cause): \RuntimeException
    {
        return new \RuntimeException('recipe: none; ' . $cause->getMessage(), 0, new \RuntimeException('LLM extraction failed after a retry: ' . $cause->getMessage(), 0, $cause));
    }

    private static function noNext(): Paginator
    {
        return new class implements Paginator {
            public function next(string $currentUrl, int $currentPage, ?string $currentHtml = null): ?string { return null; }
        };
    }

    private static function serp(): SerpProvider
    {
        return new class implements SerpProvider {
            public function search(string $query, array $opts = []): array { return []; }
        };
    }

    /** An evaluator whose calls the provider answers, noted as ScourJet's AI client notes an answered call (TaphraLlm). */
    private static function answeredEvaluator(): Llm
    {
        return new class implements Llm {
            public function complete(array $messages, array $opts = []): string { AiProviderFailure::noteServed(); return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                AiProviderFailure::noteServed();
                return ['diminishing_returns' => true, 'next_queries' => []];
            }
        };
    }

    private function harvest(Discoverer $disc, array $seeds, FrontierStore $store, ?callable $halt = null, ?Llm $evaluatorLlm = null): RunSummary
    {
        $config = JobConfig::fromArray([
            'objective' => 'Find things',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            'dedup_key' => ['name'],
            'budget' => ['max_credits' => 100000, 'max_iterations' => 3, 'target_rows' => 0, 'plateau_tolerance_pct' => 100],
        ]);
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $evaluator = new FakeLlm();
        $evaluator->pushExtract(['diminishing_returns' => true, 'next_queries' => []]);
        $orch = new CampaignOrchestrator($disc, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'),
            new RowEnricher($scrape, 'off'), new CampaignEvaluator($evaluatorLlm ?? $evaluator, 'm'), new InMemoryRowSink(), new ArrayRunRecorder(), new CostMeter(), $config);
        $orch->useFrontierStore($store);
        if ($halt !== null) { $orch->haltWhen($halt); }
        return $orch->run(Plan::fromArray(['seed_queries' => $seeds]), 'job');
    }

    /** @return array{0:string,1:int,2:?string,3:int,4:int} state, failures, last error, pages read, page */
    private static function facts(FrontierStore $store, string $value): array
    {
        foreach ($store->stored()['cursors'] ?? [] as $c) {
            if ($c['value'] === $value) { return [$c['state'], $c['failures'], $c['last_error'], $c['pages_read'], $c['page']]; }
        }
        throw new \RuntimeException("no cursor {$value}");
    }

    // ─── The reader lets the provider's refusal through ──────────────────────

    public function test_the_extractor_lets_a_refusal_through_at_once_and_keeps_any_other_failures_cause(): void
    {
        $llm = new class implements Llm {
            public int $calls = 0;
            /** @var list<\Throwable> */
            public array $throws = [];
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array { $this->calls++; throw array_shift($this->throws); }
        };
        $refused = new AiRefused(400, self::BILLING);
        $llm->throws = [$refused];
        try {
            (new LlmExtractor($llm, 'm'))->rows('PAGE', ['name']);
            $this->fail('refused');
        } catch (\Throwable $e) {
            $this->assertSame($refused, $e, 'the refusal itself, so the read path can tell it apart');
        }
        $this->assertSame(1, $llm->calls, 'not asked again: the provider refuses every call the same way');

        $outage = new AiException('AI provider error (HTTP 529): Overloaded');
        $llm->calls = 0;
        $llm->throws = [new AiException('AI provider error (HTTP 529): Overloaded'), $outage];
        try {
            (new LlmExtractor($llm, 'm'))->rows('PAGE', ['name']);
            $this->fail('failed');
        } catch (\RuntimeException $e) {
            $this->assertSame('LLM extraction failed after a retry: AI provider error (HTTP 529): Overloaded', $e->getMessage(), 'said as before');
            $this->assertSame($outage, $e->getPrevious(), 'its cause kept');
        }
        $this->assertSame(2, $llm->calls, 'an outage is asked once more, as before');
    }

    // ─── A read the provider could not serve never counts against its source ─

    public function test_a_read_the_ai_provider_could_not_serve_leaves_its_source_as_it_was(): void
    {
        foreach ([
            'refused' => new AiRefused(400, self::BILLING),
            'rate limit' => new AiRateLimitException('Rate limit exceeded'),
            'outage' => new AiException('AI provider error (HTTP 529): Overloaded'),
            'no connection' => new AiException('cURL error: Operation timed out after 120001 milliseconds with 0 bytes received'),
        ] as $what => $cause) {
            AiRefusal::reset();
            $store = FrontierStore::inMemory('s1');
            $seeds = ['https://dir.test/list', 'https://flaky.test/list'];
            // Every pass: the AI cannot read dir.test's page; flaky.test's page fails on its own (a timeout of the site).
            foreach (range(1, Cursor::MAX_FAILURES + 1) as $_) {
                $disc = new Discoverer(self::serp(), new FakePageReader(static fn(string $url) => str_contains($url, 'dir.test')
                    ? self::readFailed($cause) : new \RuntimeException('HTTP GET failed: Operation timed out')), self::noNext());
                $summary = $this->harvest($disc, $seeds, $store);
                $errors = array_values(array_filter($disc->errors, static fn(array $e): bool => str_contains((string) ($e['url'] ?? ''), 'dir.test')));
                $this->assertNotSame([], $errors, $what . ': the failure is said');
                $this->assertSame(['ai_provider'], array_values(array_unique(array_column($errors, 'stage'))), $what . ': as the pass\'s, not the source\'s');
                $diag = $summary->retrospective['source_diagnostics'];
                $this->assertArrayNotHasKey('dir.test', $diag['last_errors'], $what . ': no error of the site\'s');
                $this->assertNotContains('dir.test', $diag['blocked'], $what . ': not taken as a site that refused us');
                $this->assertSame(['failures' => 1, 'served' => 0], array_intersect_key($summary->retrospective['ai_provider'] ?? [], ['failures' => 1, 'served' => 1]),
                    $what . ': once for the source in the pass (a rate limit tried again in it too), none answered');
            }
            $this->assertSame([Cursor::OPEN, 0, null, 0, 1], self::facts($store, 'https://dir.test/list'), $what . ': failures, state, error and place as they were');
            $this->assertSame([Cursor::BLOCKED, Cursor::MAX_FAILURES], array_slice(self::facts($store, 'https://flaky.test/list'), 0, 2),
                $what . ': a failure of the site itself still counts');
        }
    }

    public function test_a_page_whose_ai_read_always_times_out_while_the_provider_serves_the_rest_is_blocked_in_time(): void
    {
        $store = FrontierStore::inMemory('s1');
        $seeds = ['https://good.test/list', 'https://slow.test/list'];
        foreach (range(1, Cursor::MAX_FAILURES) as $pass) {
            // The good source's AI read is answered (as TaphraLlm notes an answered call); the slow one's always times out.
            $disc = new Discoverer(self::serp(), new FakePageReader(static function (string $url) use ($pass) {
                if (str_contains($url, 'slow.test')) {
                    return self::readFailed(new AiException('cURL error: Operation timed out after 120001 milliseconds with 0 bytes received'));
                }
                AiProviderFailure::noteServed();
                AiProviderFailure::noteServed();
                return FakePageReader::page([['name' => 'Good ' . $pass . ' a'], ['name' => 'Good ' . $pass . ' b']], 'markdown-llm');
            }), self::noNext());
            // The pass's other AI calls answered too (its evaluator's, as live): the provider served the pass.
            $summary = $this->harvest($disc, $seeds, $store, null, self::answeredEvaluator());
            $this->assertSame(1, $summary->retrospective['ai_provider']['failures']);
            $this->assertGreaterThanOrEqual(1, $summary->retrospective['ai_provider']['served']);
        }
        $this->assertSame([Cursor::BLOCKED, Cursor::MAX_FAILURES], array_slice(self::facts($store, 'https://slow.test/list'), 0, 2),
            'the provider served the pass: the timeout is the page\'s own, counted as any failed read');
    }

    public function test_after_a_run_of_failures_with_nothing_answered_no_further_source_is_read_in_the_pass(): void
    {
        $seeds = array_map(static fn(int $i): string => 'https://h' . $i . '.test/list', range(1, 7));
        $reads = [];
        $disc = new Discoverer(self::serp(), new FakePageReader(static function (string $url) use (&$reads) {
            $reads[] = $url;
            return self::readFailed(new AiException('AI provider error (HTTP 529): Overloaded'));
        }), self::noNext());
        $store = FrontierStore::inMemory('s1');
        $summary = $this->harvest($disc, $seeds, $store);
        $n = (int) \App\Lib\Engine\Thresholds::get('ai_provider.breaker_failures');
        $this->assertCount($n, $reads, 'no page paid for past the breaker');
        $this->assertTrue($disc->aiBroken());
        $this->assertContains('the AI that reads the pages failed ' . $n . ' reads in a row: no further page is read in this run', array_column($disc->notices, 'message'));
        $this->assertSame(['failures' => $n, 'served' => 0], array_intersect_key($summary->retrospective['ai_provider'], ['failures' => 1, 'served' => 1]));
        $this->assertSame('AI provider error (HTTP 529): Overloaded', $summary->retrospective['ai_provider']['error'] ?? null, 'self-hosted: the provider\'s words');
        foreach ($seeds as $url) {
            $this->assertSame([Cursor::OPEN, 0], array_slice(self::facts($store, $url), 0, 2), $url . ': the provider was down: never counted');
        }
        // Searches whose results are rows themselves (Maps places, job postings) and data API records need no AI read: they go on.
        $this->assertFalse($disc->waits(new Cursor(Cursor::MAPS_QUERY, 'clinics in casablanca', '', ['search_type' => 'maps'])));
        $this->assertFalse($disc->waits(new Cursor(Cursor::JOBS_QUERY, 'nurse jobs leeds', '', ['search_type' => 'jobs'])));
        $this->assertFalse($disc->waits(new Cursor(Cursor::DATA_API, 'ted: x', '')));
        $this->assertTrue($disc->waits(new Cursor(Cursor::SERP_QUERY, 'clinics directory')), 'a web search\'s results need the AI to be read');
        $this->assertTrue($disc->waits(new Cursor(Cursor::LISTING, 'https://other.test/list', 'other.test')));
        // An answered call closes it again.
        AiProviderFailure::noteServed();
        $this->assertFalse($disc->aiBroken());
    }

    public function test_a_fill_only_run_the_ai_provider_could_not_serve_says_so(): void
    {
        $schema = [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact']];
        $row = \App\Lib\Harvester\Domain\DatasetRow::fromArray(['id' => 'r1', 'datasetId' => 'ds', 'cycle' => 1, 'fields' => ['name' => 'Cabinet Un'],
            'validation' => [], 'qualityScore' => 50, 'reviewState' => 'pending', 'reviewReason' => null, 'dedupKey' => 'r1',
            'source' => ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list', 'detail_url' => 'https://dir.test/p/1'],
            'sources' => [['host' => 'dir.test', 'url' => 'https://dir.test/list', 'at' => '2026-12-10T19:50:00Z', 'detail_url' => 'https://dir.test/p/1']]]);
        $fills = new \App\Test\Support\ArrayFillStore($schema, [$row], 's1', ['dir.test']);
        $reader = new FakePageReader(static fn() => self::readFailed(new AiException('AI provider error (HTTP 529): Overloaded')));
        $config = JobConfig::fromArray(['objective' => 'Find things', 'schema' => $schema, 'dedup_key' => ['name'],
            'budget' => ['max_credits' => 100000, 'max_iterations' => 3, 'target_rows' => 0]]);
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $orch = new CampaignOrchestrator(new Discoverer(self::serp(), $reader, self::noNext()), new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'), new CampaignEvaluator(new FakeLlm(), 'm'), new InMemoryRowSink(),
            new ArrayRunRecorder(), new CostMeter(), $config);
        $orch->useGapFiller(new \App\Lib\Harvester\Entity\GapFiller($reader));
        $orch->useFillStore($fills);
        $orch->fillOnly(['phone']);

        $summary = $orch->run(Plan::fromArray(['seed_queries' => []]), 'job');

        $this->assertSame(['https://dir.test/p/1'], array_column($reader->calls, 'url'));
        $this->assertSame('fill_complete', $summary->stopReason);
        $this->assertSame(['failures' => 1, 'served' => 0], array_intersect_key($summary->retrospective['ai_provider'], ['failures' => 1, 'served' => 1]),
            'the run says the AI could not serve it (Pass\PassFinalizer)');
        $this->assertSame([], \App\Lib\Harvester\Enrich\AttemptRecord::of($fills->rows['r1']), 'no attempt: the row is filled later');
    }

    public function test_a_refusal_halts_the_pass_before_its_next_page_and_the_source_waits_as_it_was(): void
    {
        $reads = [];
        $reader = new FakePageReader(static function (string $url) use (&$reads) {
            $reads[] = $url;
            return self::readFailed(new AiRefused(400, self::BILLING));
        });
        $store = FrontierStore::inMemory('s1');
        // The pass's halt probe as EngineRunExecutor sets it in the hosted edition (AiRefusal).
        $summary = $this->harvest(new Discoverer(self::serp(), $reader, self::noNext()), ['https://a.test/list', 'https://b.test/list'], $store,
            static fn(): bool => AiRefusal::tripped() !== null);

        $this->assertNotNull(AiRefusal::tripped(), 'the read path trips the refusal it was handed');
        $this->assertTrue(AiRefusal::tripped()->cannotBill);
        $this->assertSame('halted', $summary->stopReason);
        $this->assertSame(['https://a.test/list'], $reads, 'no further page after the refusal');
        $this->assertStringContainsString("SJ ALERT: the AI provider says the account behind ScourJet's key cannot be billed (400)", $this->logged());
        foreach (['https://a.test/list', 'https://b.test/list'] as $url) {
            $this->assertSame(Cursor::OPEN, self::facts($store, $url)[0]);
            $this->assertSame(0, self::facts($store, $url)[1]);
        }
    }

    // ─── Sources blocked so before this fix open again by themselves ─────────

    /** A cursor as prod stored it on 2026-12-10, blocked after three reads the AI provider could not serve. */
    private static function blockedByTheProvider(string $url): array
    {
        $c = (new Cursor(Cursor::LISTING, $url, Cursor::hostOf($url), ['query' => 'dentists casablanca'], Cursor::FROM_PLAN))->toArray();
        return array_replace($c, ['state' => Cursor::BLOCKED, 'failures' => 3, 'page' => 4, 'next' => $url . '?page=4', 'pages_read' => 3, 'new_entities' => 41,
            'last_error' => 'LLM extraction failed after a retry: AI provider error: ' . self::BILLING]);
    }

    public function test_a_source_the_provider_blocked_opens_again_once_with_one_log_line_when_the_frontier_is_loaded_for_a_pass(): void
    {
        $blocked = self::blockedByTheProvider('https://dir.test/list');
        $own = array_replace((new Cursor(Cursor::LISTING, 'https://flaky.test/x', 'flaky.test'))->toArray(),
            ['state' => Cursor::BLOCKED, 'failures' => 3, 'last_error' => 'HTTP GET failed: Operation timed out']);
        $walled = array_replace((new Cursor(Cursor::LISTING, 'https://walled.test/x', 'walled.test'))->toArray(),
            ['state' => Cursor::BLOCKED, 'last_error' => 'blocked for scraping']);
        $store = FrontierStore::inMemory('s1', ['search_id' => 's1', 'epoch' => 'e1', 'cursors' => [$blocked, $own, $walled]]);

        $f = $store->loadForPass();

        $c = $f->get($blocked['id']);
        $this->assertSame([Cursor::OPEN, 0, null], [$c->state, $c->failures, $c->lastError], 'open again, its count and error cleared');
        $this->assertSame([4, 'https://dir.test/list?page=4', 3, 41], [$c->page, $c->next, $c->pagesRead, $c->newEntities], 'it resumes where it stood');
        $this->assertSame(Cursor::BLOCKED, $f->get($own['id'])->state, 'a source blocked by its own failures stays blocked within the search');
        $this->assertSame(Cursor::BLOCKED, $f->get($walled['id'])->state);
        $this->assertSame(1, substr_count($this->logged(), 'SJ frontier'), 'one line');
        $this->assertStringContainsString('SJ frontier: search s1: dir.test opened again (blocked by an AI provider failure, not its own): LLM extraction failed after a retry: AI provider error: '
            . self::BILLING, $this->logged());
        $this->assertSame(Cursor::OPEN, self::facts($store, 'https://dir.test/list')[0], 'kept: the repair holds even if the pass halts at once');

        $store->loadForPass();
        $store->loadForPass();
        $this->assertSame(1, substr_count($this->logged(), 'SJ frontier'), 'once');
    }

    public function test_the_repair_is_made_once_per_source(): void
    {
        // A source reopened so that then failed three times on its own, in words that look alike, is not reopened again.
        $store = FrontierStore::inMemory('s1', ['search_id' => 's1', 'epoch' => 'e1', 'cursors' => [self::blockedByTheProvider('https://dir.test/list')]]);
        $f = $store->loadForPass();
        $c = $f->all()[0];
        foreach (range(1, Cursor::MAX_FAILURES) as $_) { $c->failed('LLM extraction failed after a retry: AI provider error: max_tokens: too large'); }
        $store->save($f);
        $again = $store->loadForPass()->all()[0];
        $this->assertSame(Cursor::BLOCKED, $again->state);
        $this->assertSame(1, substr_count($this->logged(), 'SJ frontier'));
        // Find more (another search) gives it its try, as any source blocked by failures.
        $this->assertSame(Cursor::OPEN, Frontier::fromArray($store->stored(), 's2')->all()[0]->state);
    }
}
