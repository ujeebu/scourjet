<?php

namespace App\Lib\Settings;

use App\Lib\Clock;
use App\Lib\Harvester\Http\HttpTransport;

/**
 * The models a provider offers, kept current for the Settings model picker.
 *
 * Each provider's list is fetched from its own models endpoint (Anthropic Models API, OpenAI
 * /v1/models, Ollama /api/tags) when a key (or, for Ollama, an endpoint) is set, and cached in
 * <dir>/models-<provider>.json with the time it was fetched. A failed fetch never touches the
 * cache: the last good list stays, and a provider never fetched falls back to a built-in list.
 * Nothing here is called while a page renders; callers refresh from the scheduler or a lazy request.
 */
final class ModelCatalog
{
    public const MAX_AGE = 86400;   // seconds before a cached list counts as stale
    public const RETRY_AFTER = 3600;   // seconds a failed fetch is left alone before trying again
    public const PROVIDERS = ['anthropic', 'openai', 'ollama'];

    private const BUILTIN = [
        'anthropic' => ['claude-opus-4-8', 'claude-sonnet-5-5', 'claude-haiku-5-5', 'claude-sonnet-4-6', 'claude-haiku-4-5'],
        'openai'    => ['gpt-6-luna', 'gpt-6.1-terra', 'gpt-6.2-sol', 'gpt-6.2-astra'],
        'ollama'    => ['qwen3.5:9b', 'llama3.1', 'llama3.2', 'qwen2.5', 'mistral', 'gemma2', 'phi4'],
    ];

    /** @var \Closure():int */
    private \Closure $clock;

    public function __construct(private readonly string $dir, private readonly HttpTransport $http, ?callable $clock = null)
    {
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : static fn(): int => Clock::now();
    }

    /** The catalog over the app's storage (the same directory the settings live in). */
    public static function forStorage(HttpTransport $http, ?string $storageDir = null): self
    {
        return new self($storageDir ?: (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 3) . '/storage/scourjet'), $http);
    }

    /** @return list<string> */
    public static function builtin(string $provider): array
    {
        return self::BUILTIN[$provider] ?? [];
    }

    /** The last good fetched list, else the built-in one. @return list<string> */
    public function models(string $provider): array
    {
        return $this->read($provider)['models'] ?? self::builtin($provider);
    }

    public function fetchedAt(string $provider): ?int
    {
        return $this->read($provider)['fetched_at'] ?? null;
    }

    public function isStale(string $provider): bool
    {
        $tried = (int) @file_get_contents($this->attemptFile($provider));
        if ($tried > 0 && ($this->clock)() - $tried < self::RETRY_AFTER) {
            return false;   // it failed a moment ago: don't ask again on every page open
        }
        $at = $this->fetchedAt($provider);
        return $at === null || ($this->clock)() - $at >= self::MAX_AGE;
    }

    /** Refresh when stale and there is something to ask with ($credential: API key, or the Ollama endpoint). */
    public function refreshIfStale(string $provider, string $credential): bool
    {
        return trim($credential) !== '' && $this->isStale($provider) && $this->refresh($provider, $credential);
    }

    /** Fetch and cache the provider's models. False (cache untouched) on any failure or an empty answer. */
    public function refresh(string $provider, string $credential): bool
    {
        $credential = trim($credential);
        if ($credential === '' || !in_array($provider, self::PROVIDERS, true)) {
            return false;
        }
        if ($provider === 'ollama' && !preg_match('#^https?://#i', $credential)) {
            return false;   // only an http(s) endpoint is ever fetched
        }
        $models = [];
        try {
            $models = match ($provider) {
                'anthropic' => $this->ids($this->get('https://api.anthropic.com/v1/models?limit=1000',
                    ['x-api-key' => $credential, 'anthropic-version' => '2023-06-01']), 'data', 'id'),
                'openai'    => $this->chat($this->ids($this->get('https://api.openai.com/v1/models', ['Authorization' => 'Bearer ' . $credential]), 'data', 'id')),
                'ollama'    => $this->ids($this->get(rtrim($credential, '/') . '/api/tags'), 'models', 'name'),
            };
        } catch (\Throwable $e) {
            error_log('SJ model list fetch failed (' . $provider . '): ' . $e->getMessage());
            $this->noteFailure($provider);
            return false;
        }
        if ($models === []) {
            $this->noteFailure($provider);
            return false;
        }
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0777, true);
        }
        $tmp = $this->file($provider) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode(['fetched_at' => ($this->clock)(), 'models' => $models], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (@file_put_contents($tmp, $json) === false || !@rename($tmp, $this->file($provider))) {
            @unlink($tmp);
            return false;
        }
        @unlink($this->attemptFile($provider));
        return true;
    }

    /**
     * The key (or Ollama endpoint) to ask each provider with: the workspace's primary and fallback
     * LLM settings first (an endpoint counts only for a side that runs locally), then the environment.
     * Providers with none are left at ''.
     *
     * @param array<string,mixed> $settings SettingsStore::get()
     * @param array<string,string> $env
     * @return array{anthropic:string, openai:string, ollama:string}
     */
    public static function credentials(array $settings, array $env): array
    {
        $out = [
            'anthropic' => (string) ($env['ANTHROPIC_API_KEY'] ?? ''),
            'openai'    => (string) ($env['OPENAI_API_KEY'] ?? ''),
            'ollama'    => (string) ($env['OLLAMA_BASE_URL'] ?? ''),
        ];
        // The install's connections: the first Anthropic and OpenAI key, and the first endpoint on its own network (an Ollama).
        if (is_array($settings['connections'] ?? null)) {
            foreach (array_reverse(Routing::fromSettings($settings, $env)->connections()) as $c) {
                if (in_array($c->adapter, ['anthropic', 'openai'], true) && $c->key !== '') { $out[$c->adapter] = $c->key; }
                if ($c->adapter === 'compatible' && $c->isLocal()) { $out['ollama'] = preg_replace('#/v1$#', '', $c->address()) ?? $c->address(); }
            }
            return $out;
        }
        $llm = (array) ($settings['llm'] ?? []);
        foreach ([$llm, (array) ($llm['fallback'] ?? [])] as $side) {
            if (($side['mode'] ?? 'hosted') === 'local') {
                if (trim((string) ($side['endpoint'] ?? '')) !== '') { $out['ollama'] = trim((string) $side['endpoint']); }
            } elseif (trim((string) ($side['key'] ?? '')) !== '') {
                $p = strtolower((string) ($side['provider'] ?? ''));
                if (isset($out[$p])) { $out[$p] = trim((string) $side['key']); }
            }
        }
        return $out;
    }

    /**
     * Refresh every provider that has a credential, stale or not (the daily scheduler pass).
     *
     * @param array<string,string> $credentials provider => key/endpoint, as credentials() returns
     * @return array<string,bool> provider => whether its list was refreshed (providers with no credential are left out)
     */
    public function refreshAll(array $credentials): array
    {
        $out = [];
        foreach (self::PROVIDERS as $p) {
            if (trim((string) ($credentials[$p] ?? '')) !== '') { $out[$p] = $this->refresh($p, (string) $credentials[$p]); }
        }
        return $out;
    }

    /**
     * credentials() over several workspaces' settings: the first non-empty credential per provider wins, then the environment's.
     *
     * @param list<array<string,mixed>> $settingsList
     * @param array<string,string> $env
     * @return array{anthropic:string, openai:string, ollama:string}
     */
    public static function credentialsAcross(array $settingsList, array $env): array
    {
        $out = self::credentials([], $env);
        $found = [];
        foreach ($settingsList as $settings) {
            foreach (self::credentials($settings, []) as $p => $cred) {
                if ($cred !== '') { $found[$p] ??= $cred; }
            }
        }
        return $found + $out;
    }

    /** @param array<string,string> $headers */
    private function get(string $url, array $headers = []): string
    {
        $r = $this->http->get($url, $headers);
        if ($r->status !== 200) {
            throw new \RuntimeException("HTTP {$r->status} from {$url}");
        }
        return $r->body;
    }

    /** @return list<string> the string $field of every entry of $list in the JSON $body */
    private function ids(string $body, string $list, string $field): array
    {
        $decoded = json_decode($body, true);
        $out = [];
        foreach ((array) ($decoded[$list] ?? []) as $m) {
            $id = is_array($m) ? trim((string) ($m[$field] ?? '')) : '';
            if ($id !== '' && !in_array($id, $out, true)) { $out[] = $id; }
        }
        return $out;
    }

    /** OpenAI lists every model it serves; keep the chat ones, alphabetically. @param list<string> $ids @return list<string> */
    private function chat(array $ids): array
    {
        $keep = array_values(array_filter($ids, static fn(string $id): bool =>
            preg_match('/^(gpt-|chatgpt-|o\d)/', $id) === 1
            && preg_match('/(embedding|tts|whisper|audio|realtime|image|transcribe|moderation|dall-e)/', $id) !== 1));
        sort($keep, SORT_STRING);
        return $keep;
    }

    private function noteFailure(string $provider): void
    {
        if (!is_dir($this->dir)) { @mkdir($this->dir, 0777, true); }
        @file_put_contents($this->attemptFile($provider), (string) ($this->clock)());
    }

    private function attemptFile(string $provider): string
    {
        return $this->dir . '/models-' . $provider . '.attempt';
    }

    private function file(string $provider): string
    {
        return $this->dir . '/models-' . $provider . '.json';
    }

    /** @return array{fetched_at:int, models:list<string>}|null */
    private function read(string $provider): ?array
    {
        if (!in_array($provider, self::PROVIDERS, true) || !is_file($this->file($provider))) {
            return null;
        }
        $d = json_decode((string) @file_get_contents($this->file($provider)), true);
        $models = is_array($d) && is_array($d['models'] ?? null) ? array_values(array_filter($d['models'], 'is_string')) : [];
        return $models !== [] && is_int($d['fetched_at'] ?? null) ? ['fetched_at' => $d['fetched_at'], 'models' => $models] : null;
    }
}
