<?php

namespace App\Controllers;

use App\Lib\Clock;
use App\Lib\Local\{DemoSearch, KeyChecks, LocalKeys, LocalSession, SessionList, SetupState, SignedCookie, Throttle};
use App\Lib\Settings\{RoutingStore, SettingsStore};
use Taphra\Exceptions\NotFoundException;

/**
 * The self-hosted first run, one form per step (LocalGate guards every address here):
 *
 *  - GET /setup: the setup code (filled from the installer's link, /setup#t=..., by setup.js; typed without JavaScript),
 *    then, once it is redeemed, step 1: the admin password. POST /setup/token redeems the code (SetupState: once, 60 minutes,
 *    5 tries; 10 tries a quarter hour per address); POST /setup/password saves the password, ends setup for good and signs
 *    the admin in, and imports the demo search. Not found once setup is done (the gate), and in the hosted edition.
 *  - GET /first-run/keys, step 2: the providers and the monthly AI limit. Recommended: a Ujeebu key and an Anthropic key.
 *    Or Choose providers: search on any search provider (SEARCH) or none, pages on any page provider or the built-in fetcher
 *    (PAGES), the AI on Anthropic, OpenAI or an OpenAI-compatible endpoint (its address, its models). Each key has its check
 *    (POST /first-run/check/<provider>: free, but Serper's, which uses one search credit, said on the button), on click only.
 *    "Later" goes on without them (new searches stay off until the AI and a way to read pages are set: LocalKeys).
 *  - GET /first-run/finish, step 3: open the demo, or run a first search (three requests that work today), with what
 *    planning spends said first.
 */
class SetupController extends AppController
{
    /** A fresh install's monthly AI limit, in US dollars: small, changeable here and in Settings. */
    public const DEFAULT_AI_LIMIT = 10;

    private function only(): void
    {
        if (!LocalSession::active()) { throw new NotFoundException('Not found'); }
    }

    /** GET /setup */
    public function show(): string
    {
        $this->only();
        if (LocalSession::inSetup()) {
            return $this->localPage('password', ['errors' => []], 'Choose the admin password');
        }
        $msg = match ((string) ($_GET['e'] ?? '')) {
            'expired' => 'This setup code has expired. Make a new one on this machine with: scourjet setup:token',
            'locked' => 'This setup code was mistyped too often and is locked. Make a new one with: scourjet setup:token',
            'wrong', 'none' => 'That setup code is not the current one. Use the newest link the terminal printed, or make a new one with: scourjet setup:token',
            'ended' => 'Setup timed out or moved to another browser. Make a new code with: scourjet setup:token',
            'slow' => 'Too many tries. Wait a quarter of an hour, or make a new code with: scourjet setup:token',
            default => '',
        };
        return $this->localPage('token', ['msg' => $msg, 'setupJs' => true], 'Set up ScourJet');
    }

    /** POST /setup/token */
    public function token(): string
    {
        $this->only();
        $now = Clock::now();
        $t = Throttle::app();
        $client = 'token|' . LocalSession::client();
        if ($t->blockedFor($client, 10, $now) > 0 || $t->blockedFor('token|all', 40, $now) > 0) { return $this->redirectTo('/setup?e=slow'); }
        // The code alone, or the whole link pasted.
        $raw = is_string($_POST['token'] ?? null) ? trim($_POST['token']) : '';
        $code = preg_match('/sjs_[A-Za-z0-9_-]{43}/', $raw, $m) === 1 ? $m[0] : $raw;
        $r = SetupState::app()->redeem(mb_substr($code, 0, 200), $now);
        if (!$r['ok']) {
            $t->hit($client, $now);
            $t->hit('token|all', $now);
            return $this->redirectTo('/setup?e=' . $r['why']);
        }
        LocalSession::issue('setup', $r['sid'], $r['expires']);
        return $this->redirectTo('/setup');
    }

    /** POST /setup/password */
    public function password(): string
    {
        $this->only();
        if (!LocalSession::inSetup()) { return $this->redirectTo('/setup?e=ended'); }
        $pw = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $again = is_string($_POST['password_again'] ?? null) ? $_POST['password_again'] : '';
        if (($p = SetupState::passwordProblem($pw)) !== null) {
            return $this->localPage('password', ['errors' => ['password' => SetupState::passwordWords($p)]], 'Choose the admin password', 422);
        }
        if (!hash_equals($pw, $again)) {
            return $this->localPage('password', ['errors' => ['password_again' => 'The two passwords are not the same.']], 'Choose the admin password', 422);
        }
        $now = Clock::now();
        $r = SetupState::app()->complete((string) LocalSession::sid(), $pw, $now);
        if ($r === 'initialized') { return $this->redirectTo('/login'); }
        if ($r !== 'ok') { return $this->redirectTo('/setup?e=ended'); }
        self::signIn($now);
        try {
            DemoSearch::app()->importOnce();
        } catch (\Throwable $e) {
            error_log('SJ demo import skipped: ' . $e->getMessage());   // the finish step simply offers no demo
        }
        return $this->redirectTo('/first-run/keys');
    }

    /** A new admin session (always a new id) for this browser. */
    public static function signIn(int $now): void
    {
        $sid = SignedCookie::newSid();
        SessionList::app()->add($sid, $now + SessionList::TTL, $now);
        LocalSession::issue('admin', $sid, $now + SessionList::TTL);
    }

    /** GET /first-run/keys */
    public function keys(): string
    {
        $this->only();
        return $this->localPage('keys', $this->keyVars(), 'Choose your providers');
    }

    /** The setup's AI choices: the connection each makes (its id and adapter). */
    private const AI = ['anthropic' => 'anthropic', 'openai' => 'openai', 'compatible' => 'compatible'];

    /** The setup's web search choices, in the order it offers them (each a connection of its adapter's name), and none. */
    public const SEARCH = ['ujeebu', 'serper', 'serpapi', 'scrapingbee', 'firecrawl', 'brightdata', 'none'];

    /** The setup's page reading choices, in the order it offers them (each a connection of its adapter's name; the fetcher's is fetcher). */
    public const PAGES = ['ujeebu', 'scrapingbee', 'zenrows', 'zyte', 'scraperapi', 'firecrawl', 'brightdata', 'builtin'];

    /** The providers whose key the setup asks for (its search and page choices, and the AI's), by their names. */
    private const KEYED = ['ujeebu', 'serper', 'serpapi', 'scrapingbee', 'zenrows', 'zyte', 'scraperapi', 'firecrawl', 'brightdata', 'anthropic', 'openai'];

    /** @return array<string,mixed> */
    private function keyVars(array $errors = [], array $values = []): array
    {
        $store = RoutingStore::app();
        $r = $store->routing();
        $s = (new SettingsStore())->get('default');
        $budget = (float) ($s['llm']['budget_monthly_usd'] ?? 0);
        $has = static fn(string $id): bool => ($r->connection($id)?->key ?? '') !== '';
        $compat = $r->connection('compatible');
        $firstAi = $r->attempts('planner')[0][0] ?? null;
        $firstSerp = $r->connection($r->role('serp')[0] ?? '');
        $firstPage = $r->connection($r->role('page')[0] ?? '');
        return [
            'errors' => $errors,
            'mode' => (string) ($values['mode'] ?? ($r->connections() === [] || ($firstAi?->adapter === 'anthropic' && $firstPage?->adapter === 'ujeebu') ? 'recommended' : 'choose')),
            'search' => (string) ($values['search'] ?? ($firstSerp?->adapter ?? 'ujeebu')),
            'pages' => (string) ($values['pages'] ?? ($firstPage?->adapter ?? 'ujeebu')),
            'ai' => (string) ($values['ai'] ?? ($firstAi !== null ? $firstAi->adapter : 'anthropic')),
            'have' => array_combine([...self::KEYED, 'compatible'], array_map($has, [...self::KEYED, 'compatible'])),
            'endpoint' => (string) ($values['endpoint'] ?? ($compat?->baseUrl ?? '')),
            'plannerModel' => (string) ($values['planner_model'] ?? ($compat?->options['planner_model'] ?? '')),
            'readerModel' => (string) ($values['reader_model'] ?? ($compat?->options['reader_model'] ?? '')),
            'free' => array_key_exists('free', $values) ? (bool) $values['free'] : ($compat?->rates() === [0.0, 0.0]),
            'budget' => (string) ($values['ai_limit'] ?? ($budget > 0 ? \App\Lib\Account\Dollars::field($budget) : self::DEFAULT_AI_LIMIT)),
        ];
    }

    /**
     * POST /first-run/keys: Recommended (a Ujeebu and an Anthropic key: search, pages, JavaScript pages and crawls on Ujeebu,
     * the AI on Anthropic), or Choose providers (search on a provider of SEARCH or none; pages on a provider of PAGES or the
     * built-in fetcher, JavaScript pages on that provider when it renders them, then Ujeebu when there is a Ujeebu key; the AI
     * on Anthropic, OpenAI or an OpenAI-compatible endpoint with its models). Each key typed makes its connection
     * (RoutingStore); the roles follow the choices. With nothing typed and nothing saved, it goes on without them ("Later").
     */
    public function saveKeys(): string
    {
        $this->only();
        $in = static fn(string $k): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
        $mode = $in('mode') === 'choose' ? 'choose' : 'recommended';
        $search = in_array($in('search'), self::SEARCH, true) ? $in('search') : 'ujeebu';
        $pages = in_array($in('pages'), self::PAGES, true) ? $in('pages') : 'ujeebu';
        $ai = isset(self::AI[$in('ai')]) ? $in('ai') : 'anthropic';
        if ($mode === 'recommended') { [$search, $pages, $ai] = ['ujeebu', 'ujeebu', 'anthropic']; }
        $limit = $in('ai_limit');
        $store = RoutingStore::app();
        $errors = [];
        $bad = static fn(string $k): bool => strlen($k) < 8 || strlen($k) > 400 || preg_match('/\s/', $k) === 1;
        $wanted = array_unique(array_filter([$search === 'none' ? null : $search, $pages === 'builtin' ? null : $pages, $ai === 'compatible' ? null : $ai]));
        $keys = [];
        foreach (self::KEYED as $id) {
            $label = \App\Lib\Settings\Adapters::label($id);
            // Choose providers names its Ujeebu and Anthropic fields c_<id>, so they never clash with Recommended's.
            $k = $mode === 'choose' && in_array($id, ['ujeebu', 'anthropic'], true) ? $in('c_' . $id) : $in($id);
            if ($k !== '' && $bad($k)) { $errors[$id] = 'That does not look like ' . (in_array($id[0], ['a', 'o'], true) ? 'an ' : 'a ') . $label . ' key. Copy it again from your ' . $label . ' dashboard.'; }
            elseif ($k !== '') { $keys[$id] = $k; }
        }
        $routing = $store->routing();
        $any = $keys !== [] || $routing->connections() !== [] || $ai === 'compatible' && $in('endpoint') !== '' || $pages === 'builtin';
        foreach ($wanted as $id) {
            if ($any && !isset($keys[$id]) && !isset($errors[$id]) && ($routing->connection($id)?->key ?? '') === '') {
                $errors[$id] = 'Paste your ' . \App\Lib\Settings\Adapters::label($id) . ' key, or choose another provider.';
            }
        }
        $compat = [];
        if ($ai === 'compatible') {
            $endpoint = rtrim($in('endpoint'), '/');
            if (!filter_var($endpoint, FILTER_VALIDATE_URL) || preg_match('#^https?://#i', $endpoint) !== 1) { $errors['endpoint'] = 'Type the endpoint\'s address, like http://localhost:11434/v1.'; }
            if ($in('reader_model') === '') { $errors['reader_model'] = 'Name the model that reads the pages, as the endpoint names it.'; }
            $compat = ['adapter' => 'compatible', 'label' => 'OpenAI-compatible endpoint', 'base_url' => $endpoint, 'key' => $in('compatible_key'),
                'options' => ['reader_model' => $in('reader_model'), 'planner_model' => $in('planner_model') ?: $in('reader_model')]
                    + (!empty($_POST['free']) ? ['rates' => ['input' => 0, 'output' => 0]] : [])];
        }
        // Dollars and cents (Dollars::limit: "10", "2.50"), never more than two decimals. A model on your own hardware costs
        // nothing, so the page hides the limit and sends none: the saved one stays (the default on a new install), ready for a
        // paid AI chosen later in Settings.
        $freeAi = $mode === 'choose' && $ai === 'compatible' && !empty($_POST['free']);
        if ($freeAi && $limit === '') {
            $saved = (float) ((new SettingsStore())->get('default')['llm']['budget_monthly_usd'] ?? 0);
            $limit = \App\Lib\Account\Dollars::field($saved > 0 ? $saved : (float) self::DEFAULT_AI_LIMIT);
        }
        $amount = \App\Lib\Account\Dollars::limit($limit);
        if ($amount === null) { $errors['ai_limit'] = 'Give an amount in dollars, like 10 or 2.50. 0 means no limit.'; }
        if ($errors !== []) {
            return $this->localPage('keys', $this->keyVars($errors, ['mode' => $mode, 'search' => $search, 'pages' => $pages, 'ai' => $ai, 'ai_limit' => $limit,
                'endpoint' => $in('endpoint'), 'planner_model' => $in('planner_model'), 'reader_model' => $in('reader_model'), 'free' => !empty($_POST['free'])]), 'Choose your providers', 422);
        }
        foreach ($keys as $id => $k) { $store->put($id, ['adapter' => $id, 'key' => $k]); }
        if ($compat !== []) {
            if (($why = $store->put('compatible', $compat)) !== null) {
                return $this->localPage('keys', $this->keyVars(['endpoint' => $why], ['mode' => $mode, 'ai' => $ai, 'ai_limit' => $limit]), 'Choose your providers', 422);
            }
        }
        if ($pages === 'builtin') { $store->put('fetcher', ['adapter' => 'builtin']); }
        if ($any) {
            $have = $store->routing();
            $one = static fn(string $id): array => $have->connection($id) !== null ? [$id] : [];
            $ujeebu = $one('ujeebu');
            // JavaScript pages: the page provider when it renders them, then Ujeebu when there is a Ujeebu key.
            $jsPages = $pages !== 'builtin' && \App\Lib\Settings\Adapters::serves($pages, 'js_page') ? $one($pages) : [];
            $store->saveRoles([
                'serp' => $search === 'none' ? [] : $one($search),
                'page' => $pages === 'builtin' ? $one('fetcher') : $one($pages),
                'js_page' => array_values(array_unique([...$jsPages, ...$ujeebu])), 'crawl' => $ujeebu,
                'planner' => array_map(static fn(string $id): array => ['connection' => $id, 'model' => ''], $one($ai)),
                'reader' => array_map(static fn(string $id): array => ['connection' => $id, 'model' => ''], $one($ai)),
            ]);
        }
        (new SettingsStore())->save('default', ['llm' => ['budget_monthly_usd' => $amount ?? 0]]);
        return $this->redirectTo('/first-run/finish');
    }

    /** POST /first-run/check/anthropic */
    public function checkAnthropic(): string { return $this->check('anthropic'); }

    /** POST /first-run/check/openai */
    public function checkOpenai(): string { return $this->check('openai'); }

    /** POST /first-run/check/compatible */
    public function checkCompatible(): string { return $this->check('compatible'); }

    /** POST /first-run/check/ujeebu */
    public function checkUjeebu(): string { return $this->check('ujeebu'); }

    /** POST /first-run/check/serper: one search of the person's credits (the button says so). */
    public function checkSerper(): string { return $this->check('serper'); }

    /** POST /first-run/check/serpapi */
    public function checkSerpapi(): string { return $this->check('serpapi'); }

    /** POST /first-run/check/scrapingbee */
    public function checkScrapingbee(): string { return $this->check('scrapingbee'); }

    /** POST /first-run/check/zenrows */
    public function checkZenrows(): string { return $this->check('zenrows'); }

    /** POST /first-run/check/zyte */
    public function checkZyte(): string { return $this->check('zyte'); }

    /** POST /first-run/check/scraperapi */
    public function checkScraperapi(): string { return $this->check('scraperapi'); }

    /** POST /first-run/check/firecrawl */
    public function checkFirecrawl(): string { return $this->check('firecrawl'); }

    /** POST /first-run/check/brightdata: its zones list, free (the zones a new connection uses: Bright Data's default names). */
    public function checkBrightdata(): string { return $this->check('brightdata'); }

    /** One check, on click: the line shown under the key (HTMX swaps it in). */
    private function check(string $provider): string
    {
        $this->only();
        $now = Clock::now();
        $t = new Throttle(\App\Lib\Local\LocalConfig::metaDir() . '/tries', 60);
        if ($t->blockedFor('check|' . $provider, 6, $now) > 0) {
            $r = ['ok' => null, 'text' => 'Wait a minute before checking again.'];
        } else {
            $t->hit('check|' . $provider, $now);
            $post = static fn(string $k): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
            $saved = RoutingStore::app()->routing()->connection($provider)?->key ?? '';
            $typed = $post($provider === 'compatible' ? 'compatible_key' : $provider) ?: $post('c_' . $provider);
            $key = $typed !== '' ? $typed : $saved;
            $r = match ($provider) {
                'anthropic' => KeyChecks::anthropic($key),
                'openai' => KeyChecks::openai($key),
                'serper' => KeyChecks::serper($key),
                'serpapi' => KeyChecks::serpapi($key),
                'scrapingbee' => KeyChecks::scrapingbee($key),
                'zenrows' => KeyChecks::zenrows($key),
                'zyte' => KeyChecks::zyte($key),
                'scraperapi' => KeyChecks::scraperapi($key),
                'firecrawl' => KeyChecks::firecrawl($key),
                'brightdata' => KeyChecks::brightdata($key),
                'compatible' => KeyChecks::compatible($post('endpoint'), $key, $post('planner_model'), $post('reader_model')),
                default => KeyChecks::ujeebu($key),
            };
        }
        http_response_code(200);
        $cls = $r['ok'] === true ? 'ok' : ($r['ok'] === false ? 'err' : 'warn');
        return '<span class="msg ' . $cls . ' bare" role="status">' . htmlspecialchars($r['text'], ENT_QUOTES, 'UTF-8') . '</span>';
    }

    /** GET /first-run/finish */
    public function finish(): string
    {
        $this->only();
        return $this->localPage('finish', [
            'demo' => DemoSearch::app()->datasetId(),
            'notice' => LocalKeys::notice(),
            'searchNote' => LocalKeys::searchNote(),
            'examples' => array_slice(HomeController::WORKS_TODAY_EXAMPLES, 0, 3),
        ], 'ScourJet is ready');
    }

    /** One of the self-hosted shell's pages (app/Layouts/local.lyt.php); its values travel unescaped in $vv. */
    private function localPage(string $view, array $vars, string $title, int $status = 200): string
    {
        http_response_code($status);
        $this->viewTitle = $title . ' · ScourJet';
        $this->vv = $vars + ['csrf' => LocalSession::csrf()];
        return $this->render($view, 'local', false);
    }
}
