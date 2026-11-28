<?php
namespace App\Lib\Local;

use App\Lib\Settings\{ProviderSetup, SettingsStore};

/**
 * Whether the self-hosted install has what a new search needs (Settings\ProviderSetup): an AI (an Anthropic or OpenAI key,
 * or an OpenAI-compatible endpoint such as a local model) and a way to read pages (a Ujeebu key, or the built-in fetcher), from the settings or
 * the environment. A search provider (Ujeebu, Serper) is not needed to start: without one a search reads only the pages its
 * request names, which the notice says. Setup's "Later" leaves them missing: the demo and every page stay open, and a new
 * search is refused with a link to the setup's key step (missing()).
 */
final class LocalKeys
{
    /** @return list<string> what is missing: 'ai', 'pages' (empty: a search can start) */
    public static function missing(?array $settings = null): array
    {
        return array_keys(self::setup($settings)->missing());
    }

    /**
     * Home's notice while something a search needs is missing (the shape of the hosted StartNotice: reason, text, href,
     * link), or null. It holds new searches back: what an install lacks but can search without is searchNote()'s.
     * @return array{reason: string, text: string, href: string, link: string}|null
     */
    public static function notice(?array $settings = null): ?array
    {
        $m = array_keys(self::setup($settings)->missing());
        if ($m === []) { return null; }
        $what = match (true) {
            count($m) === 2 => 'you choose the AI and add a way to read pages',
            $m[0] === 'ai' => 'you choose the AI (an Anthropic or OpenAI key, or an OpenAI-compatible endpoint such as a local model)',
            default => 'you add a way to read pages (a Ujeebu key, or the built-in fetcher)',
        };
        return ['reason' => 'keys_missing', 'text' => 'New searches start once ' . $what . '. The demo search stays open.',
            'href' => '/first-run/keys', 'link' => 'Add keys'];
    }

    /** What a search does without a search provider (ProviderSetup::NO_SEARCH), when the install has none; else null. */
    public static function searchNote(?array $settings = null): ?string
    {
        return self::setup($settings)->notes()[0] ?? null;
    }

    /** The install's setup: $settings (what Settings hold), else what the install saved, with the environment. */
    private static function setup(?array $settings): ProviderSetup
    {
        return ProviderSetup::of($settings ?? (new SettingsStore())->stored('default'), getenv() ?: []);
    }
}
