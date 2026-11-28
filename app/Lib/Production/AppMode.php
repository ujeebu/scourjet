<?php
namespace App\Lib\Production;

/**
 * The app mode (Taphra's dev, stg or prod), read from the environment, never hard-coded:
 * SCOURJET_MODE, else APP_ENV, else the server variable IS_PRODUCTION (any true value is prod).
 * production/prod/live read as prod, staging/stg as stg, development/dev/local/test as dev;
 * nothing set is dev (the self-hosted default, as before). A value it does not know is treated as
 * prod (closed, not open) and StartupCheck refuses to serve with it, saying which value.
 *
 * Production and staging are both "production" here (isProduction): errors are logged and never
 * shown, the dev stand-in and its /dev/* pages are refused, only declared routes answer, the
 * session cookie is always Secure, and StartupCheck runs before any request is served.
 */
final class AppMode
{
    public const PROD = 'prod';
    public const STAGING = 'stg';
    public const DEV = 'dev';

    private const NAMES = [
        'prod' => self::PROD, 'production' => self::PROD, 'live' => self::PROD,
        'stg' => self::STAGING, 'staging' => self::STAGING,
        'dev' => self::DEV, 'development' => self::DEV, 'local' => self::DEV, 'test' => self::DEV, 'testing' => self::DEV,
    ];

    /**
     * The mode the environment names.
     * @param array<string,string>|null $env the environment (default getenv()) @param array<string,mixed>|null $server default $_SERVER
     */
    public static function fromEnvironment(?array $env = null, ?array $server = null): string
    {
        $raw = self::raw($env, $server);
        if ($raw === null) { return self::DEV; }
        return self::NAMES[strtolower(trim($raw))] ?? self::PROD;
    }

    /** The value the environment gave when it is not one this class knows, else null. */
    public static function unknownValue(?array $env = null, ?array $server = null): ?string
    {
        $raw = self::raw($env, $server);
        return $raw !== null && !isset(self::NAMES[strtolower(trim($raw))]) ? $raw : null;
    }

    /** The mode of this process: the one app/bootstrap.php set, else the environment's. */
    public static function current(): string
    {
        $m = $GLOBALS['APP_MODE'] ?? null;
        return is_string($m) && $m !== '' ? (self::NAMES[strtolower($m)] ?? self::PROD) : self::fromEnvironment();
    }

    /** True in prod and stg: the hardened behaviour applies. */
    public static function isProduction(): bool
    {
        return self::current() !== self::DEV;
    }

    /** @param array<string,string>|null $env @param array<string,mixed>|null $server */
    private static function raw(?array $env, ?array $server): ?string
    {
        $env ??= getenv() ?: [];
        foreach (['SCOURJET_MODE', 'APP_ENV'] as $k) {
            $v = $env[$k] ?? null;
            if (is_string($v) && trim($v) !== '') { return trim($v); }
        }
        $server ??= $_SERVER;
        if (!empty($server['IS_PRODUCTION'])) { return 'prod'; }
        return null;
    }
}
