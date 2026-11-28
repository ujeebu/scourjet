<?php
namespace Test\Reveal;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Entity\GapFiller;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Read\PageCache;
use App\Lib\Harvester\Provider\{Providers, ScrapeProvider, SerpProvider, UjeebuProvider};
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Reveal\{CustomJsRevealDriver, PremiumRelay, RevealPageReader, RevealSetup, RevealVocabulary};
use App\Lib\Harvester\Service\{EngineRunExecutor, RunServiceFactory};
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Store\{ArrayRunRecorder, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\{FakePageReader, FakeScriptedScrape};
use PHPUnit\Framework\TestCase;

/**
 * A pass over a listing host whose detail pages show no phone but a "View Phone" button: the
 * detail phase drops the phone after learn_after pages, the saved pages show the control, the
 * host is probed with a reveal (the custom_js driver over a fake scrape) and its remaining rows
 * are revealed within the detail limits, as detail pages of the pass.
 */
final class RevealPassTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private string $dir;
    private FakePageReader $reader;
    private FakeScriptedScrape $scrape;
    private bool $revealOn = true;

    private const CONTROL_PAGE = '<html><body><h1>Entry</h1><a class="btn viewphone" data-type="call">View Phone</a></body></html>';

    protected function setUp(): void
    {
        // The evidence gate (on as committed) keeps a revealed value once the reveal's page is saved; this pass's fake
        // reveal saves none (RevealSetup with no page cache), so the gate is off here.
        $this->parked([], ['evidence_gate']);
        $this->dir = sys_get_temp_dir() . '/sj_reveal_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->reader = new FakePageReader(function (string $url, int $n): array {
            $hints = $this->reader->calls[$n - 1]['hints'];
            if (preg_match('#/p/(\d+)$#', $url, $m)) {
                $entry = ['name' => "Entry {$m[1]}"];
                // The revealed page shows the number; the plain one does not.
                if (preg_match('#<p class="num">([^<]+)</p>#', (string) ($hints['page_html'] ?? ''), $p)) {
                    $entry['phone'] = $p[1];
                }
                return ['fetched' => true] + FakePageReader::page([$entry], isset($hints['page_html']) ? 'html-llm' : 'markdown-llm', 'detail');
            }
            $page = preg_match('/page=(\d+)/', $url, $m) ? (int) $m[1] : 1;
            $entries = [];
            for ($j = 1; $j <= 4; $j++) {
                $e = ($page - 1) * 4 + $j;
                $entries[] = ['name' => "Entry {$e}", '_detail_url' => "https://dir.test/p/{$e}"];
            }
            return ['fetched' => true] + FakePageReader::page($entries);
        });
        $this->scrape = new FakeScriptedScrape(static function (string $url): string {
            $n = (int) substr($url, strrpos($url, '/') + 1);
            $results = ['v' => 1, 'state' => 'done', 'clicks' => 1, 'ms' => 500, 'captured' => [], 'flags' => ['barrier' => null, 'possible_premium_relay' => false],
                'log' => [['label' => 'View Phone', 'path' => 'a.btn.viewphone', 'phrase' => 'view phone', 'decision' => 'clicked', 'changed' => true]]];
            return '<html><body><p class="num">+44 20 7946 0' . str_pad((string) $n, 3, '0', STR_PAD_LEFT) . '</p><script type="application/json" id="sj-reveal" data-state="done">'
                . json_encode($results) . '</script></body></html>';
        }, 5);
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function ready(): array
    {
        $exec = new class($this) extends EngineRunExecutor {
            public function __construct(private RevealPassTest $t) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                return $this->t->orchestrator($config, $sink);
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'find things', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ]);
        $svc->updateDataset($ds->id, ['budget' => array_merge($ds->budget, ['max_iterations' => 2])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['https://dir.test/list']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    public function orchestrator(JobConfig $config, RowSink $sink): OrchestratorRunner
    {
        $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
        $pager = new class implements Paginator {
            public function next(string $u, int $p, ?string $h = null): ?string { return $p >= 4 ? null : 'https://dir.test/list?page=' . ($p + 1); }
        };
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $orch = new CampaignOrchestrator(new Discoverer($serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
            new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
            $sink, new ArrayRunRecorder(), new CostMeter(), $config);
        $orch->useGapFiller(new GapFiller($this->reader));
        $orch->detailReads(5, 0.8, 25);
        if ($this->revealOn) {
            $v = RevealVocabulary::installed();
            $orch->useReveal(new RevealSetup(new RevealPageReader($this->reader, new CustomJsRevealDriver($this->scrape, $v)), $v, null, null, PremiumRelay::installed(), 3));
        }
        return $orch;
    }

    public function test_a_host_whose_detail_pages_hide_the_phone_is_revealed_within_the_pass(): void
    {
        [$svc, $id] = $this->ready();
        // The detail pages' saved copies (the HTML their plain reads kept) show the control.
        $cache = new PageCache($this->dir . '/cache/' . $id);
        for ($i = 1; $i <= 16; $i++) {
            $cache->put("https://dir.test/p/$i", 'html-text;js', self::CONTROL_PAGE, 5, 'html');
        }
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $rows = $svc->rows($id);
        $this->assertCount(16, $rows);
        $revealed = array_values(array_filter($rows, static fn($r): bool => (string) ($r->fields['phone'] ?? '') !== ''));
        $this->assertGreaterThanOrEqual(8, count($revealed), 'the rows after the drop are revealed');
        foreach ($revealed as $r) {
            $this->assertSame('reveal', $r->fieldSources['phone'][0]['via']);
        }
        $this->assertNotEmpty($this->scrape->calls);
        $this->assertStringStartsWith('#sj-reveal-', $this->scrape->calls[0]['params']['wait_for']);
        $events = array_map(static fn($e) => $e->message, $svc->runEvents($svc->runs($id)[0]->id));
        $this->assertNotEmpty(array_filter($events, static fn(string $m): bool => str_contains($m, "dir.test's detail pages hide phone behind a click")), implode("\n", $events));
        $learned = $svc->hostKnowledge()->reveal('dir.test', '/p/{id}', Frontier::DROP_TTL);
        $this->assertSame([['selector' => 'a.btn.viewphone', 'text_pattern' => 'view phone']], $learned['recipe']['click']);
    }

    public function test_without_reveal_the_pass_is_as_before(): void
    {
        $this->revealOn = false;
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 1]);

        $this->assertSame([], $this->scrape->calls);
        foreach ($svc->rows($id) as $r) {
            $this->assertSame('', (string) ($r->fields['phone'] ?? ''));
        }
    }

    public function test_a_run_reveals_only_when_configured_and_a_scrape_provider_takes_a_script(): void
    {
        $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
        $plain = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        $ujeebu = new UjeebuProvider(new ArrayHttpTransport(), new CostMeter(), 'q', 'http://gw.test');
        $on = HarvesterConfig::fromArray(['reveal' => ['enabled' => true, 'probe_pages' => 2]]);

        $this->assertTrue(HarvesterConfig::defaults()->revealEnabled(), 'on as committed (page_reveals, since the 1.0 defaults)');
        $this->parked([], ['evidence_gate', 'page_reveals']);
        $this->assertFalse(HarvesterConfig::defaults()->revealEnabled(), 'with page_reveals off: reveal.enabled decides, off');
        $this->assertNull(EngineRunExecutor::revealSetup(HarvesterConfig::defaults(), new Providers($serp, $ujeebu, $ujeebu), $this->reader, null, null));
        $this->assertNull(EngineRunExecutor::revealSetup($on, new Providers($serp, $plain), $this->reader, null, null), 'no scrape takes a script');
        $setup = EngineRunExecutor::revealSetup($on, new Providers($serp, $plain, $ujeebu), $this->reader, null, null);
        $this->assertNotNull($setup);
        $this->assertSame(2, $setup->probePages);
        $this->assertSame('custom_js_await', $setup->reader->driver()->name(), 'the default driver');
        $this->assertNotNull($setup->discovery);
    }
}
