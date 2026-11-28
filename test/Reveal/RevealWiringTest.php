<?php
namespace Test\Reveal;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, HarvesterConfig, JobConfig};
use App\Lib\Harvester\Http\{ArrayHttpTransport, RetryingTransport};
use App\Lib\Harvester\Provider\{ProviderCatalog, ProviderResolver, Providers, ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Reveal\RevealSetup;
use App\Lib\Harvester\Service\EngineRunExecutor;
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Store\{InMemoryRowSink, RowSink};
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * Reveals through the providers a real run resolves: ProviderResolver wraps every provider in a
 * fallback chain, and the reveal must still find the chain member that takes a script. When
 * reveals are on and no member does, the run says so once.
 */
final class RevealWiringTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private string $dir;
    private string|false $logged;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_reveal_wiring_' . bin2hex(random_bytes(4));
        $this->logged = ini_set('error_log', '/dev/null');   // the resolver logs providers it skips
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        ini_set('error_log', (string) $this->logged);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function on(): HarvesterConfig
    {
        return HarvesterConfig::fromArray(['reveal' => ['enabled' => true, 'probe_pages' => 2], 'training' => ['dir' => $this->dir . '/controls']]);
    }

    /** @param array<string,string> $env */
    private function resolved(array $env, array $selection = []): Providers
    {
        $catalog = ProviderCatalog::fromFile(dirname(__DIR__, 2) . '/app/Config/providers.yml');
        return (new ProviderResolver($catalog, new ArrayHttpTransport(), new CostMeter(), $env))->resolve($selection);
    }

    public function test_the_resolved_provider_chain_reveals_through_its_ujeebu_member(): void
    {
        $providers = $this->resolved(['UJEEBU_PROD_KEY' => 'k', 'SCRAPERAPI_KEY' => 'k']);
        $notices = [];
        $setup = EngineRunExecutor::revealSetup($this->on(), $providers, new FakePageReader(static fn(): array => []), null, null,
            onNotice: static function (string $m) use (&$notices): void { $notices[] = $m; });

        $this->assertNotNull($setup, 'the fallback chain fronts a provider that takes a script');
        $this->assertSame('custom_js_await', $setup->reader->driver()->name());
        $this->assertSame([], $notices);
    }

    public function test_a_chain_without_a_scripted_member_reveals_nothing_and_says_why_once(): void
    {
        $providers = $this->resolved(['SCRAPERAPI_KEY' => 'k', 'SERPER_API_KEY' => 'k']);
        $notices = [];
        $setup = EngineRunExecutor::revealSetup($this->on(), $providers, new FakePageReader(static fn(): array => []), null, null,
            onNotice: static function (string $m) use (&$notices): void { $notices[] = $m; });

        $this->assertNull($setup);
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('reveal', strtolower($notices[0]));
        $this->assertStringContainsString('script', strtolower($notices[0]));

        // Reveals off (reveal.enabled off and page_reveals, on as committed, off): nothing to say.
        $this->parked([], ['page_reveals']);
        $notices = [];
        EngineRunExecutor::revealSetup(HarvesterConfig::defaults(), $providers, new FakePageReader(static fn(): array => []), null, null,
            onNotice: static function (string $m) use (&$notices): void { $notices[] = $m; });
        $this->assertSame([], $notices);
    }

    /** The executor's own orchestrator wiring (resolver, chain, notice source); only HTTP is fake. */
    private function built(array $env, array $providers = []): CampaignOrchestrator
    {
        $exec = new class($this->on()) extends EngineRunExecutor {
            public function __construct(HarvesterConfig $g) { parent::__construct($g); }
            protected function passTransport(HarvesterConfig $global): RetryingTransport
            {
                return new RetryingTransport(new ArrayHttpTransport(), static function (float $s): void {}, 1, 0.0, static fn(): float => 1000.0);
            }
            public function build(JobConfig $c): OrchestratorRunner
            {
                return $this->buildOrchestrator($c, 'job', new InMemoryRowSink(), static function (): void {});
            }
        };
        $config = JobConfig::fromArray([
            'objective' => 'Find clinics',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact']],
            'dedup_key' => ['name'],
            'providers' => $providers,
        ]);
        foreach ($env as $k => $v) { putenv("$k=$v"); }
        try {
            $orch = $exec->build($config);
        } finally {
            foreach ($env as $k => $v) { putenv($k); }
        }
        $this->assertInstanceOf(CampaignOrchestrator::class, $orch);
        return $orch;
    }

    private static function prop(object $o, string $name): mixed
    {
        $p = new \ReflectionProperty($o, $name);
        return $p->getValue($o);
    }

    public function test_the_executor_wires_a_reveal_for_a_real_ujeebu_chain(): void
    {
        $orch = $this->built(['UJEEBU_PROD_KEY' => 'test-key']);
        $this->assertInstanceOf(RevealSetup::class, self::prop($orch, 'reveal'));
    }

    public function test_the_executor_tells_the_run_once_when_no_scrape_takes_a_script(): void
    {
        $orch = $this->built(['SCRAPERAPI_KEY' => 'test-key', 'SERPER_API_KEY' => 'test-key'], ['serp' => ['serper'], 'scrape' => ['scraperapi']]);
        $this->assertNull(self::prop($orch, 'reveal'));
        $drain = self::prop($orch, 'noticeSource');
        $first = $drain();
        $this->assertCount(1, array_filter($first, static fn(string $m): bool => str_contains(strtolower($m), 'reveal')), implode("\n", $first));
        $this->assertSame([], array_filter($drain(), static fn(string $m): bool => str_contains(strtolower($m), 'reveal')), 'said once');
    }
}
