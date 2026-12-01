<?php
namespace App\Lib\Local;

use App\Lib\Harvester\Http\{CurlHttpTransport, HttpResponse, HttpTransport};

/**
 * The setup's free checks, run only when the person clicks Check, once (never retried), within 5 seconds:
 *  - Anthropic: GET /v1/models?limit=1, the models list. It runs no model and costs nothing; it says the key is accepted.
 *  - OpenAI: GET /v1/models, the models list: the same, and whether the default models are among them.
 *  - Ujeebu: GET /account. Free; it says the key is accepted and how many credits are left.
 *  - An OpenAI-compatible endpoint: GET <address>/models, the models it has: whether it answers and has the models named.
 *  - SerpApi, ScrapingBee, ZenRows, ScraperAPI, Firecrawl: their account or usage endpoint, free; it says the key is accepted
 *    and, where the provider says it, what is left (searches, credits).
 *  - Zyte API: a request Zyte refuses before it reads any page (an address that is none), which it does not bill: Zyte
 *    answers a key it does not know first, so its answer says whether the key is accepted.
 *  - Bright Data: its active zones (GET /zone/get_active_zones), free: it says the key is accepted and whether the Web
 *    Unlocker zone and the SERP API zone the connection sends its requests to are among them.
 *  - Serper: no free endpoint checks a key: its check runs one search, which uses one of the person's credits (said first). A rate limit is named as one; a timeout or an
 * outage says nothing about the key. No answer ever carries the key: it is cut out of the provider's message before the
 * message is shown.
 */
final class KeyChecks
{
    public const ANTHROPIC = 'https://api.anthropic.com/v1/models?limit=1';
    public const OPENAI = 'https://api.openai.com/v1/models';
    public const UJEEBU = 'https://api.ujeebu.com/account';
    public const TIMEOUT = 5;

    private static ?HttpTransport $transport = null;

    /** Test seam: the transport the checks use (null: curl, 5 seconds). */
    public static function useTransport(?HttpTransport $t): void
    {
        self::$transport = $t;
    }

    private static function http(): HttpTransport
    {
        return self::$transport ?? new CurlHttpTransport(self::TIMEOUT, self::TIMEOUT);
    }

    /**
     * The address a check asks. Only while the test suite's network guard is on (SJ_NO_NETWORK), SJ_TEST_KEYCHECK_BASE
     * points both checks at a stand-in on this machine (the browser test's server cannot be handed a transport); anywhere
     * else the providers' own addresses, always.
     */
    private static function url(string $real): string
    {
        $base = rtrim((string) getenv('SJ_TEST_KEYCHECK_BASE'), '/');
        if ($base === '' || !\App\Lib\Net\NoNetwork::active() || preg_match('#^http://127\.0\.0\.1:\d+$#', $base) !== 1) { return $real; }
        return $base . (string) parse_url($real, PHP_URL_PATH) . (($q = parse_url($real, PHP_URL_QUERY)) ? '?' . $q : '');
    }

    /** @return array{ok: ?bool, text: string} ok null: no verdict (unreachable, rate limited, an outage) */
    public static function anthropic(string $key): array
    {
        $key = trim($key);
        if ($key === '') { return ['ok' => false, 'text' => 'Paste your Anthropic key first.']; }
        $r = self::get(self::url(self::ANTHROPIC), ['x-api-key' => $key, 'anthropic-version' => '2023-06-01']);
        if ($r === null) { return ['ok' => null, 'text' => 'Could not reach Anthropic within ' . self::TIMEOUT . ' seconds. Check this machine\'s connection, then check again.']; }
        if ($r->status >= 200 && $r->status < 300) { return ['ok' => true, 'text' => 'Anthropic accepts this key.']; }
        $msg = self::scrub((string) ($r->json()['error']['message'] ?? ''), $key);
        return match (true) {
            $r->status === 429 => ['ok' => null, 'text' => 'Anthropic\'s rate limit answered, which says nothing about the key. Wait a minute and check again.'],
            $r->status >= 500 => ['ok' => null, 'text' => 'Anthropic did not answer properly (' . $r->status . '). Try again in a few minutes.'],
            default => ['ok' => false, 'text' => 'Anthropic refused this key' . ($msg !== '' ? ': ' . rtrim($msg, '.') . '.' : '.')],
        };
    }

    /** @return array{ok: ?bool, text: string, credits?: int} */
    public static function ujeebu(string $key): array
    {
        $key = trim($key);
        if ($key === '') { return ['ok' => false, 'text' => 'Paste your Ujeebu key first.']; }
        $r = self::get(self::url(self::UJEEBU), ['ApiKey' => $key]);
        if ($r === null) { return ['ok' => null, 'text' => 'Could not reach Ujeebu within ' . self::TIMEOUT . ' seconds. Check this machine\'s connection, then check again.']; }
        if ($r->status >= 200 && $r->status < 300) {
            $j = $r->json() ?? [];
            if (!is_numeric($j['quota'] ?? null)) { return ['ok' => true, 'text' => 'Ujeebu accepts this key.']; }
            $left = max(0, (int) $j['quota'] - (int) ($j['used'] ?? 0));
            return ['ok' => true, 'text' => 'Ujeebu accepts this key: ' . number_format($left) . ' credits left.', 'credits' => $left];
        }
        return match (true) {
            $r->status === 429 => ['ok' => null, 'text' => 'Ujeebu\'s rate limit answered, which says nothing about the key. Wait a minute and check again.'],
            $r->status >= 500 => ['ok' => null, 'text' => 'Ujeebu did not answer properly (' . $r->status . '). Try again in a few minutes.'],
            default => ['ok' => false, 'text' => 'Ujeebu refused this key. Copy it again from your Ujeebu dashboard.'],
        };
    }

    /** @return array{ok: ?bool, text: string} */
    public static function openai(string $key): array
    {
        $key = trim($key);
        if ($key === '') { return ['ok' => false, 'text' => 'Paste your OpenAI key first.']; }
        $r = self::get(self::url(self::OPENAI), ['Authorization' => 'Bearer ' . $key]);
        if ($r === null) { return ['ok' => null, 'text' => 'Could not reach OpenAI within ' . self::TIMEOUT . ' seconds. Check this machine\'s connection, then check again.']; }
        if ($r->status >= 200 && $r->status < 300) {
            $ids = array_map(static fn($m): string => is_array($m) ? (string) ($m['id'] ?? '') : '', (array) ($r->json()['data'] ?? []));
            $wanted = [\App\Lib\Settings\Adapters::defaultModel('openai', 'reader'), \App\Lib\Settings\Adapters::defaultModel('openai', 'planner')];
            $lacks = array_values(array_diff($wanted, $ids));
            return ['ok' => true, 'text' => 'OpenAI accepts this key.' . ($ids !== [] && $lacks !== []
                ? ' It does not list ' . implode(' or ', $lacks) . ': choose models it has in Settings, LLM.' : '')];
        }
        $msg = self::scrub((string) ($r->json()['error']['message'] ?? ''), $key);
        return match (true) {
            $r->status === 429 => ['ok' => null, 'text' => 'OpenAI\'s rate limit answered, which says nothing about the key. Wait a minute and check again.'],
            $r->status >= 500 => ['ok' => null, 'text' => 'OpenAI did not answer properly (' . $r->status . '). Try again in a few minutes.'],
            default => ['ok' => false, 'text' => 'OpenAI refused this key' . ($msg !== '' ? ': ' . rtrim($msg, '.') . '.' : '.')],
        };
    }

    /**
     * Serper: no free endpoint checks a key, so this check runs one search ("test", one result), which uses one of the
     * person's Serper credits: the button says so before it is clicked. @return array{ok: ?bool, text: string}
     */
    public static function serper(string $key, string $base = ''): array
    {
        $key = trim($key);
        if ($key === '') { return ['ok' => false, 'text' => 'Paste your Serper key first.']; }
        $url = self::url(rtrim($base !== '' ? $base : \App\Lib\Harvester\Provider\SerperProvider::BASE, '/') . '/search');
        try {
            $r = self::http()->post($url, ['X-API-KEY' => $key, 'Content-Type' => 'application/json'], (string) json_encode(['q' => 'test', 'num' => 1]));
        } catch (\Throwable) {
            $r = null;
        }
        if ($r === null || $r->status === 0) { return ['ok' => null, 'text' => 'Could not reach Serper within ' . self::TIMEOUT . ' seconds. Check this machine\'s connection, then check again.']; }
        if ($r->status >= 200 && $r->status < 300) { return ['ok' => true, 'text' => 'Serper accepts this key (the check used one search credit).']; }
        return match (true) {
            $r->status === 429 => ['ok' => null, 'text' => 'Serper\'s rate limit answered, which says nothing about the key. Wait a minute and check again.'],
            $r->status >= 500 => ['ok' => null, 'text' => 'Serper did not answer properly (' . $r->status . '). Try again in a few minutes.'],
            default => ['ok' => false, 'text' => 'Serper refused this key. Copy it again from your Serper dashboard.'],
        };
    }

    /** SerpApi: its account (GET /account, free): the key accepted and the searches left. @return array{ok: ?bool, text: string} */
    public static function serpapi(string $key, string $base = ''): array
    {
        $key = trim($key);
        if ($key === '') { return ['ok' => false, 'text' => 'Paste your SerpApi key first.']; }
        $r = self::get(self::url(self::base($base, \App\Lib\Harvester\Provider\SerpApiProvider::BASE) . '/account') . '?' . http_build_query(['api_key' => $key]), []);
        $left = is_numeric($r?->json()['total_searches_left'] ?? null) ? (int) $r->json()['total_searches_left'] : null;
        return self::verdict('SerpApi', $r, $left !== null ? number_format($left) . ' searches left' : '');
    }

    /** ScrapingBee: its usage (GET /api/v1/usage, free): the key accepted and the credits left. @return array{ok: ?bool, text: string} */
    public static function scrapingbee(string $key, string $base = ''): array
    {
        $key = trim($key);
        if ($key === '') { return ['ok' => false, 'text' => 'Paste your ScrapingBee key first.']; }
        $r = self::get(self::url(self::base($base, \App\Lib\Harvester\Provider\ScrapingBeeProvider::BASE) . '/usage'), ['Authorization' => 'Bearer ' . $key]);
        $j = $r?->json() ?? [];
        $left = is_numeric($j['max_api_credit'] ?? null) ? max(0, (int) $j['max_api_credit'] - (int) ($j['used_api_credit'] ?? 0)) : null;
        return self::verdict('ScrapingBee', $r, $left !== null ? number_format($left) . ' credits left' : '');
    }

    /** ZenRows: its plan (GET /v1/subscriptions/self/details, free): the key accepted and the credits left. @return array{ok: ?bool, text: string} */
    public static function zenrows(string $key, string $base = ''): array
    {
        $key = trim($key);
        if ($key === '') { return ['ok' => false, 'text' => 'Paste your ZenRows key first.']; }
        $r = self::get(self::url(self::base($base, \App\Lib\Harvester\Provider\ZenRowsProvider::BASE) . '/subscriptions/self/details'), ['X-API-Key' => $key]);
        $j = $r?->json() ?? [];
        $left = is_numeric($j['credit_limit'] ?? null) ? max(0, (int) $j['credit_limit'] - (int) ($j['usage_credits'] ?? 0)) : null;
        return self::verdict('ZenRows', $r, $left !== null ? number_format($left) . ' credits left' : '');
    }

    /** ScraperAPI: its account (GET /account, free): the key accepted and the credits left. @return array{ok: ?bool, text: string} */
    public static function scraperapi(string $key, string $base = ''): array
    {
        $key = trim($key);
        if ($key === '') { return ['ok' => false, 'text' => 'Paste your ScraperAPI key first.']; }
        $r = self::get(self::url(self::base($base, \App\Lib\Harvester\Provider\ScraperApiProvider::BASE) . '/account') . '?' . http_build_query(['api_key' => $key]), []);
        $j = $r?->json() ?? [];
        $left = is_numeric($j['creditsLeft'] ?? null) ? max(0, (int) $j['creditsLeft'])
            : (is_numeric($j['requestLimit'] ?? null) ? max(0, (int) $j['requestLimit'] - (int) ($j['requestCount'] ?? 0)) : null);
        // ScraperAPI answers a key it does not know, and a plan whose account page is closed, with the same 400: no verdict.
        if ($r !== null && $r->status === 400 && preg_match('/plan does not include/i', $r->body) === 1) {
            return ['ok' => null, 'text' => 'ScraperAPI did not say whether it accepts this key: its account page is not open to it. Check the key in your ScraperAPI dashboard.'];
        }
        return self::verdict('ScraperAPI', $r, $left !== null ? number_format($left) . ' credits left' : '');
    }

    /** Firecrawl: its credit usage (GET /v2/team/credit-usage, free): the key accepted and the credits left. @return array{ok: ?bool, text: string} */
    public static function firecrawl(string $key, string $base = ''): array
    {
        $key = trim($key);
        if ($key === '') { return ['ok' => false, 'text' => 'Paste your Firecrawl key first.']; }
        $r = self::get(self::url(self::base($base, \App\Lib\Harvester\Provider\FirecrawlProvider::BASE) . '/team/credit-usage'), ['Authorization' => 'Bearer ' . $key]);
        $left = is_numeric($r?->json()['data']['remainingCredits'] ?? null) ? max(0, (int) $r->json()['data']['remainingCredits']) : null;
        return self::verdict('Firecrawl', $r, $left !== null ? number_format($left) . ' credits left' : '');
    }

    /**
     * Zyte API: no endpoint says what a key has left, so the check sends a request Zyte refuses before it reads any page (an
     * address that is none: 400, not billed). Zyte answers a key it does not know first (401), so a 400 says the key is
     * accepted. @return array{ok: ?bool, text: string}
     */
    public static function zyte(string $key, string $base = ''): array
    {
        $key = trim($key);
        if ($key === '') { return ['ok' => false, 'text' => 'Paste your Zyte API key first.']; }
        try {
            $r = self::http()->post(self::url(self::base($base, \App\Lib\Harvester\Provider\ZyteProvider::BASE) . '/extract'),
                ['Authorization' => \App\Lib\Harvester\Provider\ZyteProvider::authorization($key), 'Content-Type' => 'application/json'],
                (string) json_encode(['url' => 'key-check', 'httpResponseBody' => true]));
        } catch (\Throwable) {
            $r = null;
        }
        if ($r !== null && $r->status === 400) { return ['ok' => true, 'text' => 'Zyte API accepts this key.']; }
        return self::verdict('Zyte API', $r !== null && $r->status === 0 ? null : $r, '');
    }

    /**
     * Bright Data: its active zones (GET /zone/get_active_zones, free): the key accepted, and whether the zones it sends its
     * requests to ($zone for pages, $serpZone for search: the connection's, else Bright Data's default names) are among them.
     * @return array{ok: ?bool, text: string}
     */
    public static function brightdata(string $key, string $base = '', string $zone = '', string $serpZone = ''): array
    {
        $key = trim($key);
        if ($key === '') { return ['ok' => false, 'text' => 'Paste your Bright Data API key first.']; }
        $r = self::get(self::url(self::base($base, \App\Lib\Harvester\Provider\BrightDataProvider::BASE) . '/zone/get_active_zones'), ['Authorization' => 'Bearer ' . $key]);
        if ($r === null || !$r->ok() || !array_is_list((array) $r->json()) || $r->json() === null) { return self::verdict('Bright Data', $r, ''); }
        $have = [];
        foreach ((array) $r->json() as $z) {
            if (is_array($z) && is_string($z['name'] ?? null)) { $have[$z['name']] = strtolower((string) ($z['type'] ?? '')); }
        }
        $zone = \App\Lib\Harvester\Provider\BrightDataProvider::zoneName($zone) ?? \App\Lib\Harvester\Provider\BrightDataProvider::ZONE;
        $serpZone = \App\Lib\Harvester\Provider\BrightDataProvider::zoneName($serpZone) ?? \App\Lib\Harvester\Provider\BrightDataProvider::SERP_ZONE;
        $text = 'Bright Data accepts this key.';
        if (isset($have[$zone], $have[$serpZone])) { return ['ok' => true, 'text' => $text . ' Pages go to its zone ' . $zone . ', searches to its zone ' . $serpZone . '.']; }
        if (isset($have[$zone])) { $text .= ' Pages go to its zone ' . $zone . '.'; }
        if (isset($have[$serpZone])) { $text .= ' Searches go to its zone ' . $serpZone . '.'; }
        $missing = array_merge(isset($have[$zone]) ? [] : [$zone . ' for pages (a Web Unlocker zone)'], isset($have[$serpZone]) ? [] : [$serpZone . ' for search (a SERP API zone)']);
        return ['ok' => true, 'text' => $text . ' It has no active zone named ' . implode(' or ', $missing)
            . ': add one in Bright Data\'s control panel, or name yours in Settings, Providers.'];
    }

    /** A provider's address: the connection's own, else its default. */
    private static function base(string $base, string $default): string
    {
        return rtrim(trim($base) !== '' ? trim($base) : $default, '/');
    }

    /** What a check's answer says of the key: accepted (with what is left, when said), refused, or no verdict. @return array{ok: ?bool, text: string} */
    private static function verdict(string $name, ?HttpResponse $r, string $left): array
    {
        if ($r === null) { return ['ok' => null, 'text' => 'Could not reach ' . $name . ' within ' . self::TIMEOUT . ' seconds. Check this machine\'s connection, then check again.']; }
        if ($r->status >= 200 && $r->status < 300) { return ['ok' => true, 'text' => $name . ' accepts this key' . ($left !== '' ? ': ' . $left : '') . '.']; }
        return match (true) {
            $r->status === 429 => ['ok' => null, 'text' => $name . '\'s rate limit answered, which says nothing about the key. Wait a minute and check again.'],
            $r->status >= 500 => ['ok' => null, 'text' => $name . ' did not answer properly (' . $r->status . '). Try again in a few minutes.'],
            default => ['ok' => false, 'text' => $name . ' refused this key. Copy it again from your ' . $name . ' dashboard.'],
        };
    }

    /**
     * An OpenAI-compatible endpoint: whether it answers its models list (GET <address>/models, free: it runs no model) with
     * the key when there is one, and whether it lists the planner's and the reader's models. The address may be on this
     * machine or its network (never a cloud metadata service). @return array{ok: ?bool, text: string}
     */
    public static function compatible(string $address, string $key, string $planner, string $reader): array
    {
        $address = rtrim(trim($address), '/');
        if ($address === '' || preg_match('#^https?://#i', $address) !== 1) { return ['ok' => false, 'text' => 'Type the endpoint\'s address first, like http://localhost:11434/v1.']; }
        $checked = \App\Lib\Net\OutboundUrl::inspect($address . '/models', true);
        if ($checked['why'] !== null) { return ['ok' => false, 'text' => 'That address cannot be checked: ' . $checked['why']]; }
        $r = self::get($address . '/models', trim($key) !== '' ? ['Authorization' => 'Bearer ' . trim($key)] : []);
        if ($r === null) { return ['ok' => false, 'text' => 'Nothing answers at ' . $address . ' within ' . self::TIMEOUT . ' seconds. Start the server (Ollama: ollama serve), then check again.']; }
        if (in_array($r->status, [401, 403], true)) { return ['ok' => false, 'text' => 'The endpoint refused this key.']; }
        $ids = array_map(static fn($m): string => is_array($m) ? (string) ($m['id'] ?? ($m['name'] ?? '')) : '', (array) ($r->json()['data'] ?? []));
        if ($r->status < 200 || $r->status >= 300 || !is_array($r->json()['data'] ?? null)) {
            return ['ok' => false, 'text' => 'The server at ' . $address . ' answered, but not as an OpenAI-compatible API does (' . $r->status . '). Check the address (it ends in /v1 for most).'];
        }
        $lacks = array_values(array_unique(array_filter([$planner, $reader], static fn(string $m): bool => $m !== '' && !in_array($m, $ids, true)
            && !(!str_contains($m, ':') && in_array($m . ':latest', $ids, true)))));
        return $lacks === [] ? ['ok' => true, 'text' => 'The endpoint answers' . ($planner . $reader !== '' ? ' and has ' . implode(' and ', array_unique(array_filter([$planner, $reader]))) : '') . '.']
            : ['ok' => false, 'text' => 'The endpoint answers, but does not list ' . implode(' or ', $lacks) . '. Pull or enable it there (Ollama: ollama pull ' . $lacks[0] . ').'];
    }

    /** A connection's check (Settings, Providers), by its provider: free, or Serper's one search. @return array{ok: ?bool, text: string} */
    public static function connection(\App\Lib\Settings\Connection $c): array
    {
        return match ($c->adapter) {
            'anthropic' => self::anthropic($c->key),
            'openai' => self::openai($c->key),
            'ujeebu' => self::ujeebu($c->key),
            'serper' => self::serper($c->key, $c->baseUrl),
            'serpapi' => self::serpapi($c->key, $c->baseUrl),
            'scrapingbee' => self::scrapingbee($c->key, $c->baseUrl),
            'zenrows' => self::zenrows($c->key, $c->baseUrl),
            'zyte' => self::zyte($c->key, $c->baseUrl),
            'scraperapi' => self::scraperapi($c->key, $c->baseUrl),
            'firecrawl' => self::firecrawl($c->key, $c->baseUrl),
            'brightdata' => self::brightdata($c->key, $c->baseUrl, (string) ($c->options['zone'] ?? ''), (string) ($c->options['serp_zone'] ?? '')),
            'compatible' => self::compatible($c->address(), $c->key, (string) ($c->options['planner_model'] ?? ''), (string) ($c->options['reader_model'] ?? '')),
            default => ['ok' => true, 'text' => 'Nothing to check: it needs no key.'],
        };
    }

    /** @param array<string,string> $headers */
    private static function get(string $url, array $headers): ?HttpResponse
    {
        try {
            $r = self::http()->get($url, $headers);
        } catch (\Throwable) {
            return null;
        }
        return $r->status === 0 ? null : $r;
    }

    /** $text without the key (a provider may echo part of it), one line, at most 200 characters. */
    private static function scrub(string $text, string $key): string
    {
        if ($key !== '') {
            $text = str_replace($key, '[your key]', $text);
            if (strlen($key) > 12) { $text = str_replace([substr($key, 0, 12), substr($key, -12)], '[your key]', $text); }
        }
        $text = (string) preg_replace('/sk-ant-[A-Za-z0-9_-]+/', '[a key]', $text);
        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $text)), 0, 200);
    }
}
