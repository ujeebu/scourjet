<?php

namespace App\Lib\Credits;

use App\Lib\Clock;
use App\Lib\Settings\SettingsStore;
use App\Lib\Harvester\Http\CurlHttpTransport;

/**
 * Normalized, cached credit balance for the nav widget + Credits page.
 *
 * Reads the data-provider key from SettingsStore (server-side only — the key is
 * never sent to the browser), fetches the provider balance, and caches it to
 * storage/scourjet/cache/credits-{workspace}.json for `ttl` seconds. The widget
 * reads the cache on every page; the Credits page may force a refresh. Caching
 * keeps us well under Ujeebu's 10 /account calls/min limit.
 */
final class CreditsService
{
    private string $storageDir;

    public function __construct(
        private ?CreditsProvider $provider = null,
        private ?SettingsStore $settings = null,
        ?string $storageDir = null,
        private int $ttl = 300
    ) {
        $this->storageDir = $storageDir
            ?: (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 3) . '/storage/scourjet');
        $this->settings ??= new SettingsStore($this->storageDir);
    }

    /**
     * Which Ujeebu account the balance reflects: prod, the account runs lead with. QA only when
     * it is opted in (UJEEBU_USE_QA=1) and has a key, as for the provider chains (providers.yml).
     * Returns ['key'=>, 'base'=>] so the right /account is queried.
     */
    private function creds(string $workspaceId): array
    {
        $p  = $this->settings->get($workspaceId)['providers'] ?? [];
        $qa = trim((string) ($p['ujeebu_qa'] ?? ''));
        $qaBase = $qa !== '' && getenv('UJEEBU_USE_QA') === '1' ? self::qaBase() : null;
        if ($qaBase !== null) { return ['key' => $qa, 'base' => $qaBase]; }  // ujeebu-qa
        // The Ujeebu connection the install's routing uses (Settings\Routing: Setup and Settings > Providers save keys as
        // named connections; an install saved before them is read through its old providers.ujeebu field).
        $u = \App\Lib\Settings\Routing::fromSettings($this->settings->stored($workspaceId), getenv() ?: [])->firstDataOf('ujeebu');
        return $u !== null
            ? ['key' => $u->key, 'base' => $u->baseUrl !== '' ? $u->baseUrl : 'https://api.ujeebu.com']
            : ['key' => trim((string) ($p['ujeebu'] ?? '')), 'base' => 'https://api.ujeebu.com'];
    }

    /** The QA gateway's address, from the catalog (a development setup's providers.dev.yml); null where there is none. */
    private static function qaBase(): ?string
    {
        try {
            return \App\Lib\Harvester\Provider\ProviderCatalog::fromFile(dirname(__DIR__, 2) . '/Config/providers.yml')->instance('ujeebu-qa')->baseUri;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function creditsProvider(string $base): CreditsProvider
    {
        return $this->provider ?? new UjeebuCreditsProvider(new CurlHttpTransport(15), $base);
    }

    public function hasProviderKey(string $workspaceId): bool
    {
        return $this->key($workspaceId) !== '';
    }

    /**
     * Whether credits mean anything on this install: hosted (one balance in credits), or self-hosted with a Ujeebu key (its
     * credits are metered and capped), or with no search or page provider yet (Ujeebu's credits are what it offers). With
     * other search and page providers alone, each bills in its own units: their cost is said in dollars
     * (Usage\ProviderSpend), and a credit cap, an "ask me past" in credits or a credit estimate is none.
     */
    public static function apply(string $workspaceId, ?self $credits = null): bool
    {
        return \App\Lib\Account\Edition::isHosted() || ($credits ?? new self())->hasProviderKey($workspaceId) || self::otherProviders() === [];
    }

    /**
     * The install's search and page providers other than Ujeebu that can be used (a key where one is needed), by their names
     * in Settings: they bill the person directly, their balances read from Settings, Providers (Check). [] hosted.
     *
     * @return list<string>
     */
    public static function otherProviders(?string $storageDir = null): array
    {
        if (\App\Lib\Account\Edition::isHosted()) { return []; }
        $out = [];
        foreach (\App\Lib\Settings\Routing::forInstall($storageDir)->connections() as $c) {
            if (in_array($c->adapter, ['ujeebu', 'builtin'], true) || !$c->usable()) { continue; }
            foreach (array_diff(\App\Lib\Settings\Adapters::ROLES, \App\Lib\Settings\Adapters::AI_ROLES) as $role) {
                if (\App\Lib\Settings\Adapters::serves($c->adapter, $role)) { $out[$c->label] = true; break; }
            }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * Cached balance only — NEVER triggers a network fetch. Used by the nav
     * widget, which renders on every page; the Credits page calls balance()
     * (with forceRefresh) to actually hit /account and warm this cache.
     *
     * @return array{hasKey:bool,provider:string,plan:?string,used:?int,quota:?int,remaining:?int,stale:bool,error:?string}
     */
    public function peek(string $workspaceId): array
    {
        if ($this->key($workspaceId) === '') {
            return $this->shape(false, null, null, null, null, false, null);
        }
        $cacheFile = $this->cacheFile($workspaceId);
        if (is_file($cacheFile)) {
            $c = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($c)) {
                $stale = (Clock::now() - (int) filemtime($cacheFile)) >= $this->ttl;
                return $this->shape(true, $c['plan'] ?? null, $c['used'] ?? null, $c['quota'] ?? null, $c['remaining'] ?? null, $stale, null);
            }
        }
        // Keyed but not yet fetched — unknown balance, no fetch here.
        return $this->shape(true, null, null, null, null, false, null);
    }

    /**
     * @return array{hasKey:bool,provider:string,plan:?string,used:?int,quota:?int,remaining:?int,stale:bool,error:?string}
     */
    public function balance(string $workspaceId, bool $forceRefresh = false): array
    {
        $key = $this->key($workspaceId);
        if ($key === '') {
            return $this->shape(false, null, null, null, null, false, null);
        }

        $cacheFile = $this->cacheFile($workspaceId);
        if (!$forceRefresh && is_file($cacheFile) && (Clock::now() - (int) filemtime($cacheFile)) < $this->ttl) {
            $c = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($c)) {
                return $this->shape(true, $c['plan'] ?? null, $c['used'] ?? null, $c['quota'] ?? null, $c['remaining'] ?? null, false, null);
            }
        }

        try {
            $b = $this->creditsProvider($this->creds($workspaceId)['base'])->fetch($key);
            $out = $this->shape(true, $b['plan'], $b['used'], $b['quota'], $b['remaining'], false, null);
            $this->writeCache($cacheFile, $out);
            return $out;
        } catch (\Throwable $e) {
            // Degrade to stale cache if we have one, else a keyed-but-unknown shape.
            if (is_file($cacheFile)) {
                $c = json_decode((string) file_get_contents($cacheFile), true);
                if (is_array($c)) {
                    return $this->shape(true, $c['plan'] ?? null, $c['used'] ?? null, $c['quota'] ?? null, $c['remaining'] ?? null, true, $e->getMessage());
                }
            }
            return $this->shape(true, null, null, null, null, true, $e->getMessage());
        }
    }

    private function key(string $workspaceId): string
    {
        return $this->creds($workspaceId)['key'];
    }

    private function shape(bool $hasKey, ?string $plan, ?int $used, ?int $quota, ?int $remaining, bool $stale, ?string $error): array
    {
        return [
            'hasKey'    => $hasKey,
            'provider'  => 'ujeebu',
            'plan'      => $plan,
            'used'      => $used,
            'quota'     => $quota,
            'remaining' => $remaining,
            'stale'     => $stale,
            'error'     => $error,
        ];
    }

    private function cacheFile(string $workspaceId): string
    {
        $dir = $this->storageDir . '/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $workspaceId) ?: 'default';
        return $dir . '/credits-' . $safe . '.json';
    }

    private function writeCache(string $file, array $data): void
    {
        @file_put_contents($file, json_encode($data, JSON_UNESCAPED_SLASHES));
    }
}
