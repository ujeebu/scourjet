<?php
namespace App\Lib\Harvester;

use Symfony\Component\Yaml\Yaml;

/** Global harvester settings (page-reading LLM, pagination, scrape escalation, feedback, pricing). */
final class HarvesterConfig
{
    /** @param array<string,mixed> $cfg */
    private function __construct(private readonly array $cfg) {}

    public static function fromFile(string $path): self
    {
        return is_readable($path) ? self::fromArray(Yaml::parseFile($path) ?? []) : self::defaults();
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(array_replace_recursive(self::DEFAULTS, $a));
    }

    public static function defaults(): self
    {
        return new self(self::DEFAULTS);
    }

    // auto_proxy is Ujeebu's smart proxy (only billed when actually needed) and is now the
    // default on every fetch/extract, so a scrape retry just re-asserts it — no premium rung.
    private const ESCALATION_DEFAULT = [['auto_proxy' => 1]];

    private const FEEDBACK_DEFAULT = [
        'ai_row_feedback' => 'auto',
        'ai_row_threshold' => 300,
        'max_ai_rows' => 50,
    ];

    /**
     * The effort of each kind of AI call (its purpose) when harvester.yml names none: little thinking for the calls made
     * by the hundred (reading a page, judging rows, checking a row's kind, classifying a text), more for planning and
     * interpreting a search. 'default': a purpose not named.
     */
    public const EFFORT_DEFAULT = [
        'default' => 'medium',
        'extract' => 'low', 'single_record' => 'low', 'judge' => 'low', 'kind_check' => 'low', 'policy' => 'low',
        'reveal' => 'low', 'audit_precheck' => 'low',
        'planner' => 'medium', 'llm' => 'medium', 'evaluator' => 'medium', 'analyst' => 'medium',
    ];

    private const DEFAULTS = [
        'reading' => [
            'llm' => ['provider' => 'anthropic', 'model' => \App\Lib\Harvester\Llm\Models::FAST, 'max_input_chars' => 32000],
            'max_chunks' => 8,
        ],
        'pagination' => ['strategy' => 'param', 'max_pages' => 10],
        'engine' => ['pages_per_round' => 2, 'queries_per_round' => 4, 'max_iterations' => JobConfig::DEFAULT_MAX_ITERATIONS],
        'cache' => ['ttl_days' => 7, 'delete_after_days' => 30, 'max_mb' => 200, 'max_total_mb' => 2048],
        'gap_fill' => ['max_share' => 0.33],
        'entity' => ['generic_token_share' => 0.05, 'generic_token_min_rows' => 3],
        'detail' => ['learn_after' => 5, 'missing_share' => 0.8, 'max_per_step' => 25, 'max_per_host_pass' => 200],
        'reveal' => ['enabled' => false, 'probe_pages' => 3, 'discovery' => true, 'driver' => \App\Lib\Harvester\Reveal\RevealDrivers::DEFAULT],
        'training' => ['log_controls' => true, 'retention_days' => 180, 'max_mb_per_day' => 50, 'dir' => null],
        'llm' => ['record' => true, 'retention_days' => 90, 'max_mb_per_run' => 100, 'max_total_mb' => 2048],
        // How much a call thinks, by its purpose, on a model that takes an effort (Llm\Effort, Llm\ModelRequest).
        'ai' => ['strong_model' => \App\Lib\Harvester\Llm\Models::STRONG, 'effort' => self::EFFORT_DEFAULT],
        'pricing' => ['ujeebu_usd_per_1000_credits' => 0.0],
        'scrape' => ['escalation' => null],
        'ujeebu' => ['router_mode' => false],
        'http' => ['timeout' => 45, 'serp_timeout' => 120, 'min_interval_ms' => 1000, 'rate_limit_cooldown' => 60, 'in_flight' => ['search' => 2, 'pages' => 4]],
    ];

    /**
     * The LLM that reads page markdown into rows when no site recipe matches.
     * @return array{provider:string,model:string,max_input_chars:int}
     */
    public function readingLlm(): array
    {
        // Self-hosted, the AI reader role's first connection and model (Settings\Routing) over the file's.
        return \App\Lib\Harvester\Llm\Models::readingOver($this->fileReadingLlm());
    }

    /** The reading LLM as harvester.yml sets it (a process's own models over it, on Anthropic), whatever the install chose. @return array{provider: string, model: string, max_input_chars: int} */
    public function fileReadingLlm(): array
    {
        $l = $this->cfg['reading']['llm'];
        // A process's own models (Llm\Models::use: a test harness sized for release 59's prices) over the file's, on Anthropic.
        $pinned = \App\Lib\Harvester\Llm\Models::pinned();
        return [
            'provider' => (string) $l['provider'],
            'model' => $pinned !== null && (string) $l['provider'] === 'anthropic' ? $pinned['fast'] : (string) $l['model'],
            'max_input_chars' => (int) $l['max_input_chars'],
        ];
    }

    /**
     * The effort of each kind of AI call, by its purpose (ai.effort: low, medium, high, xhigh or max; 'default' for a purpose
     * not named): a level that is none is left out, and a missing default is medium. Only a model that takes an effort is
     * sent it (Llm\ModelRequest). @return array<string, string>
     */
    public function aiEffort(): array
    {
        $out = [];
        foreach ((array) ($this->cfg['ai']['effort'] ?? []) as $purpose => $level) {
            $l = \App\Lib\Harvester\Llm\ModelRequest::level(is_string($level) ? strtolower(trim($level)) : null);
            if ($l !== null && is_string($purpose) && $purpose !== '') { $out[$purpose] = $l; }
        }
        return $out + ['default' => 'medium'];
    }

    /** The most tokens at unknown rates a pass may spend (ai.unpriced_tokens_per_pass; 0: no cap). */
    public function unpricedTokensPerPass(): int
    {
        return max(0, (int) ($this->cfg['ai']['unpriced_tokens_per_pass'] ?? 3000000));
    }

    /** The model the drafting roles name (ai.strong_model: Llm\Models::strong()). */
    public function strongModel(): string
    {
        $m = trim((string) ($this->cfg['ai']['strong_model'] ?? ''));
        return $m !== '' ? $m : \App\Lib\Harvester\Llm\Models::STRONG;
    }

    /** Pages each host gets per round of a pass (breadth before depth). */
    /**
     * A run worker's memory limit (worker.memory_limit, a php.ini size such as 512M): the
     * environment's SCOURJET_WORKER_MEMORY_LIMIT wins when set.
     */
    public function workerMemoryLimit(): string
    {
        $env = getenv('SCOURJET_WORKER_MEMORY_LIMIT');
        $v = is_string($env) && trim($env) !== '' ? trim($env) : trim((string) ($this->cfg['worker']['memory_limit'] ?? '512M'));
        return preg_match('/^(-1|\d+[KMG]?)$/i', $v) === 1 ? $v : '512M';
    }

    /**
     * The most passes that may run at once on this server (worker.max_passes_per_server; the
     * environment's SCOURJET_MAX_PASSES_PER_SERVER wins when set). 0: no limit (Service\PassSlots).
     */
    public function maxPassesPerServer(): int
    {
        return self::passLimit('SCOURJET_MAX_PASSES_PER_SERVER', $this->cfg['worker']['max_passes_per_server'] ?? 0);
    }

    /** The same per account, a workspace (worker.max_passes_per_account, SCOURJET_MAX_PASSES_PER_ACCOUNT). 0: no limit. */
    public function maxPassesPerAccount(): int
    {
        return self::passLimit('SCOURJET_MAX_PASSES_PER_ACCOUNT', $this->cfg['worker']['max_passes_per_account'] ?? 0);
    }

    /** A whole number of 0 or more from the environment, else from the file; anything else is 0 (no limit). */
    private static function passLimit(string $env, mixed $file): int
    {
        $e = getenv($env);
        $v = is_string($e) && trim($e) !== '' ? trim($e) : trim((string) $file);
        return ctype_digit($v) ? (int) $v : 0;
    }

    public function enginePagesPerRound(): int
    {
        return max(1, (int) $this->cfg['engine']['pages_per_round']);
    }

    /** Rounds a pass may run when the dataset sets none: a safety net behind the pass's time limit. */
    public function engineMaxIterations(): int
    {
        return max(1, (int) ($this->cfg['engine']['max_iterations'] ?? JobConfig::DEFAULT_MAX_ITERATIONS));
    }

    /** Candidates (thin rows and leads) a pass collects, as a multiple of its row target, before it only fills them (0: no bound). */
    public function engineCandidatesPerTarget(): float
    {
        return max(0.0, (float) ($this->cfg['engine']['candidates_per_target'] ?? \App\Lib\Harvester\Campaign\CampaignScheduler::CANDIDATES_PER_TARGET));
    }

    /** What makes a host a known productive source and how many a plan is given (productive_sources: min_confirmed, min_share, max_added). @return array<string, mixed> */
    public function productiveSources(): array
    {
        return (array) ($this->cfg['productive_sources'] ?? []);
    }

    /** Rows that do not count yet a pass stores, as a multiple of its row target, on every page step (0: no bound). */
    public function engineStoredCandidatesPerTarget(): float
    {
        return max(0.0, (float) ($this->cfg['engine']['stored_candidates_per_target'] ?? \App\Lib\Harvester\Campaign\CampaignScheduler::STORED_PER_TARGET));
    }

    /** New SERP queries a round of a pass runs before it reads the listings. */
    public function engineQueriesPerRound(): int
    {
        return max(1, (int) ($this->cfg['engine']['queries_per_round'] ?? 4));
    }

    /** Share of a pass's credit cap the automatic gap fill may spend (0..1). */
    public function gapFillMaxShare(): float
    {
        return max(0.0, min(1.0, (float) $this->cfg['gap_fill']['max_share']));
    }

    /**
     * When a name token is generic for a dataset (EntityResolver): carried by more than `share`
     * of its rows and by more than `min_rows` rows.
     *
     * @return array{share: float, min_rows: int}
     */
    public function entityGenericTokens(): array
    {
        $e = (array) ($this->cfg['entity'] ?? []);
        return [
            'share' => max(0.0, min(1.0, (float) ($e['generic_token_share'] ?? 0.05))),
            'min_rows' => max(0, (int) ($e['generic_token_min_rows'] ?? 3)),
        ];
    }

    /** The parked switch that turns page reveals on for a server with no config edit (SJ_PARKED_ON=page_reveals). */
    public const REVEAL_SWITCH = 'page_reveals';

    /**
     * True when detail pages are revealed (their hidden values clicked into view) for the fields they don't give plainly:
     * reveal.enabled, or the parked switch page_reveals on (app/Config/parked.json; SJ_PARKED_ON on a server).
     */
    public function revealEnabled(): bool
    {
        return (bool) ($this->cfg['reveal']['enabled'] ?? false) || Parked::on(self::REVEAL_SWITCH);
    }

    /** How reveals run: custom_js_await (default, the scroll wait its fallback), custom_js_scroll, custom_js, actions (explicit only) or auto (Reveal\RevealDrivers). */
    public function revealDriver(): string
    {
        $d = (string) ($this->cfg['reveal']['driver'] ?? \App\Lib\Harvester\Reveal\RevealDrivers::DEFAULT);
        return in_array($d, \App\Lib\Harvester\Reveal\RevealDrivers::MODES, true) ? $d : \App\Lib\Harvester\Reveal\RevealDrivers::DEFAULT;
    }

    /** True when detail pages are read by their layout's learned recipe when it has one (recipes.enabled). */
    public function recipesEnabled(): bool
    {
        return (bool) ($this->cfg['recipes']['enabled'] ?? true);
    }

    /** Pages of a layout the reading LLM reads before a recipe is induced from them (recipes.learn_pages, N). */
    public function recipesLearnPages(): int
    {
        return max(1, (int) ($this->cfg['recipes']['learn_pages'] ?? 3));
    }

    /** Every this many pages a recipe reads, one is read by the LLM too and compared (recipes.spot_every, K). */
    public function recipesSpotEvery(): int
    {
        return max(1, (int) ($this->cfg['recipes']['spot_every'] ?? 10));
    }

    /** Days a recipe (or a failure of one) is kept without a new agreeing check (recipes.expiry_days). */
    public function recipesExpiryDays(): int
    {
        return max(1, (int) ($this->cfg['recipes']['expiry_days'] ?? 30));
    }

    /** User marks of wrong values a recipe read after which it is dropped (recipes.drop_after_marks). */
    public function recipesDropAfterMarks(): int
    {
        return max(1, (int) ($this->cfg['recipes']['drop_after_marks'] ?? 1));
    }

    /** Failed recipes after which a layout is left to the LLM (recipes.max_failures). */
    public function recipesMaxFailures(): int
    {
        return max(1, (int) ($this->cfg['recipes']['max_failures'] ?? 3));
    }

    /** Pages a host is probed on before a reveal is kept or recorded as failed there. */
    public function revealProbePages(): int
    {
        return max(1, (int) ($this->cfg['reveal']['probe_pages'] ?? 3));
    }

    /** True when the reading LLM may propose a reveal recipe (once per host and page layout in 30 days). */
    public function revealDiscovery(): bool
    {
        return (bool) ($this->cfg['reveal']['discovery'] ?? true);
    }

    /** True when the controls a page reveal considers are logged as training data (Training\ControlLog; only while reveals run). */
    public function trainingLogControls(): bool
    {
        return (bool) ($this->cfg['training']['log_controls'] ?? true);
    }

    /** Days a day's control log is kept. */
    public function trainingRetentionDays(): int
    {
        return max(1, (int) ($this->cfg['training']['retention_days'] ?? 180));
    }

    /** Megabytes one day's control log may grow to. */
    public function trainingMaxMbPerDay(): int
    {
        return max(1, (int) ($this->cfg['training']['max_mb_per_day'] ?? 50));
    }

    /** Where the control log is written: training.dir, else <SCOURJET_STORAGE or storage/scourjet>/training/controls. */
    public function trainingControlsDir(): string
    {
        $dir = $this->cfg['training']['dir'] ?? null;
        if (is_string($dir) && $dir !== '') {
            return rtrim($dir, '/');
        }
        return (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 3) . '/storage/scourjet') . '/training/controls';
    }

    /** True when every LLM call of a run is recorded for an exact offline replay (Llm\LlmRecorder). */
    public function llmRecord(): bool
    {
        return (bool) ($this->cfg['llm']['record'] ?? true);
    }

    /** Days a run's LLM recording is kept. */
    public function llmRecordRetentionDays(): int
    {
        return max(1, (int) ($this->cfg['llm']['retention_days'] ?? 90));
    }

    /** Megabytes one run's LLM recording may grow to. */
    public function llmRecordMaxMbPerRun(): int
    {
        return max(1, (int) ($this->cfg['llm']['max_mb_per_run'] ?? 100));
    }

    /** Megabytes all LLM recordings together may take; past it the oldest go first. */
    public function llmRecordMaxTotalMb(): int
    {
        return max(1, (int) ($this->cfg['llm']['max_total_mb'] ?? 2048));
    }

    /** Rows a host's listings yield before it is checked for fields held on its detail pages. */
    public function detailLearnAfter(): int
    {
        return max(1, (int) $this->cfg['detail']['learn_after']);
    }

    /** Share of those rows that must lack a field (and link a detail page) for it to be read there (0..1). */
    public function detailMissingShare(): float
    {
        return max(0.0, min(1.0, (float) $this->cfg['detail']['missing_share']));
    }

    /** Most detail pages read after one listing step (and per host backlog step). */
    public function detailMaxPerStep(): int
    {
        return max(1, (int) $this->cfg['detail']['max_per_step']);
    }

    /** Most detail pages fetched on one host in a pass. */
    public function detailMaxPerHostPass(): int
    {
        return max(1, (int) ($this->cfg['detail']['max_per_host_pass'] ?? 200));
    }

    /** Most megabytes of saved pages on this server, all searches together; the oldest go first past it. */
    public function cacheMaxTotalMb(): int
    {
        return max(1, (int) $this->cfg['cache']['max_total_mb']);
    }

    /** Days a saved page stays fresh: a search reads it instead of paying for it again. */
    public function cacheTtlDays(): int
    {
        return max(1, (int) $this->cfg['cache']['ttl_days']);
    }

    /**
     * Days after it was read that a saved page is deleted, in every search, whether or not it runs again (the daily retention
     * sweep, Service\Retention\RetentionSweep). Hosted, no search reuses a page longer (Read\PageRetention).
     */
    public function cacheDeleteAfterDays(): int
    {
        return max(1, (int) ($this->cfg['cache']['delete_after_days'] ?? 30));
    }

    /** Most megabytes of saved pages per search; the oldest go first past it. */
    public function cacheMaxMb(): int
    {
        return max(1, (int) $this->cfg['cache']['max_mb']);
    }

    /**
     * Whether Ujeebu's render router is on for Scrape, Extract and Markdown (ujeebu.router_mode, default off;
     * SCOURJET_UJEEBU_ROUTER_MODE in the environment wins when set). With it on proxy_type no longer picks the
     * route, so the page reader makes no automatic proxy_type step-up.
     */
    public function ujeebuRouterMode(): bool
    {
        $e = getenv('SCOURJET_UJEEBU_ROUTER_MODE');
        $v = is_string($e) && trim($e) !== '' ? trim($e) : ($this->cfg['ujeebu']['router_mode'] ?? false);
        return filter_var($v, FILTER_VALIDATE_BOOLEAN);
    }

    /** Most chunks (LLM calls) read from one long page. */
    public function readingMaxChunks(): int
    {
        return max(1, (int) $this->cfg['reading']['max_chunks']);
    }

    /**
     * Provider HTTP settings: request timeouts (s; SERP/maps searches are slow), the minimum gap
     * between requests to one provider host (ms, shared across processes), and the wait after an
     * account rate limit (s).
     * @return array{timeout:int,serp_timeout:int,min_interval_ms:int,rate_limit_cooldown:int}
     */
    public function http(): array
    {
        $h = (array) $this->cfg['http'];
        return [
            'timeout' => max(1, (int) $h['timeout']),
            'serp_timeout' => max(1, (int) $h['serp_timeout']),
            'min_interval_ms' => max(0, (int) $h['min_interval_ms']),
            'rate_limit_cooldown' => max(0, (int) $h['rate_limit_cooldown']),
            // request kind => most in flight to one provider host across workers (0: no cap)
            'in_flight' => array_map(static fn($n): int => max(0, (int) $n), (array) ($h['in_flight'] ?? self::DEFAULTS['http']['in_flight'])),
        ];
    }

    public function paginationStrategy(): string
    {
        return (string) $this->cfg['pagination']['strategy'];
    }

    public function paginationMaxPages(): int
    {
        return (int) $this->cfg['pagination']['max_pages'];
    }

    /** @return array<string,mixed> */
    public function pricing(): array
    {
        return (array) ($this->cfg['pricing'] ?? []);
    }

    /**
     * AI row-feedback guardrail settings.
     * Merged over the `feedback:` block in harvester.yml; defaults when the block is absent.
     *
     * Keys:
     *   ai_row_feedback   – 'auto' (fire when count ≥ threshold) | 'on' (always) | 'off' (never)
     *   ai_row_threshold  – row count at which 'auto' mode activates (default 300)
     *   max_ai_rows       – maximum rows sent to the AI critic per run (default 50)
     *
     * @return array{ai_row_feedback:string,ai_row_threshold:int,max_ai_rows:int}
     */
    public function feedback(): array
    {
        $raw = $this->cfg['feedback'] ?? null;
        if ($raw === null || !is_array($raw)) {
            return self::FEEDBACK_DEFAULT;
        }
        return [
            'ai_row_feedback' => (string) ($raw['ai_row_feedback'] ?? self::FEEDBACK_DEFAULT['ai_row_feedback']),
            'ai_row_threshold' => (int) ($raw['ai_row_threshold'] ?? self::FEEDBACK_DEFAULT['ai_row_threshold']),
            'max_ai_rows' => (int) ($raw['max_ai_rows'] ?? self::FEEDBACK_DEFAULT['max_ai_rows']),
        ];
    }

    /**
     * Proxy-escalation ladder for scrape retries.
     * Each entry is a set of opts merged on top of the caller's opts for one retry.
     * Default: [['auto_proxy'=>1]] — one retry with Ujeebu's smart proxy (premium dropped; it
     * rarely helped and doubled the per-URL time). So a scrape is at most base + auto_proxy.
     * Set to an explicit empty list [] in harvester.yml to disable escalation.
     *
     * @return list<array<string,scalar>>
     */
    public function scrapeEscalation(): array
    {
        $raw = $this->cfg['scrape']['escalation'] ?? null;
        if ($raw === null) {
            return self::ESCALATION_DEFAULT;
        }
        return (array) $raw;
    }
}
