<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

/**
 * A self-hosted install's data sources (the open core's DataSourceChoice; Settings > Data sources, Settings\DataSourceSettings):
 * every shipped data API with the person's switch. One they never switched is on by default when it takes no key (or only an
 * optional one) and, when it needs a key, once that key is set (in Settings, or the environment variable its description
 * names); one they switched is as they set it. Respecting each API's own terms is the person's on their own install, so no
 * use of the data is refused here (conflict(): none).
 *
 * use() puts an install's choice in force for the process (Settings\SelfHostedBoot, from what Settings saved); current() reads
 * it. A process that never booted one (a test, a tool) gets the defaults (OwnKeys::dataSources).
 */
final class InstallSources implements DataSourceChoice
{
    /** Where Settings keep the switches and keys (SettingsStore: `data_sources.<id>.on`, `data_sources.<id>.key`). */
    public const KEY = 'data_sources';

    private static ?self $current = null;

    /** @param array<string, bool> $switches api id => on, as the person set it */
    private function __construct(private readonly array $switches) {}

    /** The choice Settings saved (SettingsStore::stored): each API's switch the person set; the others their default. @param array<string, mixed> $settings */
    public static function fromSettings(array $settings): self
    {
        $out = [];
        foreach ((array) ($settings[self::KEY] ?? []) as $id => $s) {
            if (is_array($s) && is_bool($s['on'] ?? null)) { $out[strtolower(trim((string) $id))] = $s['on']; }
        }
        return new self($out);
    }

    /** No switch set: every API at its default. */
    public static function defaults(): self
    {
        return new self([]);
    }

    /** The person's switch of an API (true, false), null when they never set one: it is at its default. */
    public function switched(string $id): ?bool
    {
        return $this->switches[strtolower(trim($id))] ?? null;
    }

    /**
     * Whether $api is on: as the person switched it, else by default (no key needed: on; a key needed: once it is set). $keySet
     * says whether its key is set when the caller knows better than this process's environment (Settings, right after a save).
     */
    public function on(ApiDescription $api, ?bool $keySet = null): bool
    {
        return $this->switches[$api->id()] ?? (!$api->keyRequired() || ($keySet ?? $api->keyValue() !== ''));
    }

    public function offers(ApiDescription $api): bool
    {
        return $this->on($api);
    }

    public function conflict(ApiDescription $api, DataUse $use): ?string
    {
        return null;
    }

    public function offWords(): string
    {
        return 'it is off in Settings > Data sources, or its key is not set';
    }

    /** The install's choice this process runs on (use()); null when none was put in force, and always when hosted. */
    public static function current(): ?self
    {
        return self::$current !== null && !\App\Lib\Account\Edition::isHosted() ? self::$current : null;
    }

    /** Run this process on $sources (null: none, the defaults). Where a process starts (SelfHostedBoot) and a test's setup. */
    public static function use(?self $sources): void
    {
        self::$current = $sources;
    }
}
