<?php
namespace App\Lib\Harvester;

use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Exploration\ExplorationProfile;
use App\Lib\Harvester\Exploration\ExplorationStore;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\TaphraLlm;
use App\Lib\Harvester\Paginate\CrawlerPaginator;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Paginate\ParamPaginator;
use App\Lib\Harvester\Read\PageReader;
use App\Lib\Harvester\Read\RecipeFieldMapper;
use App\Lib\Harvester\Read\UjeebuPageReader;
use App\Lib\Harvester\Steering\SteeringProfile;
use App\Lib\Harvester\Store\DbRunRecorder;
use App\Lib\Harvester\Store\RowStore;
use App\Lib\Harvester\Store\SteeringStore;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use Taphra\Ai\AI;

final class HarvesterFactory
{
    public static function orchestrator(
        JobConfig $config,
        string $job,
        CostMeter $creditMeter,
        ?LlmMeter $llmMeter = null,
        ?HarvesterConfig $global = null,
    ): CampaignOrchestrator {
        $global ??= HarvesterConfig::fromFile(__DIR__ . '/../../Config/harvester.yml');
        self::configureAi($global);

        $catalog = \App\Lib\Harvester\Provider\ProviderCatalog::installed();
        $http = Http\TransportFactory::forPass($global);   // timeouts, 429 back-off/cooldown, account-level pacing
        $knowledge = Knowledge\UjeebuKnowledge::installed();
        $providers = (new \App\Lib\Harvester\Provider\ProviderResolver($catalog, $http, $creditMeter, getenv(), $knowledge, $global->ujeebuRouterMode()))->resolve($config->providers());
        $models = $config->models();

        // Wrap scrape provider with proxy-escalation decorator once
        $scrape = new \App\Lib\Harvester\Provider\EscalatingScrapeProvider($providers->scrape, $global->scrapeEscalation(), $global->ujeebuRouterMode());

        $steering = null;
        try {
            $steering = (new SteeringStore($job))->load();
        } catch (\Throwable $e) {
            $steering = SteeringProfile::empty();
        }

        $exploration = self::explorationStore($job)->load();

        // The country each page is read from when it needs one (Read\PageCountry), as a pass reads it (EngineRunExecutor).
        $pageCountry = \App\Lib\Harvester\Service\EngineRunExecutor::pageCountryOn(\App\Lib\Harvester\Llm\ActiveLlmTape::get())
            ? \App\Lib\Harvester\Service\EngineRunExecutor::pageCountry($config, $catalog, getenv() ?: []) : null;

        $mapper = self::buildFieldMapper($global, $llmMeter);
        $reader = self::buildPageReader($global, $providers, $scrape, $knowledge, $creditMeter, $llmMeter, $mapper);
        if ($reader instanceof UjeebuPageReader) { $reader->useCountry($pageCountry); }
        $paginator = self::buildPaginator($global, $scrape);
        if ($paginator instanceof CrawlerPaginator) { $paginator->useCountry($pageCountry); }
        $discoverer = self::buildDiscoverer(
            $global,
            $providers->serp,
            $reader,
            $paginator,
            $knowledge,
            $mapper,
        );
        $discoverer->useSingleRecordExtractor($single = new SingleRecordExtractor(
            $scrape,
            new TaphraLlm($models['judge'], $llmMeter, 'single_record'),
            $models['judge'],
            $config->schema(),
            12000,
            $config->objective(),
            implode(', ', array_map('strval', array_filter((array) ($config->sources()['location'] ?? $config->sources()['serp_location'] ?? []), 'is_scalar'))),
            $llmMeter,
        ));
        $single->useReader($reader);
        $single->useCountry($pageCountry);
        $enricher = new RowEnricher($scrape);
        $enricher->useKnowledge($knowledge);   // access policy: blocked hosts never fetched
        $enricher->useCountry($pageCountry);

        $orchestrator = new CampaignOrchestrator(
            $discoverer,
            new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new TaphraLlm($models['judge'], $llmMeter, 'judge'), $models['judge']),
            $enricher,
            new CampaignEvaluator(new TaphraLlm($models['evaluator'], $llmMeter, 'evaluator'), $models['evaluator']),
            new RowStore($job),
            new DbRunRecorder(),
            $creditMeter,
            $config,
            $steering,
            $exploration,
        );
        $orchestrator->useNoticeSource(static fn(): array => $http->drainNotices());
        return $orchestrator;
    }

    public static function explorationStore(string $job): ExplorationStore
    {
        return new ExplorationStore(ExplorationStore::pathFor($job, dirname(__DIR__, 2) . '/storage/runs'));
    }

    /**
     * Register the AI providers used (default anthropic; + ollama/openai when page reading uses them). Self-hosted with a
     * routing in force (Settings\Routing), the routed calls' instead. The Anthropic client's
     * model is the reading model (harvester.yml reading.llm.model: Llm\Models::fast()) when the reading is Anthropic's, else
     * the default fast model: every structured call that pins no model of its own asks it, whatever model it names.
     */
    public static function configureAi(HarvesterConfig $global): void
    {
        // Self-hosted, the install's routing (Settings\Routing, put in force where the process started): every call goes to its
        // role's connections (TaphraLlm::routed); the AI layer knows only the reader's model, the one a structured call asks.
        if (($routing = \App\Lib\Harvester\Llm\Models::setup()) !== null) {
            AI::configure(['default_provider' => \App\Lib\Harvester\Llm\TaphraLlm::ROUTED,
                'providers' => [\App\Lib\Harvester\Llm\TaphraLlm::ROUTED => ['model' => $routing->readerModel()]]]);
            return;
        }
        $llm = $global->readingLlm();
        $providers = [
            'anthropic' => ['api_key' => getenv('ANTHROPIC_API_KEY') ?: '',
                'model' => $llm['provider'] === 'anthropic' && trim($llm['model']) !== '' ? trim($llm['model'])
                    : (\App\Lib\Harvester\Llm\Models::pinned()['fast'] ?? \App\Lib\Harvester\Llm\Models::FAST)],
        ];
        if ($llm['provider'] === 'ollama') {
            $providers['ollama'] = ['base_url' => getenv('OLLAMA_BASE_URL') ?: 'http://localhost:11434', 'model' => $llm['model']];
        } elseif ($llm['provider'] === 'openai') {
            $providers['openai'] = ['api_key' => getenv('OPENAI_API_KEY') ?: '', 'model' => $llm['model']];
        }
        AI::configure(['default_provider' => 'anthropic', 'providers' => $providers]);
    }

    /**
     * The page reader: structured data on fetched pages, else the site's Ujeebu recipe, else
     * markdown + the reading LLM (shown $examples(url): past marks on pages like it, when given). Recipe field mappings are cached next to the synced knowledge.
     */
    public static function buildPageReader(
        HarvesterConfig $global,
        \App\Lib\Harvester\Provider\Providers $providers,
        \App\Lib\Harvester\Provider\ScrapeProvider $scrape,
        ?Knowledge\UjeebuKnowledge $knowledge,
        ?CostMeter $creditMeter = null,
        ?LlmMeter $llmMeter = null,
        ?RecipeFieldMapper $mapper = null,
        ?callable $examples = null,
    ): PageReader {
        $llm = $global->readingLlm();
        $provider = $llm['provider'] === 'anthropic' || !empty($llm['routed']) ? null : $llm['provider'];
        $extractor = new LlmExtractor(new TaphraLlm($llm['model'], $llmMeter, 'extract', $provider), $llm['model'], $llm['max_input_chars']);
        $extractor->useExamples($examples);   // the workspace's past marks on pages like the one read (Feedback\LabelExamples)
        return new UjeebuPageReader(
            $providers->pages,
            $knowledge,
            $extractor,
            $mapper ?? self::buildFieldMapper($global, $llmMeter),
            $scrape,
            $creditMeter,
            $llmMeter,
            $global->readingMaxChunks(),
            $global->ujeebuRouterMode(),
        );
    }

    /**
     * Maps recipe items and SERP rows (Maps places, job postings) onto the dataset schema. Build it
     * once per run and share it between the page reader and the Discoverer: both write the same
     * mapping cache ($cacheFile: next to the synced knowledge; a pass's, Knowledge\KnowledgeScope::mappingsFile).
     */
    public static function buildFieldMapper(HarvesterConfig $global, ?LlmMeter $llmMeter = null, ?string $cacheFile = null): RecipeFieldMapper
    {
        $llm = $global->readingLlm();
        $provider = $llm['provider'] === 'anthropic' || !empty($llm['routed']) ? null : $llm['provider'];
        return new RecipeFieldMapper(
            new TaphraLlm($llm['model'], $llmMeter, 'extract', $provider),
            $llm['model'],
            $cacheFile ?? Knowledge\UjeebuKnowledge::defaultStorageDir() . '/mappings.json',
            $llmMeter,
        );
    }

    /** Discoverer default per-listing page ceiling, used only when the config sets no positive max_pages. */
    public const DEFAULT_LISTING_PAGES = 50;

    /**
     * The Discoverer for this install: its per-listing page cap comes from harvester.yml
     * `pagination.max_pages` (falls back to DEFAULT_LISTING_PAGES when unset or non-positive).
     */
    /** @param ?Knowledge\UjeebuKnowledge $knowledge site guides: access policy per host and site searches */
    public static function buildDiscoverer(HarvesterConfig $global, \App\Lib\Harvester\Provider\SerpProvider $serp, PageReader $reader, ?Paginator $paginator = null, ?Knowledge\UjeebuKnowledge $knowledge = null, ?RecipeFieldMapper $mapper = null): Discoverer
    {
        $maxPages = $global->paginationMaxPages();
        $d = new Discoverer($serp, $reader, $paginator, maxPagesPerListing: $maxPages > 0 ? $maxPages : self::DEFAULT_LISTING_PAGES);
        $d->useKnowledge($knowledge);
        $d->useFieldMapper($mapper);
        return $d;
    }

    public static function buildPaginator(HarvesterConfig $global, \App\Lib\Harvester\Provider\ScrapeProvider $scrape): Paginator
    {
        return $global->paginationStrategy() === 'crawler'
            ? new CrawlerPaginator($scrape)
            : new ParamPaginator();
    }
}
