<?php

namespace App\Lib\Settings;

/**
 * Workspace settings — JSON-backed, one file per workspace under
 * storage/scourjet/settings/{workspaceId}.json. Holds the LLM config (provider,
 * model, key), data-provider keys (e.g. Ujeebu), and notification routing.
 *
 * The community build is bring-your-own-keys: keys entered in the Settings UI
 * persist here (server-local, gitignored, mode 600) and are used by runs. Keys are never
 * rendered back to the UI — only their presence ("configured") is shown.
 */
final class SettingsStore
{
    private string $dir;

    public function __construct(?string $storageDir = null)
    {
        $base = $storageDir
            ?: (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 3) . '/storage/scourjet');
        $this->dir = $base . '/settings';
    }

    /** Defaults merged under any persisted values. */
    public static function defaults(): array
    {
        return [
            'llm' => [
                'mode'     => 'hosted',          // hosted | local
                'provider' => 'Anthropic',       // Anthropic | OpenAI
                'model'    => '',                // the fast (reading) model of an install set up before connections; '' the adapter's default (Routing::legacy)
                'strong_model' => '',            // the planning model, likewise
                'key'      => '',
                'endpoint' => 'http://localhost:11434',
                'localModel' => 'qwen3.5:9b',
                'localStrongModel' => '',        // '' the local model itself
                'budget_monthly_usd' => 0,       // monthly LLM spend ceiling in USD (0 = no budget)
            ],
            'providers' => [
                'ujeebu'     => '',              // serp/scrape/extract (PROD: api.ujeebu.com)
                'serper'     => '',              // serp (serper.dev)
                'scraperapi' => '',              // scrape (scraperapi.com)
            ],
            // The built-in fetcher (Provider\BuiltinFetchProvider): plain HTTP from this machine, robots.txt respected.
            'fetch' => ['builtin' => false],
            // A search the person starts waits on its plan-ready card (Proceed) unless this is on
            // and the first pass is expected under their "ask me past" limit (SearchLoop::asksFirst).
            'search' => ['start_right_away' => false],
            // An export carries each value's own page as a column of its own (<column>_source) when this is on.
            'export' => ['value_sources' => false],
            'notifications' => [
                // Email on for every event by default. In-app (the bell and page toasts) is not
                // routed here: every event always shows there (NotificationService).
                'events'  => [
                    'run_complete' => ['email'],
                    'needs_decision' => ['email'],
                    'run_failed'   => ['email'],
                    'cap_halt'     => ['email'],
                    'plateau'      => ['email'],
                ],
                'webhook' => '',
                'email'   => '',
            ],
        ];
    }

    public function get(string $workspaceId): array
    {
        return $this->mergeDeep(self::defaults(), $this->stored($workspaceId));
    }

    /** What the workspace saved, without the defaults ([] when it saved nothing): a value here was saved, not defaulted. */
    public function stored(string $workspaceId): array
    {
        $file = $this->file($workspaceId);
        if (!is_file($file)) { return []; }
        $decoded = json_decode((string) file_get_contents($file), true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Merge $patch over what the workspace saved and persist that, never the defaults (merged in where Settings are read,
     * get()): a value no one saved stays unsaved, so the environment may give it (ProviderSetup). The Settings as read.
     */
    public function save(string $workspaceId, array $patch): array
    {
        $stored = $this->mergeDeep($this->stored($workspaceId), $patch);
        // Written whole or not at all (temp file, then rename): a reader or a live backup never sees half of it. It holds
        // provider keys, so the file is mode 600 (its temporary file too) in a 700 directory, whatever the umask was.
        \App\Lib\Local\PrivateFile::write(
            $this->file($workspaceId),
            (string) json_encode($stored, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
        return $this->mergeDeep(self::defaults(), $stored);
    }

    private function file(string $workspaceId): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $workspaceId) ?: 'default';
        return $this->dir . '/' . $safe . '.json';
    }

    private function mergeDeep(array $base, array $over): array
    {
        foreach ($over as $k => $v) {
            if (is_array($v) && isset($base[$k]) && is_array($base[$k]) && $this->isAssoc($base[$k])) {
                $base[$k] = $this->mergeDeep($base[$k], $v);
            } else {
                $base[$k] = $v;
            }
        }
        return $base;
    }

    private function isAssoc(array $a): bool
    {
        return $a !== [] && array_keys($a) !== range(0, count($a) - 1);
    }
}
