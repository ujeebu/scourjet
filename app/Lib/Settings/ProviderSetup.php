<?php
namespace App\Lib\Settings;

/**
 * A self-hosted process's view of its install's providers at its start (SelfHostedBoot): the routing (Routing: the
 * connections and the six roles' ordered lists), read from what Settings saved with the environment as the fallback, and
 * the environment the process and the ones it starts run with (each data connection's key under its variable, the
 * built-in fetcher's switch, each data API's key Settings > Data sources hold under its description's variable), and the data
 * APIs the install turned on (dataSources()). A search needs the AI (a planner and a reader) and a way to read pages (missing()); without a
 * web search connection it reads only the pages its request names (notes()).
 *
 * A process inherits its parent's environment, its parent's boot included: the values that boot took from Settings are
 * named in SETTINGS_ENV. They are Settings', never the environment's: each is taken from Settings again, and one Settings
 * no longer give is unset (exports()).
 */
final class ProviderSetup
{
    public const NEEDS_AI = Routing::NEEDS_AI;
    public const NEEDS_PAGES = Routing::NEEDS_PAGES;
    public const NO_SEARCH = Routing::NO_SEARCH;

    /** The names of the values a boot of this install took from Settings, comma separated (process to process, never a person). */
    public const SETTINGS_ENV = 'SJ_SETTINGS_ENV';

    /**
     * @param list<string> $fromSettings @param list<string> $stale
     * @param array<string, string> $dataEnv the data APIs' keys Settings hold, by their variable (DataSourceSettings::env)
     */
    private function __construct(private readonly Routing $routing, private readonly array $fromSettings, private readonly array $stale,
        private readonly array $dataEnv = [], private readonly ?\App\Lib\Engine\DataApi\InstallSources $dataSources = null) {}

    /** The install's state: the saved Settings of its one workspace (under $storageDir, else the app's) and $env (getenv()). @param ?array<string,string> $env */
    public static function forInstall(?string $storageDir = null, ?array $env = null): self
    {
        return self::of((new SettingsStore($storageDir))->stored('default'), $env ?? (getenv() ?: []));
    }

    /** @param array<string, mixed> $settings what the install saved (SettingsStore::stored) @param array<string, string> $env the process's */
    public static function of(array $settings, array $env): self
    {
        $earlier = array_values(array_filter(explode(',', (string) ($env[self::SETTINGS_ENV] ?? ''))));
        $env = array_diff_key($env, array_flip($earlier));   // an earlier boot's values are Settings': read from Settings again
        $routing = Routing::fromSettings($settings, $env);
        // The data APIs' keys Settings > Data sources hold, each under its description's variable (a connection's wins a clash).
        $data = array_diff_key(DataSourceSettings::env($settings), $routing->env());
        $out = $routing->env() + $data;
        $stale = array_values(array_diff($earlier, array_keys($out)));
        // Settings turned the built-in fetcher off over an environment that turns it on: unset where it is inherited.
        $on = \App\Lib\Harvester\Provider\BuiltinFetchProvider::ENV_ON;
        if (!isset($out[$on]) && isset($env[$on])) { $stale[] = $on; }
        return new self($routing, array_values(array_unique([...$routing->settingsNames(), ...array_keys($data)])), array_values(array_unique($stale)),
            $data, \App\Lib\Engine\DataApi\InstallSources::fromSettings($settings));
    }

    /** The install's data sources (Settings > Data sources: each API's switch; the others at their default). */
    public function dataSources(): \App\Lib\Engine\DataApi\InstallSources
    {
        return $this->dataSources ?? \App\Lib\Engine\DataApi\InstallSources::defaults();
    }

    public function routing(): Routing
    {
        return $this->routing;
    }

    /** The adapter searches go to first ('ujeebu', 'serper'), null when no connection searches. */
    public function searchProvider(): ?string
    {
        $id = $this->routing->role('serp')[0] ?? null;
        return $id !== null ? $this->routing->connection($id)?->adapter : null;
    }

    /** The adapter pages are read with first ('ujeebu', 'builtin'), null when none. */
    public function pageProvider(): ?string
    {
        $id = $this->routing->role('page')[0] ?? ($this->routing->role('js_page')[0] ?? null);
        return $id !== null ? $this->routing->connection($id)?->adapter : null;
    }

    public function readyToSearch(): bool
    {
        return $this->missing() === [];
    }

    /** @return array<string, string> 'ai', 'pages' => a sentence: what a search needs and the install lacks */
    public function missing(): array
    {
        return $this->routing->missing();
    }

    /** @return list<string> what a search does without a search provider (Routing::NO_SEARCH), when the install has none */
    public function notes(): array
    {
        return $this->routing->role('serp') === [] ? [Routing::NO_SEARCH] : [];
    }

    /** @return array<string, string> the environment a process of this install runs with, the set values only (its data APIs' keys too) */
    public function env(): array
    {
        return $this->routing->env() + $this->dataEnv;
    }

    /** @return array<string, string|false> what a process's start changes in its environment (SelfHostedBoot) */
    public function exports(): array
    {
        return $this->env() + array_fill_keys($this->stale, false)
            + [self::SETTINGS_ENV => $this->fromSettings !== [] ? implode(',', $this->fromSettings) : false];
    }
}
