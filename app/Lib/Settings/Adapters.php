<?php
namespace App\Lib\Settings;

/**
 * The capability matrix of the self-hosted edition's provider adapters (app/Config/provider_adapters.json): which roles a
 * connection of each can hold, the search types it serves, whether it renders JavaScript, how a request picks a country,
 * what it meters, whether it needs a key or an address, and what its check costs. Data, never a list in code: Settings,
 * setup, the routing, the planner's tools and the docs all read it.
 */
final class Adapters
{
    /** The six roles, in the order Settings lists them. */
    public const ROLES = ['serp', 'page', 'js_page', 'crawl', 'planner', 'reader'];
    /** The roles an AI connection holds (each entry with its model). */
    public const AI_ROLES = ['planner', 'reader'];

    /** @var array<string, mixed>|null the file, as read */
    private static ?array $file = null;

    /** @return array<string, mixed> */
    private static function file(): array
    {
        if (self::$file === null) {
            $d = json_decode((string) @file_get_contents(dirname(__DIR__, 2) . '/Config/provider_adapters.json'), true);
            self::$file = is_array($d) ? $d : ['adapters' => [], 'roles' => []];
        }
        return self::$file;
    }

    /** @return list<string> the adapters shipped */
    public static function names(): array
    {
        return array_keys((array) (self::file()['adapters'] ?? []));
    }

    public static function exists(string $adapter): bool
    {
        return isset(self::file()['adapters'][$adapter]);
    }

    /** @return array<string, mixed> the adapter's row ([] for none) */
    public static function of(string $adapter): array
    {
        return (array) (self::file()['adapters'][$adapter] ?? []);
    }

    public static function label(string $adapter): string
    {
        return (string) (self::of($adapter)['label'] ?? $adapter);
    }

    /** The role in words. */
    public static function roleLabel(string $role): string
    {
        return (string) (self::file()['roles'][$role] ?? $role);
    }

    /** Whether a connection of $adapter can hold $role. */
    public static function serves(string $adapter, string $role): bool
    {
        return in_array($role, (array) (self::of($adapter)['roles'] ?? []), true);
    }

    /** @return list<string> the search types $adapter serves (search, news, maps, jobs, videos) */
    public static function searchTypes(string $adapter): array
    {
        return array_values(array_map('strval', (array) (self::of($adapter)['serp_types'] ?? [])));
    }

    /**
     * Whether $adapter reads a page as served first and renders it only when it needs its JavaScript (the built-in fetcher,
     * which renders none; ScrapingBee, ZenRows, Zyte API, ScraperAPI, which render on demand): a page role that starts on it
     * asks a plain read, and a page with no text without its JavaScript goes on to the JavaScript pages role.
     */
    public static function plainFirst(string $adapter): bool
    {
        return (bool) (self::of($adapter)['plain_first'] ?? false);
    }

    /** 'required', 'optional' or 'none'. */
    public static function key(string $adapter): string
    {
        return (string) (self::of($adapter)['key'] ?? 'required');
    }

    /** The adapter's default model for an AI role ('' for none: the connection must name one). */
    public static function defaultModel(string $adapter, string $role): string
    {
        return (string) (self::of($adapter)['models'][$role] ?? '');
    }

    /** The adapter's check: its cost (free, credits, none) and what it does. @return array{cost: string, what: string} */
    public static function check(string $adapter): array
    {
        $c = (array) (self::of($adapter)['check'] ?? []);
        return ['cost' => (string) ($c['cost'] ?? 'none'), 'what' => (string) ($c['what'] ?? '')];
    }

    /** @return list<string> providers planned for 1.1 (named in the docs, never offered as an option) */
    public static function later(): array
    {
        return array_values(array_map('strval', (array) (self::file()['later'] ?? [])));
    }
}
