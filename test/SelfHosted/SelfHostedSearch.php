<?php
namespace App\Test\SelfHosted;

use App\Lib\Harvester\{HarvesterConfig, HarvesterFactory};
use App\Lib\Harvester\Domain\WorkspaceContext;
use App\Lib\Harvester\Http\{HttpTransport, RetryingTransport};
use App\Lib\Harvester\Llm\{Models, TaphraLlm};
use App\Lib\Harvester\Provider\BuiltinFetchProvider;
use App\Lib\Harvester\Repository\File\FileCancellationStore;
use App\Lib\Harvester\Service\{EngineRunExecutor, RunService, RunServiceFactory};
use App\Lib\Settings\{SelfHostedBoot, SettingsStore};

/**
 * A search on a self-hosted install set up with one combination of providers, run as its workers run it, in this process:
 * the install's Settings saved as the setup's key step saves them, the process booted on them (SelfHostedBoot: the
 * environment, the AI in force), the AI client configured (HarvesterFactory::configureAi) and asked through ScourJet's own
 * clients at the stand-in AI (FakeAi, in the provider's wire format), the request planned (planAndBegin's path: the
 * request read, the setup, the source plan) and one pass run by the engine (EngineRunExecutor) whose only way out is the
 * fake web (FakeWeb: the providers' stand-ins and the made-up site; the built-in fetcher reads the site through it too).
 */
final class SelfHostedSearch
{
    public const PROMPT = 'Bakeries listed on https://bakeries.test/list with their phone number and website';

    /** Every variable a combination sets, cleared before and after. */
    public const ENV = ['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'OLLAMA_BASE_URL', 'ANTHROPIC_BASE_URL', 'OPENAI_BASE_URL', 'UJEEBU_PROD_KEY',
        'SERPER_API_KEY', 'SCRAPERAPI_KEY', 'SERPAPI_API_KEY', 'SCRAPINGBEE_API_KEY', 'ZENROWS_API_KEY', 'ZYTE_API_KEY', 'FIRECRAWL_API_KEY', 'BRIGHTDATA_API_KEY', 'SCOURJET_BUILTIN_FETCHER', 'SCOURJET_FETCH_PRIVATE', 'SJ_SETTINGS_ENV', 'SCOURJET_STORAGE'];

    /** The last service's pass executor (its last pass's AI meter: passMeter()). */
    public static ?EngineRunExecutor $executor = null;

    public static function clearEnv(): void
    {
        foreach (self::ENV as $n) { putenv($n); }
    }

    /**
     * The configurations the release gate runs (docs/self-hosted/providers.md): each its connections and its six roles, as
     * the setup and Settings save them. The AI connections are pointed at $fake (each at its own path, so a test can tell
     * which one answered): anthropic and openai at their APIs' stand-ins, an OpenAI-compatible endpoint at /compat/v1.
     * @return array<string, array{connections: array<string, array<string, mixed>>, roles: array<string, list<mixed>>}>
     */
    public static function configurations(FakeAi $fake): array
    {
        $c = [
            'ujeebu' => ['adapter' => 'ujeebu', 'key' => 'ujb-fake-key-0123456789'],
            'serper' => ['adapter' => 'serper', 'key' => 'serper-fake-key-0123'],
            'fetcher' => ['adapter' => 'builtin'],
            'serpapi' => ['adapter' => 'serpapi', 'key' => 'serpapi-fake-key-0123'],
            'scrapingbee' => ['adapter' => 'scrapingbee', 'key' => 'scrapingbee-fake-key-0123'],
            'zenrows' => ['adapter' => 'zenrows', 'key' => 'zenrows-fake-key-0123'],
            'zyte' => ['adapter' => 'zyte', 'key' => 'zyte-fake-key-0123'],
            'scraperapi' => ['adapter' => 'scraperapi', 'key' => 'scraperapi-fake-key-0123'],
            'firecrawl' => ['adapter' => 'firecrawl', 'key' => 'firecrawl-fake-key-0123'],
            'brightdata' => ['adapter' => 'brightdata', 'key' => 'brightdata-fake-key-0123'],
            'anthropic' => ['adapter' => 'anthropic', 'key' => 'sk-ant-fake-key', 'base_url' => $fake->anthropicBase()],
            'openai' => ['adapter' => 'openai', 'key' => 'sk-oa-fake-key', 'base_url' => $fake->openaiBase()],
            // A model on the person's own machine (Ollama's OpenAI-compatible API): no key, its calls free by its rates.
            'local' => ['adapter' => 'compatible', 'label' => 'Ollama', 'base_url' => $fake->compatibleBase('local'),
                'options' => ['reader_model' => 'qwen3.5:9b', 'planner_model' => 'qwen3.5:27b', 'rates' => ['input' => 0, 'output' => 0]]],
            // A cloud gateway (OpenRouter-like): a key, models of its own naming, and no rates: its dollars stay unknown.
            'router' => ['adapter' => 'compatible', 'label' => 'OpenRouter', 'base_url' => $fake->compatibleBase('router'), 'key' => 'or-fake-key-0123',
                'options' => ['reader_model' => 'meta-llama/llama-4-scout', 'planner_model' => 'deepseek/deepseek-v3']],
        ];
        $ai = static fn(string $id): array => [['connection' => $id, 'model' => '']];
        $pick = static fn(array $ids): array => array_intersect_key($c, array_flip($ids));
        return [
            'recommended: Ujeebu and Anthropic' => ['connections' => $pick(['ujeebu', 'anthropic']),
                'roles' => ['serp' => ['ujeebu'], 'page' => ['ujeebu'], 'js_page' => ['ujeebu'], 'crawl' => ['ujeebu'], 'planner' => $ai('anthropic'), 'reader' => $ai('anthropic')]],
            'independent: Serper, the built-in fetcher, OpenAI' => ['connections' => $pick(['serper', 'fetcher', 'openai']),
                'roles' => ['serp' => ['serper'], 'page' => ['fetcher'], 'js_page' => [], 'crawl' => [], 'planner' => $ai('openai'), 'reader' => $ai('openai')]],
            'independent: Serper, the built-in fetcher, a local endpoint' => ['connections' => $pick(['serper', 'fetcher', 'local']),
                'roles' => ['serp' => ['serper'], 'page' => ['fetcher'], 'js_page' => [], 'crawl' => [], 'planner' => $ai('local'), 'reader' => $ai('local')]],
            'URL only: the built-in fetcher and a local endpoint, no key at all' => ['connections' => $pick(['fetcher', 'local']),
                'roles' => ['serp' => [], 'page' => ['fetcher'], 'js_page' => [], 'crawl' => [], 'planner' => $ai('local'), 'reader' => $ai('local')]],
            'mixed: Serper then Ujeebu, the fetcher then Ujeebu, Anthropic plans, a gateway reads' => ['connections' => $pick(['ujeebu', 'serper', 'fetcher', 'anthropic', 'router']),
                'roles' => ['serp' => ['serper', 'ujeebu'], 'page' => ['fetcher', 'ujeebu'], 'js_page' => ['ujeebu'], 'crawl' => ['ujeebu'],
                    'planner' => $ai('anthropic'), 'reader' => $ai('router')]],
            'Ujeebu with OpenAI' => ['connections' => $pick(['ujeebu', 'openai']),
                'roles' => ['serp' => ['ujeebu'], 'page' => ['ujeebu'], 'js_page' => ['ujeebu'], 'crawl' => ['ujeebu'], 'planner' => $ai('openai'), 'reader' => $ai('openai')]],
            'Ujeebu with a local endpoint' => ['connections' => $pick(['ujeebu', 'local']),
                'roles' => ['serp' => ['ujeebu'], 'page' => ['ujeebu'], 'js_page' => ['ujeebu'], 'crawl' => ['ujeebu'], 'planner' => $ai('local'), 'reader' => $ai('local')]],
            'Serper, the built-in fetcher, Anthropic' => ['connections' => $pick(['serper', 'fetcher', 'anthropic']),
                'roles' => ['serp' => ['serper'], 'page' => ['fetcher'], 'js_page' => [], 'crawl' => [], 'planner' => $ai('anthropic'), 'reader' => $ai('anthropic')]],
            // The page and search APIs a person may already pay for, each on its own key.
            'ScrapingBee for search and pages, Anthropic' => ['connections' => $pick(['scrapingbee', 'anthropic']),
                'roles' => ['serp' => ['scrapingbee'], 'page' => ['scrapingbee'], 'js_page' => ['scrapingbee'], 'crawl' => [], 'planner' => $ai('anthropic'), 'reader' => $ai('anthropic')]],
            'SerpApi, ZenRows, OpenAI' => ['connections' => $pick(['serpapi', 'zenrows', 'openai']),
                'roles' => ['serp' => ['serpapi'], 'page' => ['zenrows'], 'js_page' => ['zenrows'], 'crawl' => [], 'planner' => $ai('openai'), 'reader' => $ai('openai')]],
            'Serper, Zyte API, Anthropic' => ['connections' => $pick(['serper', 'zyte', 'anthropic']),
                'roles' => ['serp' => ['serper'], 'page' => ['zyte'], 'js_page' => ['zyte'], 'crawl' => [], 'planner' => $ai('anthropic'), 'reader' => $ai('anthropic')]],
            'Serper, ScraperAPI, Anthropic' => ['connections' => $pick(['serper', 'scraperapi', 'anthropic']),
                'roles' => ['serp' => ['serper'], 'page' => ['scraperapi'], 'js_page' => ['scraperapi'], 'crawl' => [], 'planner' => $ai('anthropic'), 'reader' => $ai('anthropic')]],
            'Firecrawl for search and pages, Anthropic' => ['connections' => $pick(['firecrawl', 'anthropic']),
                'roles' => ['serp' => ['firecrawl'], 'page' => ['firecrawl'], 'js_page' => ['firecrawl'], 'crawl' => [], 'planner' => $ai('anthropic'), 'reader' => $ai('anthropic')]],
            'Bright Data for search and pages, Anthropic' => ['connections' => $pick(['brightdata', 'anthropic']),
                'roles' => ['serp' => ['brightdata'], 'page' => ['brightdata'], 'js_page' => ['brightdata'], 'crawl' => [], 'planner' => $ai('anthropic'), 'reader' => $ai('anthropic')]],
        ];
    }

    /** The install's Settings: $config's connections and roles (configurations()), nothing in the environment. @param array<string, mixed> $config */
    public static function configure(string $dir, array $config): void
    {
        self::clearEnv();
        putenv('SCOURJET_STORAGE=' . $dir);
        (new SettingsStore($dir))->save('default', ['connections' => $config['connections'], 'roles' => $config['roles']]);
    }

    /** The worker's service on $web: the process booted on the install's Settings, its passes' only way out the fake web. */
    public static function service(string $dir, HttpTransport $web): RunService
    {
        $setup = SelfHostedBoot::apply($dir);
        if (!$setup->readyToSearch()) { throw new \RuntimeException('not ready to search: ' . implode(' ', $setup->missing())); }
        HarvesterFactory::configureAi(HarvesterConfig::fromFile(dirname(__DIR__, 2) . '/app/Config/harvester.yml'));
        BuiltinFetchProvider::useTransport($web);
        $exec = new class($web) extends EngineRunExecutor {
            public function __construct(private readonly HttpTransport $web) { parent::__construct(); }
            protected function passTransport(HarvesterConfig $global): RetryingTransport
            {
                return new RetryingTransport($this->web, static function (): void {}, 1, 0.0);
            }
        };
        self::$executor = $exec;
        // As the workers build it: no meter of its own (bin/scourjet-plan.php, bin/scourjet-run.php).
        return RunServiceFactory::fileBacked($dir, new TaphraLlm(Models::fast(), null, 'planner'), $exec, false, new FileCancellationStore($dir . '/cancel'));
    }

    /**
     * The request planned and its plan's first pass run: its dataset id, its plan, its rows (each a column => value array).
     * @return array{dataset: string, plan: ?\App\Lib\Harvester\Domain\PlanVersion, rows: list<array<string, mixed>>, error: ?string}
     */
    public static function run(RunService $svc): array
    {
        $ds = $svc->createFromPrompt(WorkspaceContext::default(), self::PROMPT);
        $svc->planAndBegin($ds->id);
        $plan = $svc->getPlan($ds->id);
        $error = null;
        try {
            if ($plan !== null && $plan->status->value !== 'approved') { $svc->approvePlan($plan->id); }
            $svc->searchLoop()?->begin($ds->id, ['max_passes' => 1]);
        } catch (\Throwable $e) {
            $error = $e::class . ': ' . $e->getMessage();
        }
        $rows = array_map(static fn($r): array => (array) $r->fields, $svc->rows($ds->id));
        return ['dataset' => $ds->id, 'plan' => $svc->getPlan($ds->id), 'rows' => $rows, 'error' => $error];
    }

    public static function tearDown(): void
    {
        BuiltinFetchProvider::useTransport(null);
        \App\Lib\Settings\SelfHostedBoot::use(null);
        \App\Lib\Harvester\Provider\ProviderNotices::reset();
        \Taphra\Ai\AI::reset();
        self::clearEnv();
    }
}
