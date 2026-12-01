<?php
namespace App\Lib\Settings;

use App\Lib\Harvester\Llm\Models;
use App\Lib\Harvester\Provider\{BuiltinFetchProvider, ProviderCatalog};

/**
 * The self-hosted install's provider routing: its named connections (Connection) and, for each of the six roles
 * (Adapters::ROLES: web search, page reading, JavaScript pages, site crawls, the AI planner, the AI reader), the ordered list
 * of connections that serve it, tried in that order (fallback). An AI role's entry names its model too, so the planner and
 * the reader are chosen independently (the planner plans a search and decides between its sources: Models::strong(); the
 * reader reads pages into rows and checks them: Models::fast()). One routing mechanism: a pass's providers, the planner's
 * tools, Settings and the setup all read this.
 *
 * Read from what Settings saved (`connections`, `roles`; a role Settings never set is its default order: Ujeebu first, then
 * Serper for search, then the built-in fetcher for pages; Anthropic, then OpenAI, then an OpenAI-compatible endpoint for
 * the AI), or, for an install that never saved connections, from its earlier fields (providers.<name>, llm, fetch.builtin)
 * and the environment's keys. An entry whose connection does not exist, cannot be used (no key), or whose adapter cannot
 * hold the role (Adapters::serves) is left out. An AI role that starts on a local connection (the person's own machine or
 * network: Connection::isLocal) never falls back to a cloud one: the person's text never leaves without their saying so.
 *
 * use() puts a routing in force for the process (SelfHostedBoot); current() reads it, on a self-hosted install only.
 */
final class Routing
{
    /** The variable a process finds the first Ujeebu connection's key in (the credits page, the site guides' sync read it). */
    public const UJEEBU_ENV = 'UJEEBU_PROD_KEY';

    public const NEEDS_AI = 'Choose the AI: an Anthropic or OpenAI key, or an OpenAI-compatible endpoint (a local model on Ollama, OpenRouter, Groq...) with its models.';
    public const NEEDS_PAGES = 'Add a way to read pages: a Ujeebu key or another page provider\'s, or turn on the built-in fetcher.';
    public const NO_SEARCH = 'Web search unavailable (no search provider): a search reads only the pages its request names.';
    public const NO_JS = 'No JavaScript rendering: pages that draw their content with JavaScript may come back empty.';
    public const NO_CRAWL = 'Crawl unavailable: a site is read page by page.';

    /**
     * The default order of each role, by adapter: Ujeebu first; then the search APIs (Serper, SerpApi), then the page APIs
     * that also search (ScrapingBee, Firecrawl, Bright Data); the page APIs, the built-in fetcher last.
     */
    private const ORDER = ['serp' => ['ujeebu', 'serper', 'serpapi', 'scrapingbee', 'firecrawl', 'brightdata'],
        'page' => ['ujeebu', 'scrapingbee', 'zenrows', 'zyte', 'scraperapi', 'firecrawl', 'brightdata', 'builtin'],
        'js_page' => ['ujeebu', 'scrapingbee', 'zenrows', 'zyte', 'scraperapi', 'firecrawl', 'brightdata'], 'crawl' => ['ujeebu'],
        'planner' => ['anthropic', 'openai', 'compatible'], 'reader' => ['anthropic', 'openai', 'compatible']];

    /** The search types a search provider may serve, in the words Settings use for a missing one. */
    private const SEARCH_TYPES = ['search' => 'Web search', 'news' => 'News search', 'maps' => 'Maps search', 'jobs' => 'Jobs search', 'videos' => 'Videos search'];

    /** The Settings form's default model before the roles had defaults of their own (read as none). */
    public const LEGACY_DEFAULT_MODEL = 'claude-opus-4-8';

    private static ?self $current = null;

    /**
     * @param array<string, Connection> $connections
     * @param array<string, list<string>> $data serp, page, js_page, crawl => connection ids, in order
     * @param array<string, list<array{connection: string, model: string}>> $ai planner, reader => entries, in order
     * @param list<string> $problems what Settings hold that cannot be used, in sentences
     */
    private function __construct(
        private readonly array $connections,
        private readonly array $data,
        private readonly array $ai,
        private readonly array $problems = [],
    ) {}

    /** @param array<string, mixed> $settings what the install saved (SettingsStore::stored) @param array<string, string> $env */
    public static function fromSettings(array $settings, array $env): self
    {
        if (is_array($settings['connections'] ?? null)) {
            $connections = [];
            $problems = [];
            foreach ($settings['connections'] as $id => $c) {
                $conn = is_array($c) ? Connection::fromArray((string) $id, $c, $env) : null;
                if ($conn === null) { $problems[] = 'Connection ' . $id . ' is not one ScourJet can use.'; continue; }
                $connections[$conn->id] = $conn;
            }
            return self::withRoles($connections, is_array($settings['roles'] ?? null) ? $settings['roles'] : [], $problems);
        }
        return self::legacy($settings, $env);
    }

    /** The install's routing: what it saved under $storageDir (else the app's storage) and $env (getenv()). @param ?array<string, string> $env */
    public static function forInstall(?string $storageDir = null, ?array $env = null): self
    {
        return self::fromSettings((new SettingsStore($storageDir))->stored('default'), $env ?? (getenv() ?: []));
    }

    /**
     * The roles of $connections: each saved list, its entries checked; a role never saved, the default order.
     * @param array<string, Connection> $connections @param array<string, mixed> $roles @param list<string> $problems
     */
    public static function withRoles(array $connections, array $roles, array $problems = []): self
    {
        $data = [];
        $ai = [];
        foreach (Adapters::ROLES as $role) {
            $isAi = in_array($role, Adapters::AI_ROLES, true);
            $given = $roles[$role] ?? null;
            $entries = [];
            if (is_array($given)) {
                foreach ($given as $e) {
                    $id = is_array($e) ? (string) ($e['connection'] ?? '') : (string) $e;
                    $c = $connections[$id] ?? null;
                    if ($c === null) { $problems[] = Adapters::roleLabel($role) . ': no connection ' . $id . '.'; continue; }
                    if (!Adapters::serves($c->adapter, $role)) { $problems[] = Adapters::roleLabel($role) . ': ' . $c->label . ' cannot ' . lcfirst(Adapters::roleLabel($role)) . '.'; continue; }
                    if (!$c->usable()) { continue; }
                    $entries[] = $isAi ? ['connection' => $id, 'model' => self::modelOf($c, $role, is_array($e) ? (string) ($e['model'] ?? '') : '')] : $id;
                }
            } else {
                foreach (self::ORDER[$role] as $adapter) {
                    foreach ($connections as $c) {
                        if ($c->adapter === $adapter && $c->usable()) { $entries[] = $isAi ? ['connection' => $c->id, 'model' => self::modelOf($c, $role, '')] : $c->id; }
                    }
                }
            }
            if ($isAi) {
                $entries = array_values(array_filter($entries, static fn(array $e): bool => $e['model'] !== ''));
                // A role that starts on a local connection keeps to local ones (never a silent fallback to the cloud).
                if ($entries !== [] && $connections[$entries[0]['connection']]->isLocal()) {
                    $kept = array_values(array_filter($entries, static fn(array $e): bool => $connections[$e['connection']]->isLocal()));
                    if (count($kept) < count($entries) && is_array($given)) {
                        $problems[] = Adapters::roleLabel($role) . ': it starts on a model of your own network, so the cloud connections after it are not used (your text stays on your network).';
                    }
                    $entries = $kept;
                }
                $ai[$role] = $entries;
            } else {
                $data[$role] = array_values(array_unique($entries));
            }
        }
        return new self($connections, $data, $ai, $problems);
    }

    /**
     * The model of an AI role's entry: the one named, else the connection's own for the role (options), else its adapter's
     * default; an OpenAI-compatible endpoint given one model plans with its reader's.
     */
    private static function modelOf(Connection $c, string $role, string $named): string
    {
        $m = trim($named) !== '' ? trim($named) : trim((string) ($c->options[$role . '_model'] ?? ''));
        if ($m === '' && $c->adapter === 'compatible') { $m = trim((string) ($c->options['reader_model'] ?? '')); }
        return $m !== '' ? $m : Adapters::defaultModel($c->adapter, $role);
    }

    /**
     * An install that never saved connections: its earlier Settings fields and its environment's keys, as connections.
     * @param array<string, mixed> $s @param array<string, string> $env
     */
    private static function legacy(array $s, array $env): self
    {
        $c = [];
        $providers = (array) ($s['providers'] ?? []);
        $from = static function (string $field, string $envName) use ($providers, $env): array {
            $saved = trim((string) ($providers[$field] ?? ''));
            return $saved !== '' ? ['key' => $saved] : (trim((string) ($env[$envName] ?? '')) !== '' ? ['key_env' => $envName] : []);
        };
        if (($k = $from('ujeebu', self::UJEEBU_ENV)) !== []) { $c['ujeebu'] = ['adapter' => 'ujeebu'] + $k; }
        if (($k = $from('serper', 'SERPER_API_KEY')) !== []) { $c['serper'] = ['adapter' => 'serper'] + $k; }
        $fetch = (array) ($s['fetch'] ?? []);
        if (array_key_exists('builtin', $fetch) ? (bool) $fetch['builtin'] : (string) ($env[BuiltinFetchProvider::ENV_ON] ?? '') === '1') {
            $c['fetcher'] = ['adapter' => 'builtin'];
        }
        // The AI: the side Settings chose (llm.mode, llm.provider), else the one the environment holds a key for; then its
        // fallback side when one was turned on (llm.fallback), tried after it.
        $llm = array_diff_key((array) ($s['llm'] ?? []), ['fallback' => true]);
        if (($llm['mode'] ?? null) === null && trim((string) ($llm['provider'] ?? '')) === '') {
            $has = static fn(string $n): bool => trim((string) ($env[$n] ?? '')) !== '';
            $llm['mode'] = !$has('ANTHROPIC_API_KEY') && !$has('OPENAI_API_KEY') && $has('OLLAMA_BASE_URL') ? 'local' : 'hosted';
            $llm['provider'] = !$has('ANTHROPIC_API_KEY') && $has('OPENAI_API_KEY') ? 'openai' : 'anthropic';
        }
        $order = [];
        $fallback = (array) ($s['llm']['fallback'] ?? []);
        foreach ([[$llm, true], [$fallback, !empty($fallback['enabled'])]] as [$side, $on]) {
            $row = $on ? self::legacyAi($side, $env) : null;
            if ($row !== null && !isset($c[$row[0]])) { $c[$row[0]] = $row[1]; $order[] = $row[0]; }
        }
        $connections = [];
        foreach ($c as $id => $row) {
            $conn = Connection::fromArray($id, $row, $env);
            if ($conn !== null) { $connections[$id] = $conn; }
        }
        $ai = array_map(static fn(string $id): array => ['connection' => $id, 'model' => ''], array_values(array_filter($order, static fn(string $id): bool => isset($connections[$id]))));
        return self::withRoles($connections, $ai !== [] ? ['planner' => $ai, 'reader' => $ai] : []);
    }

    /**
     * One AI side of the earlier Settings form (llm, or llm.fallback) as a connection, or null when it holds no key.
     * @param array<string, mixed> $llm @param array<string, string> $env @return ?array{0: string, 1: array<string, mixed>}
     */
    private static function legacyAi(array $llm, array $env): ?array
    {
        if (($llm['mode'] ?? '') === 'local') {
            $endpoint = trim((string) ($llm['endpoint'] ?? '')) ?: (trim((string) ($env['OLLAMA_BASE_URL'] ?? '')) ?: 'http://localhost:11434');
            $model = trim((string) ($llm['localModel'] ?? '')) ?: 'qwen3.5:9b';
            $strong = trim((string) ($llm['localStrongModel'] ?? '')) ?: $model;
            return ['local', ['adapter' => 'compatible', 'label' => 'Ollama', 'base_url' => self::openAiPath($endpoint),
                'options' => ['reader_model' => $model, 'planner_model' => $strong, 'rates' => ['input' => 0, 'output' => 0]]]];
        }
        $provider = strtolower(trim((string) ($llm['provider'] ?? ''))) ?: 'anthropic';
        if (!in_array($provider, ['anthropic', 'openai'], true)) { return null; }
        $envName = $provider === 'openai' ? 'OPENAI_API_KEY' : 'ANTHROPIC_API_KEY';
        $saved = trim((string) ($llm['key'] ?? ''));
        if ($saved === '' && trim((string) ($env[$envName] ?? '')) === '') { return null; }
        $base = trim((string) ($env[$provider === 'openai' ? 'OPENAI_BASE_URL' : 'ANTHROPIC_BASE_URL'] ?? ''));
        return [$provider, ['adapter' => $provider, 'base_url' => $base, 'options' => array_filter([
            'reader_model' => self::ownModel($provider, (string) ($llm['model'] ?? ''), 'reader'),
            'planner_model' => self::ownModel($provider, (string) ($llm['strong_model'] ?? ''), 'planner')])]
            + ($saved !== '' ? ['key' => $saved] : ['key_env' => $envName])];
    }

    /** An Ollama address as its OpenAI-compatible API's (…/v1). */
    public static function openAiPath(string $endpoint): string
    {
        $e = rtrim(trim($endpoint), '/');
        return str_ends_with($e, '/v1') ? $e : $e . '/v1';
    }

    /** A model Settings named for $provider's $role ('' when none, the old form default as the reader's, or another provider's family). */
    private static function ownModel(string $provider, string $model, string $role): string
    {
        $model = trim($model);
        if ($role === 'reader' && $model === self::LEGACY_DEFAULT_MODEL) { return ''; }
        foreach (['anthropic', 'openai'] as $family) {
            $pattern = '/' . (string) (Adapters::of($family)['model_family'] ?? '^$') . '/';
            if ($family !== $provider && preg_match($pattern, $model) === 1) { return ''; }
        }
        return $model;
    }

    // ── What it holds ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, Connection> */
    public function connections(): array
    {
        return $this->connections;
    }

    public function connection(string $id): ?Connection
    {
        return $this->connections[$id] ?? null;
    }

    /** @return list<string> a data role's connections, in order (serp, page, js_page, crawl) */
    public function role(string $role): array
    {
        return $this->data[$role] ?? [];
    }

    /** @return list<array{connection: string, model: string}> an AI role's entries, in order (planner, reader) */
    public function aiRole(string $role): array
    {
        return $this->ai[$role] ?? [];
    }

    /** @return list<array{0: Connection, 1: string}> an AI role's connections and models, in the order they are tried */
    public function attempts(string $role): array
    {
        return array_map(fn(array $e): array => [$this->connections[$e['connection']], $e['model']], $this->aiRole($role));
    }

    /** The planner's model ('' with none). */
    public function plannerModel(): string
    {
        return (string) ($this->ai['planner'][0]['model'] ?? '');
    }

    /** The reader's model ('' with none). */
    public function readerModel(): string
    {
        return (string) ($this->ai['reader'][0]['model'] ?? '');
    }

    /** @return list<string> what Settings hold that cannot be used */
    public function problems(): array
    {
        $out = $this->problems;
        foreach ($this->connections as $c) {
            if (($p = $c->problem()) !== null) { $out[] = $p; }
        }
        return array_values(array_unique($out));
    }

    /** @return array<string, string> what a search needs and the install lacks: 'ai', 'pages' => a sentence (empty: it can search) */
    public function missing(): array
    {
        return array_filter([
            'ai' => $this->aiRole('planner') === [] || $this->aiRole('reader') === [] ? self::NEEDS_AI : null,
            'pages' => $this->role('page') === [] && $this->role('js_page') === [] ? self::NEEDS_PAGES : null,
        ], 'is_string');
    }

    /** @return list<string> the search types the web search role serves, in its connections' order */
    public function searchTypes(): array
    {
        $out = [];
        foreach ($this->role('serp') as $id) {
            array_push($out, ...Adapters::searchTypes($this->connections[$id]->adapter));
        }
        return array_values(array_unique($out));
    }

    /**
     * What the install can do less of, each in plain words (the gap badges): no web search, a search type no search
     * connection serves, no JavaScript rendering, no crawl. @return array<string, string> code => words
     */
    public function gaps(): array
    {
        $out = [];
        if ($this->role('serp') === []) {
            $out['serp'] = self::NO_SEARCH;
        } else {
            foreach (array_diff(array_keys(self::SEARCH_TYPES), $this->searchTypes()) as $type) { $out['serp_' . $type] = self::SEARCH_TYPES[$type] . ' unavailable'; }
        }
        if ($this->role('js_page') === []) { $out['js_page'] = self::NO_JS; }
        if ($this->role('crawl') === []) { $out['crawl'] = self::NO_CRAWL; }
        return $out;
    }

    // ── For a pass ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The provider catalog a pass builds its chains from (Provider\ProviderResolver): one instance per data connection (its
     * name the connection's id, its key in its variable: envName), the chains the roles' (serp, scrape: page reading, js,
     * crawl). Each adapter's price and default country are providers.yml's for its type; the zones an adapter sends its
     * requests to (Adapters' zones: Bright Data's) are the connection's, else the adapter's defaults.
     */
    public function catalog(): ProviderCatalog
    {
        $file = ProviderCatalog::configOf(dirname(__DIR__, 2) . '/Config/providers.yml');
        $byType = [];
        foreach ((array) ($file['instances'] ?? []) as $row) {
            if (!is_array($row)) { continue; }
            $t = (string) ($row['type'] ?? '');
            if (isset($row['opt_in_env']) && $t !== 'builtin') { continue; }   // a development gateway (providers.dev.yml)
            $byType[$t] ??= $row;
        }
        $instances = [];
        foreach ($this->connections as $c) {
            $type = (string) (Adapters::of($c->adapter)['catalog_type'] ?? '');
            if ($type === '') { continue; }   // an AI connection
            $base = $byType[$type] ?? [];
            $row = array_intersect_key($base, array_flip(['usd_per_1000_credits', 'usd_per_1000_calls', 'usd_per_1000_js_calls', 'default_exit_country']))
                + ['type' => $type, 'label' => $c->label];
            if ($type === 'builtin') {
                // Its "key" is its switch (1 while a role names it: env()), so it keeps its place in each role's order.
                $row['key_env'] = BuiltinFetchProvider::ENV_ON;
            } else {
                $row['key_env'] = $c->envName();
                $row['base_uri'] = $c->address();
            }
            $zones = (array) (Adapters::of($c->adapter)['zones'] ?? []);
            if ($zones !== []) {
                $row['options'] = [];
                foreach ($zones as $option => $default) {
                    $named = is_scalar($c->options[$option] ?? null) ? trim((string) $c->options[$option]) : '';
                    $row['options'][(string) $option] = $named !== '' ? $named : (string) $default;
                }
            }
            $instances[$c->id] = $row;
        }
        return ProviderCatalog::fromArray(['instances' => $instances, 'endpoints' => $this->selection()]);
    }

    /**
     * Whether the page reading role starts on a provider that reads a page as served first (Adapters::plainFirst: the built-in
     * fetcher, which runs no JavaScript; a page API that renders on demand): pages read plainly first, and a page that needs
     * its JavaScript goes on to the JavaScript pages role.
     */
    public function pagesStartPlain(): bool
    {
        $first = $this->role('page')[0] ?? null;
        $c = $first !== null ? ($this->connections[$first] ?? null) : null;
        return $c !== null && Adapters::plainFirst($c->adapter);
    }

    /** @return array<string, list<string>> the pass's provider selection: endpoint => connection ids (serp, scrape, js, crawl) */
    public function selection(): array
    {
        return ['serp' => $this->role('serp'), 'scrape' => $this->role('page'), 'js' => $this->role('js_page'), 'crawl' => $this->role('crawl')];
    }

    /**
     * The environment a process of the install runs with: each data connection's key under its variable, the first Ujeebu
     * connection's under UJEEBU_PROD_KEY too, and the built-in fetcher's switch while a role names it. @return array<string, string>
     */
    public function env(): array
    {
        $out = [];
        $used = array_merge(...array_values($this->data));
        foreach ($this->connections as $c) {
            if (Adapters::of($c->adapter)['catalog_type'] ?? null) {
                if ($c->adapter === 'builtin') { continue; }
                if ($c->key !== '') { $out[$c->envName()] = $c->key; }
                if ($c->adapter === 'ujeebu' && $c->key !== '' && !isset($out[self::UJEEBU_ENV])) { $out[self::UJEEBU_ENV] = $c->key; }
            }
        }
        foreach ($used as $id) {
            if (($this->connections[$id] ?? null)?->adapter === 'builtin') { $out[BuiltinFetchProvider::ENV_ON] = '1'; }
        }
        return $out;
    }

    /** The names of env() whose values Settings gave (a key saved there, the fetcher's switch), not the environment. @return list<string> */
    public function settingsNames(): array
    {
        $out = [];
        foreach ($this->connections as $c) {
            if ($c->keyEnv === '' && $c->key !== '' && (Adapters::of($c->adapter)['catalog_type'] ?? null)) {
                $out[] = $c->envName();
                if ($c->adapter === 'ujeebu') { $out[] = self::UJEEBU_ENV; }
            }
        }
        if (isset($this->env()[BuiltinFetchProvider::ENV_ON])) { $out[] = BuiltinFetchProvider::ENV_ON; }
        return array_values(array_unique($out));
    }

    // ── The AI ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The role a call is routed by: the planner for the model the planner is configured with or a planning model the code
     * names (Models::STRONG, a Claude Sonnet, Opus, Fable or Mythos), else the reader.
     */
    public function roleOf(string $model): string
    {
        $model = trim($model);
        if ($model !== '' && $model === $this->plannerModel()) { return 'planner'; }
        if ($model !== '' && $model === $this->readerModel()) { return 'reader'; }
        if (in_array($model, [Models::STRONG, Models::V59_STRONG], true) || preg_match('/^claude-(sonnet|opus|fable|mythos)/', $model) === 1) { return 'planner'; }
        return 'reader';
    }

    /** The model a call that names $named asks: its role's model (an adapter's own family's model as named, on its role's connection). */
    public function modelFor(string $named): string
    {
        $role = $this->roleOf($named);
        $first = $this->attempts($role)[0] ?? null;
        if ($first === null) { return $named; }
        [$c, $model] = $first;
        $pattern = (string) (Adapters::of($c->adapter)['model_family'] ?? '');
        $own = $pattern !== '' && preg_match('/' . $pattern . '/', trim($named)) === 1;
        if ($own && !in_array(trim($named), [Models::FAST, Models::STRONG, Models::V59_FAST, Models::V59_STRONG], true)) { return trim($named); }
        return $model;
    }

    /**
     * The first connection of $adapter with a key in the data roles' order (web search, pages, JavaScript pages, crawl), else
     * any of that adapter with one: the install's Ujeebu key for its balance (Credits) and its site-guide sync.
     */
    public function firstDataOf(string $adapter): ?Connection
    {
        foreach (array_diff(Adapters::ROLES, Adapters::AI_ROLES) as $role) {
            foreach ($this->role($role) as $id) {
                $c = $this->connection($id);
                if ($c !== null && $c->adapter === $adapter && $c->key !== '') { return $c; }
            }
        }
        foreach ($this->connections as $c) { if ($c->adapter === $adapter && $c->key !== '') { return $c; } }
        return null;
    }

    /** The first connection of $adapter an AI role holds, else any of that adapter (the content check's Anthropic). */
    public function firstOf(string $adapter): ?Connection
    {
        foreach (Adapters::AI_ROLES as $role) {
            foreach ($this->attempts($role) as [$c]) { if ($c->adapter === $adapter) { return $c; } }
        }
        foreach ($this->connections as $c) { if ($c->adapter === $adapter && $c->usable()) { return $c; } }
        return null;
    }

    // ── In force ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The routing this process runs on (use()), on a self-hosted install; null when none was set, and always when hosted. */
    public static function current(): ?self
    {
        return self::$current !== null && !\App\Lib\Account\Edition::isHosted() ? self::$current : null;
    }

    /** Run this process on $routing (null: none). Where a process starts (SelfHostedBoot) and a test's setup. */
    public static function use(?self $routing): void
    {
        self::$current = $routing;
    }
}
