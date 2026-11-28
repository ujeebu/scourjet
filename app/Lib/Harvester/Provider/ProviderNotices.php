<?php
namespace App\Lib\Harvester\Provider;

/**
 * What a role's fallback chains had to say in this process (a connection left out for a refused key, a request sent to the
 * next one after a time-out that may have been billed), once each, until a pass's events read them (drain()).
 */
final class ProviderNotices
{
    /** @var array<string, true> */
    private static array $said = [];
    /** @var list<string> */
    private static array $pending = [];

    public static function add(string $notice): void
    {
        if (isset(self::$said[$notice])) { return; }
        self::$said[$notice] = true;
        self::$pending[] = $notice;
    }

    /** @return list<string> the notices not read yet */
    public static function drain(): array
    {
        $out = self::$pending;
        self::$pending = [];
        return $out;
    }

    public static function reset(): void
    {
        self::$said = [];
        self::$pending = [];
    }
}
