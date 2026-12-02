<?php

namespace App\Controllers;

use App\Lib\Harvester\Http\{CurlHttpTransport, HttpTransport};
use App\Lib\Harvester\Knowledge\{KnowledgeSync, UjeebuKnowledge};
use App\Lib\Settings\{Adapters, ColumnWidths, ModelCatalog, Routing, RoutingStore, SettingsStore};

/**
 * Settings — workspace configuration: data providers (keys), the planning/
 * extraction LLM (provider, model, key), and notification routing. Keys persist
 * via SettingsStore and are used by runs; they are never rendered back (only
 * "configured" status is shown). All features are available in the community
 * build (bring-your-own-keys); the hosted Billing page is the only Cloud extra.
 */
class SettingsController extends AppController
{
    /** Test seam: transport used by "Update now" (null = real HTTP). */
    private static ?HttpTransport $knowledgeTransport = null;

    public static function useKnowledgeTransport(?HttpTransport $t): void
    {
        self::$knowledgeTransport = $t;
    }

    /** Test seam: transport used to refresh the model lists (null = curl, 2s per call: at most two calls, inside the page's 5s). */
    private static ?HttpTransport $modelTransport = null;

    public static function useModelTransport(?HttpTransport $t): void
    {
        self::$modelTransport = $t;
    }

    private function modelCatalog(): ModelCatalog
    {
        return ModelCatalog::forStorage(self::$modelTransport ?? new CurlHttpTransport(2, 2));
    }

    /**
     * The model suggestions of the model fields (Providers, Routing), from the cache only (this never waits on the network;
     * the scheduler refreshes the lists daily, and GET /settings/models on demand): hosted = Anthropic + OpenAI lists,
     * local = Ollama's.
     *
     * @return array{modelOptions: array<string,list<string>>}
     */
    private function modelVars(): array
    {
        $cat = $this->modelCatalog();
        return ['modelOptions' => [
            'hosted' => array_values(array_unique(array_merge($cat->models('anthropic'), $cat->models('openai')))),
            'local' => $cat->models('ollama'),
        ]];
    }

    /**
     * GET /settings/models?kind=hosted|local: refresh the stale lists, then the suggestions as combobox
     * options. The page asks for this after it has loaded (HTMX, 5s timeout), so a slow or failing
     * provider only means the list rendered with the page stays as it was.
     */
    public function models(): string
    {
        if (!$this->isCommunity()) {
            http_response_code(404);
            return '';
        }
        $kind  = ($_GET['kind'] ?? '') === 'local' ? 'local' : 'hosted';
        $cat   = $this->modelCatalog();
        $creds = ModelCatalog::credentials($this->store()->get($this->resolveWorkspace()->id), getenv());
        foreach ($kind === 'local' ? ['ollama'] : ['anthropic', 'openai'] as $p) {
            $cat->refreshIfStale($p, $creds[$p]);
        }
        $options = $kind === 'local'
            ? $cat->models('ollama')
            : array_values(array_unique(array_merge($cat->models('anthropic'), $cat->models('openai'))));
        return $this->renderPartial('_model_options', ['options' => $options], false);
    }

    private function knowledgeStorageDir(): string
    {
        return UjeebuKnowledge::defaultStorageDir();
    }

    private function knowledgeBundleDir(): string
    {
        return UjeebuKnowledge::defaultBundleDir();
    }

    /** Whether this install syncs the full feed of site guides (KnowledgeSync::allowed: hosted, or a Ujeebu key). */
    private function knowledgeSyncs(): bool
    {
        $hosted = \App\Lib\Account\Edition::isHosted();
        return KnowledgeSync::allowed($hosted, $hosted ? [] : $this->store()->get($this->resolveWorkspace()->id), getenv());
    }

    /** @return array<string,mixed> view vars for the Tool knowledge card */
    private function knowledgeVars(?array $result = null): array
    {
        $k = UjeebuKnowledge::load($this->knowledgeStorageDir(), $this->knowledgeBundleDir());
        return [
            'kVersion'  => $k->version(),
            'kSyncedAt' => $k->syncedAt(),
            'kCounts'   => $k->counts(),
            'kResult'   => $result,
            'kSyncs'    => $this->knowledgeSyncs(),
        ];
    }

    public function syncKnowledge(): string
    {
        // Without a Ujeebu key (self-hosted) nothing is fetched: the install keeps the site guides it ships with.
        $result = $this->knowledgeSyncs()
            ? KnowledgeSync::run(
                $this->knowledgeStorageDir(),
                self::$knowledgeTransport ?? new CurlHttpTransport(),
                $this->knowledgeBundleDir()
            )
            : ['ok' => false, 'needs_key' => true, 'version' => '', 'changes' => [], 'error' => null];
        $vars = $this->knowledgeVars($result);
        if ($this->isHtmx()) {
            http_response_code(200);
            return $this->renderPartial('_knowledge', $vars, false);
        }
        $_GET['tab'] = 'providers';
        return $this->page('index', $this->indexVars($result));
    }

    /**
     * Whether Settings offers email as a channel. Self-hosted: always (Email delivery is set on this
     * page). Hosted: only when the server has an SMTP server (SJ_SMTP_*); a hosted account cannot set
     * one, so without it an email alert would never be sent and the channel is not offered.
     */
    private function emailOffered(): bool
    {
        return $this->isCommunity() || \App\Lib\Notify\Mailer::serverSends();
    }

    private function store(): SettingsStore
    {
        return new SettingsStore();
    }

    public function index(): string
    {
        return $this->page('index', $this->indexVars() + [
            'saved' => isset($_GET['saved']) ? (string) $_GET['saved'] : '',
        ]);
    }

    /** @return array<string,mixed> full vars for the settings page (also used by the no-JS knowledge fallback) */
    private function indexVars(?array $knowledgeResult = null): array
    {
        $this->viewTitle = 'Settings · ScourJet';
        // The providers, their routing and the AI limit exist only in the bring-your-own-keys community edition; hosted
        // manages keys for the person, so those tabs hide.
        $allowed = $this->isCommunity()
            ? ['providers', 'routing', ...(self::sourcesShown() ? ['sources'] : []), 'llm', 'notifications']
            : ['notifications'];
        // Self-hosted behind its gate: the admin's password and where the data lives.
        if (\App\Lib\Local\LocalSession::signedIn()) { $allowed = [...$allowed, 'password', 'data']; }
        $tab = $_GET['tab'] ?? $allowed[0];
        if (!in_array($tab, $allowed, true)) {
            $tab = $allowed[0];
        }
        return $this->vars($tab, [], []) + $this->knowledgeVars($knowledgeResult);
    }

    /** The vars every tab renders with: the settings (secrets masked), the routing's view, the model suggestions. @return array<string, mixed> */
    private function vars(string $tab, array $errors, array $values): array
    {
        $s = $this->store()->get($this->resolveWorkspace()->id);
        unset($values['pass'], $values['key']);   // a password or a key is never echoed back, not even after a failed save
        return [
            'tab'              => $tab,
            'settings'         => $this->maskKeys($s),
            'isCommunity'      => $this->isCommunity(),
            'errors'           => $errors,
            'values'           => $values,
            'mailPassSaved'    => ($s['mail']['pass'] ?? '') !== '',
            'emailOffered'     => $this->emailOffered(),
        ] + ($this->isCommunity() ? self::routingVars($this->routingStore()) : [])
          + ($this->isCommunity() && self::sourcesShown() ? ['dataSources' => $this->dataSourceSettings()] : []) + $this->modelVars();
    }

    /**
     * Whether Settings has its Data sources tab: self-hosted (hosted customers do not choose sources: the operator's approved
     * list is theirs), while data APIs are on (the parked data_apis).
     */
    public static function sourcesShown(): bool
    {
        return !\App\Lib\Account\Edition::isHosted() && \App\Lib\Engine\DataApi\DataApis::on();
    }

    private function dataSourceSettings(): \App\Lib\Settings\DataSourceSettings
    {
        return new \App\Lib\Settings\DataSourceSettings($this->store(), $this->resolveWorkspace()->id);
    }

    /**
     * POST /settings/sources: Settings > Data sources, one form: each data API the page showed (shown[]) on or off (on[]),
     * the keys typed (key[<id>]; blank keeps the saved one), the saved keys to remove (clear[]). A key that does not look like
     * one is refused with its API, nothing of that API saved; the others are. New plans and runs read the choice.
     */
    public function saveSources(): string
    {
        if (!$this->isCommunity() || !self::sourcesShown()) { http_response_code(404); return ''; }
        $list = static fn(string $k): array => array_values(array_filter(is_array($_POST[$k] ?? null) ? $_POST[$k] : [], 'is_string'));
        $keys = array_filter(is_array($_POST['key'] ?? null) ? $_POST['key'] : [], 'is_string');
        $errors = $this->dataSourceSettings()->save(\App\Lib\Engine\DataApi\DataApis::installed(), $list('shown'), $list('on'), $keys, $list('clear'));
        if ($errors !== []) {
            $named = [];
            foreach ($errors as $id => $why) { $named['key.' . $id] = $why; }
            return $this->settingsResponse('sources', $named, ['shown' => $list('shown'), 'on' => $list('on')], null);
        }
        return $this->settingsResponse('sources', [], [], 'Data sources saved. New plans and runs use them.');
    }

    private function routingStore(): RoutingStore
    {
        return new RoutingStore($this->store(), $this->resolveWorkspace()->id);
    }

    /**
     * The routing's view (Settings, the setup): the connections, each role's list as it is in force (a role never saved shows
     * its default order), the roles saved, the gaps in plain words, what a search lacks, what cannot be used.
     * @return array{routing: Routing, savedRoles: array<string, mixed>, gaps: array<string, string>, missing: array<string, string>, problems: list<string>}
     */
    public static function routingVars(RoutingStore $store): array
    {
        $r = $store->routing();
        return ['routing' => $r, 'savedRoles' => $store->savedRoles(), 'gaps' => $r->gaps(), 'missing' => $r->missing(), 'problems' => $r->problems()];
    }

    /**
     * POST /settings/connections: a connection added or changed (its name, provider, key or the environment variable that
     * holds it, its address, for an OpenAI-compatible endpoint its models, its rates and its JSON mode, for Bright Data its
     * Web Unlocker and SERP API zones). A new connection
     * joins the end of every role its provider can hold, unless the roles were set by hand.
     */
    public function saveConnection(): string
    {
        if (!$this->isCommunity()) { http_response_code(404); return ''; }
        $in = static fn(string $k): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
        $adapter = $in('adapter');
        $id = strtolower($in('id')) ?: $adapter;
        $key = $in('key');
        $errors = [];
        if ($key !== '' && (strlen($key) < 8 || strlen($key) > 400 || preg_match('/\s/', $key) === 1)) { $errors['key'] = 'That does not look like a valid API key.'; }
        if ($in('key_env') !== '' && !\App\Lib\Settings\Connection::validKeyEnv($in('key_env'))) {
            $errors['key_env'] = 'Name an environment variable of capital letters, digits and underscores that ends in _KEY or _TOKEN, like OPENROUTER_API_KEY.';
        }
        $base = $in('base_url');
        if ($base !== '' && (!filter_var($base, FILTER_VALIDATE_URL) || preg_match('#^https?://#i', $base) !== 1)) { $errors['base_url'] = 'Enter the address, like http://localhost:11434/v1.'; }
        $options = [];
        if ($adapter === 'compatible') {
            foreach (['planner_model', 'reader_model'] as $m) { $options[$m] = $in($m); }
            if ($options['reader_model'] === '') { $errors['reader_model'] = 'Name the model that reads the pages (the endpoint\'s own name for it).'; }
            if ($options['planner_model'] === '') { $options['planner_model'] = $options['reader_model']; }
            if ($in('rate_in') !== '' || $in('rate_out') !== '') {
                if (!is_numeric($in('rate_in')) || !is_numeric($in('rate_out')) || (float) $in('rate_in') < 0 || (float) $in('rate_out') < 0) {
                    $errors['rates'] = 'Give both rates in dollars per million tokens, like 0.15 and 0.60 (0 and 0 for a model on your own machine).';
                } else {
                    $options['rates'] = ['input' => (float) $in('rate_in'), 'output' => (float) $in('rate_out')];
                }
            }
            $options['json'] = $in('json') === 'object' ? 'object' : '';
        } elseif ($adapter === 'brightdata') {
            // The zones its requests go to: empty, Bright Data's default names for an account's first zones.
            foreach (['zone', 'serp_zone'] as $z) {
                if ($in($z) !== '' && \App\Lib\Harvester\Provider\BrightDataProvider::zoneName($in($z)) === null) {
                    $errors[$z] = 'Name the zone as Bright Data shows it: letters, digits, _ and -, like ' . ($z === 'zone' ? 'web_unlocker1' : 'serp_api1') . '.';
                }
                $options[$z] = $in($z);
            }
        } elseif (in_array($adapter, ['anthropic', 'openai'], true)) {
            foreach (['planner_model', 'reader_model'] as $m) {
                $model = $in($m);
                $family = '/' . (string) (Adapters::of($adapter)['model_family'] ?? '.') . '/';
                if ($model !== '' && preg_match($family, $model) !== 1) {
                    $errors[$m] = 'That is not ' . ($adapter === 'openai' ? 'an OpenAI' : 'an Anthropic') . ' model. Leave it empty for its default ('
                        . Adapters::defaultModel($adapter, $m === 'planner_model' ? 'planner' : 'reader') . ').';
                }
                $options[$m] = $model;
            }
        }
        if ($errors === []) {
            $why = $this->routingStore()->put($id, ['adapter' => $adapter, 'label' => $in('label'), 'key' => $key, 'key_env' => $in('key_env'),
                'base_url' => $base, 'options' => $options]);
            if ($why !== null) { $errors['connection'] = $why; }
        }
        if ($errors !== []) { return $this->settingsResponse('providers', $errors, $_POST, null); }
        return $this->settingsResponse('providers', [], [], Adapters::label($adapter) . ' connection saved.');
    }

    /** POST /settings/connections/remove: a connection removed, and from every role. */
    public function removeConnection(): string
    {
        if (!$this->isCommunity()) { http_response_code(404); return ''; }
        $id = is_string($_POST['id'] ?? null) ? trim($_POST['id']) : '';
        $this->routingStore()->remove($id);
        return $this->settingsResponse('providers', [], [], 'Connection removed.');
    }

    /**
     * POST /settings/connections/check: a connection's check, on click: free (a models list, an account) or, for Serper, one
     * search of the person's credits, as the button says before it is clicked (Adapters::check). The line HTMX swaps in.
     */
    public function checkConnection(): string
    {
        if (!$this->isCommunity()) { http_response_code(404); return ''; }
        $id = is_string($_POST['id'] ?? null) ? trim($_POST['id']) : '';
        $c = $this->routingStore()->routing()->connection($id);
        $r = $c === null ? ['ok' => false, 'text' => 'No connection by that name.'] : \App\Lib\Local\KeyChecks::connection($c);
        http_response_code(200);
        $cls = $r['ok'] === true ? 'ok' : ($r['ok'] === false ? 'err' : 'warn');
        return '<span class="msg ' . $cls . ' bare" role="status">' . htmlspecialchars($r['text'], ENT_QUOTES, 'UTF-8') . '</span>';
    }

    /**
     * POST /settings/roles: the six roles' ordered lists (roles[role][] = connection id, in order; AI roles' models in
     * models[role][]). An entry its connection cannot hold is left out; a role left empty stays empty.
     */
    public function saveRoles(): string
    {
        if (!$this->isCommunity()) { http_response_code(404); return ''; }
        $posted = is_array($_POST['roles'] ?? null) ? $_POST['roles'] : [];
        $models = is_array($_POST['models'] ?? null) ? $_POST['models'] : [];
        $roles = [];
        foreach (Adapters::ROLES as $role) {
            $list = [];
            foreach (array_values((array) ($posted[$role] ?? [])) as $i => $id) {
                if (!is_string($id) || trim($id) === '') { continue; }
                $list[] = in_array($role, Adapters::AI_ROLES, true)
                    ? ['connection' => trim($id), 'model' => is_string($models[$role][$i] ?? null) ? trim($models[$role][$i]) : ''] : trim($id);
            }
            $roles[$role] = $list;
        }
        $this->routingStore()->saveRoles($roles);
        return $this->settingsResponse('routing', [], [], 'Routing saved. New passes use it.');
    }

    /** POST /settings/llm: the monthly AI limit (USD, 0 = none): the Costs gauge and the run gate. */
    public function saveLlm(): string
    {
        // Dollars and cents (Dollars::limit: "10", "2.50", "0.35"), never more than two decimals.
        $limit = \App\Lib\Account\Dollars::limit($_POST['budget_monthly_usd'] ?? '0');
        if ($limit === null) {
            return $this->settingsResponse('llm', ['budget_monthly_usd' => 'Give an amount in dollars, like 10 or 2.50. 0 means no limit.'], $_POST, null);
        }
        $this->store()->save($this->resolveWorkspace()->id, ['llm' => ['budget_monthly_usd' => $limit]]);
        return $this->settingsResponse('llm', [], $_POST, 'AI limit saved.');
    }

    /** The data providers whose key the onboarding box and a quick key form save (adapter => label). */
    private const PROVIDERS = ['ujeebu' => 'Ujeebu', 'serper' => 'Serper'];

    /**
     * POST /settings/providers: a Ujeebu or Serper key saved (the onboarding box posts it as `ujeebu`; a quick form as `key`):
     * the provider's connection of its own name made or given the key.
     */
    public function saveProvider(): string
    {
        $provider = isset($_POST['provider']) && isset(self::PROVIDERS[$_POST['provider']]) ? (string) $_POST['provider'] : 'ujeebu';
        $key      = trim((string) ($_POST['key'] ?? $_POST['ujeebu'] ?? ''));
        $label    = self::PROVIDERS[$provider];
        $present  = ($this->routingStore()->routing()->connection($provider)?->key ?? '') !== '';
        $errors = [];
        if ($key === '' && !$present) {
            $errors['key'] = 'Enter your ' . $label . ' API key.';
        } elseif ($key !== '' && (strlen($key) < 8 || preg_match('/\s/', $key))) {
            $errors['key'] = 'That does not look like a valid API key.';
        }
        if ($errors === [] && $key !== '' && ($why = $this->routingStore()->put($provider, ['adapter' => $provider, 'key' => $key])) !== null) { $errors['key'] = $why; }
        if ($errors) {
            return $this->settingsResponse('providers', $errors, ['provider' => $provider], null);
        }
        return $this->settingsResponse('providers', [], ['provider' => $provider], $label . ' key saved.');
    }

    /** POST /settings/search: whether a search starts right away under the "ask me past" limit (SearchLoop::asksFirst). */
    /** The Details panel's narrowest and widest widths (spec 2.1); the window's own bounds are the page's to keep. */
    public const PANEL_MIN = 320;
    public const PANEL_MAX = 640;

    /**
     * POST /settings/ui: the Details panel's state on the workbook (spec 2.7), kept for the person (hosted: one person a
     * workspace) so the page renders it at first paint: panel_open (1 or 0) and panel_width (px, 320 to 640; 0 or
     * absent: the default for the window), and slash (1 or 0: "/" puts the focus in a search's composer, spec 2.6); and a
     * search's column widths (spec item 16): col_widths_ds (the id of a search of the person's workspace; any other is a
     * 404 and nothing is saved) with col_widths (a JSON object, column name => px; {} clears), kept by ColumnWidths. Only
     * these keys; anything else is ignored. 204, no body; the Settings page's own switch (slash, HTMX) gets "Saved."
     */
    public function saveUi(): string
    {
        if ($this->saveColWidths() === false) {
            http_response_code(404);
            return '';
        }
        $panel = [];
        if (isset($_POST['panel_open'])) { $panel['open'] = (string) $_POST['panel_open'] === '1'; }
        if (isset($_POST['panel_width']) && is_numeric($_POST['panel_width'])) {
            $w = (int) $_POST['panel_width'];
            $panel['width'] = $w <= 0 ? null : max(self::PANEL_MIN, min(self::PANEL_MAX, $w));
        }
        // The "/" shortcut to the composer (spec 2.6, WCAG 2.1.4: a single-character shortcut can be turned off).
        if (isset($_POST['slash'])) { $panel['slash'] = (string) $_POST['slash'] === '1'; }
        if ($panel !== []) { $this->store()->save($this->resolveWorkspace()->id, ['ui' => ['panel' => $panel]]); }
        if (isset($panel['slash']) && $this->isHtmx()) {
            http_response_code(200);
            return '<span class="msg ok bare" role="status">Saved. ' . ($panel['slash'] ? 'Type / to jump to the message box.' : '/ is a plain key now.') . '</span>';
        }
        http_response_code(204);
        return '';
    }

    /**
     * A search's column widths from the post: null when none were sent, false when the search is not one of the person's
     * workspace (refused, nothing saved), true when saved. Widths that are no JSON object save nothing.
     */
    private function saveColWidths(): ?bool
    {
        if (!isset($_POST['col_widths_ds'])) { return null; }
        $ds = is_string($_POST['col_widths_ds']) ? $_POST['col_widths_ds'] : '';
        $wid = $this->resolveWorkspace()->id;
        try {
            $owned = preg_match(DatasetController::ID_PATTERN, $ds) === 1 && \App\Lib\Harvester\Service\RunServiceProvider::resolve()->getDataset($ds)->workspaceId === $wid;
        } catch (\RuntimeException $e) {
            $owned = false;   // no such search (or not this workspace's, hosted)
        }
        if (!$owned) { return false; }
        $cols = is_string($_POST['col_widths'] ?? null) ? json_decode($_POST['col_widths'], true) : null;
        if (!is_array($cols)) { return true; }
        $ui = ColumnWidths::with((array) ($this->store()->get($wid)['ui'] ?? []), $ds, $cols, \App\Lib\Clock::now());
        $this->store()->save($wid, ['ui' => ['col_widths' => $ui['col_widths']]]);
        return true;
    }

    /** The Details panel's saved state: open (default true) and width (null: the window's default). @return array{open:bool, width:?int} */
    public static function panelState(array $settings): array
    {
        $p = (array) ($settings['ui']['panel'] ?? []);
        $w = isset($p['width']) && is_numeric($p['width']) ? max(self::PANEL_MIN, min(self::PANEL_MAX, (int) $p['width'])) : null;
        return ['open' => !array_key_exists('open', $p) || (bool) $p['open'], 'width' => $w, 'slash' => !array_key_exists('slash', $p) || (bool) $p['slash']];
    }

    public function saveSearch(): string
    {
        $this->store()->save($this->resolveWorkspace()->id, ['search' => ['start_right_away' => !empty($_POST['start_right_away'])]]);
        return $this->settingsResponse('notifications', [], [], 'Saved.');
    }

    /** Exports: each value's own page as a column of its own (<column>_source), off by default (ExportService::valueSources). */
    public function saveExport(): string
    {
        $this->store()->save($this->resolveWorkspace()->id, ['export' => ['value_sources' => !empty($_POST['value_sources'])]]);
        return $this->settingsResponse('notifications', [], [], 'Saved.');
    }

    public function saveNotifications(): string
    {
        $wid = $this->resolveWorkspace()->id;
        $errors = [];
        $email = trim($_POST['email'] ?? '');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Enter a valid email address.';
        }
        $webhook = trim($_POST['webhook'] ?? '');
        // The server calls it: a public http(s) address only, never a private network, itself or a metadata service
        // (OutboundUrl; checked again before each call).
        if ($webhook !== '' && ($why = \App\Lib\Net\OutboundUrl::refusal($webhook)) !== null) {
            $errors['webhook'] = $why;
        }
        // Community has no account email — if any event routes to email, an address
        // is required here (it persists and prepopulates on subsequent visits).
        $wantsEmail = false;
        $offered = $this->emailOffered() ? ['email', 'slack'] : ['slack'];
        foreach ((array) ($_POST['events'] ?? []) as $channels) {
            if (!in_array('email', $offered, true)) { break; }
            if (is_array($channels) && !empty($channels['email'])) { $wantsEmail = true; break; }
        }
        $storedEmail = $this->store()->get($wid)['notifications']['email'] ?? '';
        if ($wantsEmail && $email === '' && $storedEmail === '' && !isset($errors['email'])) {
            $errors['email'] = 'Add an email address to receive email alerts.';
        }
        if ($errors) {
            return $this->settingsResponse('notifications', $errors, $_POST, null);
        }

        // Keep the previously stored email when the field is left blank (so the one
        // entered once is reused as the workspace contact).
        if ($email === '') { $email = $storedEmail; }

        $events = [];
        foreach (($_POST['events'] ?? []) as $event => $channels) {
            if (!is_array($channels)) { continue; }
            $events[(string) $event] = array_values(array_intersect(
                array_map('strval', array_keys($channels)),
                $offered
            ));
        }
        $this->store()->save($wid, ['notifications' => [
            'events'  => $events,
            'webhook' => $webhook,
            'email'   => $email,
        ]]);
        return $this->settingsResponse('notifications', [], $_POST, 'Notification settings saved.');
    }

    /**
     * The Email delivery fields from a POST, validated into $errors. The password is only in the
     * result when one was typed (blank keeps the saved one).
     *
     * @param array<string,string> $errors
     * @return array<string,string>
     */
    private function parseMail(array $src, array &$errors): array
    {
        $t = static fn(string $k): string => trim((string) ($src[$k] ?? ''));
        $out = [
            'host' => $t('host'), 'port' => $t('port'), 'user' => $t('user'),
            'from' => $t('from'), 'from_name' => $t('from_name'),
            'secure' => in_array($t('secure'), ['none', 'starttls', 'ssl'], true) ? $t('secure') : 'starttls',
        ];
        if ($out['host'] !== '' && !preg_match('/^[A-Za-z0-9.-]+$/', $out['host'])) {
            $errors['host'] = 'Enter a host name, like smtp.example.com.';
        }
        if ($out['port'] !== '' && (!ctype_digit($out['port']) || (int) $out['port'] < 1 || (int) $out['port'] > 65535)) {
            $errors['port'] = 'Enter a port number, like 587.';
        }
        if ($out['from'] !== '' && !filter_var($out['from'], FILTER_VALIDATE_EMAIL)) {
            $errors['from'] = 'Enter a valid email address.';
        }
        $pass = (string) ($src['pass'] ?? '');
        if ($pass !== '') { $out['pass'] = $pass; }
        return $out;
    }

    /** POST /settings/mail: save Email delivery (the password goes to the settings store, write-only). */
    public function saveMail(): string
    {
        if (!$this->isCommunity()) { http_response_code(404); return ''; }
        $errors = [];
        $patch = $this->parseMail($_POST, $errors);
        if ($errors) {
            return $this->settingsResponse('notifications', $errors, $_POST, null);
        }
        $this->store()->save($this->resolveWorkspace()->id, ['mail' => $patch]);
        return $this->settingsResponse('notifications', [], $_POST, 'Email delivery saved.');
    }

    /**
     * POST /settings/mail/test: send the test email with the form's settings over the saved ones
     * (so it can be tried before saving), to the typed address or else the notification email.
     * The result shows under the button: green when it went, red with the server's reason when not.
     */
    public function testMail(): string
    {
        if (!$this->isCommunity()) { http_response_code(404); return ''; }
        $wid = $this->resolveWorkspace()->id;
        $errors = [];
        $form = $this->parseMail($_POST, $errors);
        $to = trim((string) ($_POST['test_to'] ?? '')) ?: (string) ($this->store()->get($wid)['notifications']['email'] ?? '');
        if (trim((string) ($_POST['test_to'] ?? '')) !== '' && !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $errors['test_to'] = 'Enter a valid email address.';
        }
        if ($errors) {
            return $this->settingsResponse('notifications', $errors, $_POST, null);
        }
        if ($to === '') {
            return $this->settingsResponse('notifications', [], $_POST, null, ['mailTest' => ['ok' => false, 'msg' => 'Type an address to send the test to, or save a notification email first.']]);
        }
        $cfg = \App\Lib\Notify\Mailer::configFor($this->store(), $wid);
        foreach ($form as $k => $val) {
            if ($val !== '') { $cfg[$k] = $val; }
        }
        $mailer = new \App\Lib\Notify\Mailer();
        $m = (new \App\Lib\Notify\EmailBuilder((string) ($cfg['app_url'] ?? ''), \App\Lib\Notify\EmailBuilder::editionLinks()))->buildTest();
        $ok = $mailer->send($cfg, $to, $m['subject'], $m['html'], $m['text']);
        $result = $ok
            ? ['ok' => true, 'msg' => 'Test email sent to ' . $to . '.']
            : ['ok' => false, 'msg' => "The test email didn't go out: " . ($mailer->lastError() ?: 'the server refused it.')];
        if ($ok && $this->isHtmx()) {
            $this->header('HX-Trigger', json_encode(['sj:toast' => ['message' => $result['msg'], 'type' => 'success']]));
        }
        return $this->settingsResponse('notifications', [], $_POST, null, ['mailTest' => $result]);
    }

    /**
     * Render the settings response after a save attempt. On an HTMX request,
     * returns just the form partial (swapped in place) and fires a success toast
     * via an HX-Trigger header; on validation errors, returns the partial with
     * inline errors and no toast. Without JS it falls back to a full page (redirect
     * on success, re-render with errors otherwise).
     */
    private function settingsResponse(string $tab, array $errors, array $values, ?string $toast, array $extra = []): string
    {
        $vars = $extra + $this->vars($tab, $errors, $values);

        if ($this->isHtmx()) {
            http_response_code(200);
            if (!$errors && $toast !== null) {
                $this->header('HX-Trigger', json_encode(['sj:toast' => ['message' => $toast, 'type' => 'success']]));
            }
            return $this->renderPartial('_form', $vars, false);
        }

        // No-JS fallback: redirect on success (PRG), re-render the page on errors.
        if (!$errors && $toast !== null && $extra === []) {
            return $this->redirectTo('/settings?tab=' . $tab . '&saved=' . $tab);
        }
        return $this->page('index', $vars);
    }

    public function billing(): string
    {
        // Hosted: also the cancel address of Ujeebu's checkout (registered exactly as /billing).
        if (\App\Lib\Account\Edition::isHosted()) { return $this->redirectTo(\App\Lib\Edition\Extensions::pages()->topupOutcome(true)); }
        return $this->page('billing', ['isCommunity' => $this->isCommunity()]);
    }

    /** Strip secret values before the settings reach the view. */
    private function maskKeys(array $s): array
    {
        $s['llm']['key'] = '';
        if (isset($s['llm']['fallback']['key'])) { $s['llm']['fallback']['key'] = ''; }
        if (isset($s['mail']['pass'])) { $s['mail']['pass'] = ''; }
        foreach (array_keys((array) ($s['providers'] ?? [])) as $p) { $s['providers'][$p] = ''; }
        foreach (array_keys((array) ($s['connections'] ?? [])) as $id) {
            if (is_array($s['connections'][$id]) && isset($s['connections'][$id]['key'])) { $s['connections'][$id]['key'] = ''; }
        }
        // The data sources' keys too (the Data sources tab reads its previews from DataSourceSettings, never from here).
        foreach (array_keys((array) ($s['data_sources'] ?? [])) as $id) {
            if (is_array($s['data_sources'][$id]) && isset($s['data_sources'][$id]['key'])) { $s['data_sources'][$id]['key'] = ''; }
        }
        return $s;
    }
}
