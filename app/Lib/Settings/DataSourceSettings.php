<?php
namespace App\Lib\Settings;

use App\Lib\Engine\DataApi\{ApiDescription, DataApis, InstallSources};

/**
 * Settings > Data sources (self-hosted): each shipped data API's switch and, for one that takes a key, its key, kept in the
 * settings file as the connections' keys are (SettingsStore: `data_sources.<id>.on`, `data_sources.<id>.key`; mode 600, never
 * shown back, only its last four characters). A key saved here is put, at each process's start, in the environment variable
 * its description names (key.env: SJ_GITHUB_TOKEN...; ProviderSetup::env, SelfHostedBoot), where the API reads it as a call
 * leaves (ApiDescription::withKey); one set in that variable by hand works as well, and a key typed here wins over it.
 *
 * A switch is saved only where it differs from its API's default (Engine\DataApi\InstallSources: a keyless one on, a keyed one
 * once its key is set), so an API with no switch of its own follows its key; a key typed for an API that had none turns it on.
 */
final class DataSourceSettings
{
    public function __construct(private readonly SettingsStore $store, private readonly string $workspace = 'default') {}

    public static function app(): self
    {
        return new self(new SettingsStore());
    }

    /** The install's choice as saved now. */
    public function choice(): InstallSources
    {
        return InstallSources::fromSettings($this->store->stored($this->workspace));
    }

    /** The key saved here for $api ('' none). */
    private function savedKey(string $id): string
    {
        $k = $this->store->stored($this->workspace)[InstallSources::KEY][$id]['key'] ?? '';
        return is_string($k) ? trim($k) : '';
    }

    /**
     * Where $api's key comes from: 'settings' (saved here), 'env' (its environment variable, set by hand: not a value an earlier
     * start took from Settings), '' (none, or it takes no key).
     */
    public function keySource(ApiDescription $api): string
    {
        if ($api->keyEnv() === '') { return ''; }
        if ($this->savedKey($api->id()) !== '') { return 'settings'; }
        return self::envKeySet($api) ? 'env' : '';
    }

    /** Whether $api's variable holds a key set by hand (not one an earlier start of this install took from Settings). */
    private static function envKeySet(ApiDescription $api): bool
    {
        $fromSettings = array_filter(explode(',', (string) getenv(ProviderSetup::SETTINGS_ENV)));
        $v = getenv($api->keyEnv());
        return !in_array($api->keyEnv(), $fromSettings, true) && is_string($v) && trim($v) !== '';
    }

    /** Whether $api's key is set (here or in its variable). */
    public function keySet(ApiDescription $api): bool
    {
        return $this->keySource($api) !== '';
    }

    /** The saved key's last four characters ("…a1b2"), '' when none is saved here. */
    public function keyPreview(ApiDescription $api): string
    {
        $k = $this->savedKey($api->id());
        return $k === '' ? '' : '…' . substr($k, -4);
    }

    /** Whether $api is on now, its key as this page knows it (saved here, or its variable). */
    public function on(ApiDescription $api): bool
    {
        return $this->choice()->on($api, $this->keySet($api)) && (!$api->keyRequired() || $this->keySet($api));
    }

    /**
     * Saves the switches of the APIs the form showed ($shown: their ids; $on: the ones left checked) and the keys typed ($keys:
     * id => key; blank keeps the saved one), and removes the saved keys of $clear. A key that does not look like one is refused
     * (its words by id) and nothing of that API is saved. A switch equal to its API's default is not kept (it follows the key).
     *
     * @param list<string> $shown @param list<string> $on @param array<string, string> $keys @param list<string> $clear
     * @return array<string, string> api id => why its key was refused
     */
    public function save(DataApis $apis, array $shown, array $on, array $keys, array $clear = []): array
    {
        $stored = (array) ($this->store->stored($this->workspace)[InstallSources::KEY] ?? []);
        $errors = [];
        foreach ($shown as $id) {
            $api = $apis->get((string) $id);
            if ($api === null) { continue; }
            $id = $api->id();
            $row = is_array($stored[$id] ?? null) ? $stored[$id] : [];
            $typed = $api->keyEnv() !== '' ? trim((string) ($keys[$id] ?? '')) : '';
            if ($typed !== '' && (strlen($typed) < 8 || strlen($typed) > 400 || preg_match('/\s/', $typed) === 1)) {
                $errors[$id] = 'That does not look like a valid key.';
                continue;
            }
            $hadKey = $this->keySet($api);
            if (in_array($id, $clear, true)) { unset($row['key']); }
            if ($typed !== '') { $row['key'] = $typed; }
            $keySet = trim((string) ($row['key'] ?? '')) !== '' || ($api->keyEnv() !== '' && self::envKeySet($api));
            // A key typed for an API that had none turns it on.
            $want = in_array($id, $on, true) || ($typed !== '' && !$hadKey);
            $default = !$api->keyRequired() || $keySet;
            if ($want === $default) { unset($row['on']); } else { $row['on'] = $want; }
            if ($row === []) { unset($stored[$id]); } else { $stored[$id] = $row; }
        }
        $this->store->save($this->workspace, [InstallSources::KEY => null]);
        if ($stored !== []) { $this->store->save($this->workspace, [InstallSources::KEY => $stored]); }
        return $errors;
    }

    /**
     * The environment a process of the install runs with for its data APIs: each key saved here under the variable its API's
     * description names (ProviderSetup::env). @param array<string, mixed> $settings what Settings saved @return array<string, string>
     */
    public static function env(array $settings, ?DataApis $apis = null): array
    {
        $apis ??= DataApis::installed();
        $out = [];
        foreach ((array) ($settings[InstallSources::KEY] ?? []) as $id => $row) {
            $key = is_array($row) && is_string($row['key'] ?? null) ? trim($row['key']) : '';
            $api = $apis->get((string) $id);
            if ($key === '' || $api === null || $api->keyEnv() === '') { continue; }
            $out[$api->keyEnv()] = $key;
        }
        return $out;
    }
}
