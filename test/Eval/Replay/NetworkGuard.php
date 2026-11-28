<?php
namespace App\Test\Eval\Replay;

/**
 * The replay's hard no-network guard. bin/regression.php starts the replay's process with PHP's
 * network functions disabled and url fopen off (phpArgs()); install() then puts recording stand-ins
 * in their place: every connection attempt (a curl transfer, a socket, an http:// or ftp:// file
 * read) is refused with an exception and recorded (attempts()). The replay fails when any was
 * recorded, even one the engine caught and went on from.
 *
 * install() refuses to run in a process not started that way: the guard is not optional.
 */
final class NetworkGuard
{
    public const FUNCTIONS = ['curl_exec', 'curl_multi_exec', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'socket_connect', 'mail'];
    private const WRAPPERS = ['http', 'https', 'ftp', 'ftps'];

    /** @var list<array{0: string, 1: string}> [what, target] */
    private static array $attempts = [];
    private static bool $installed = false;

    /** The PHP options the replay's process starts with. @return list<string> */
    public static function phpArgs(): array
    {
        return ['-d', 'disable_functions=' . implode(',', self::FUNCTIONS), '-d', 'allow_url_fopen=0'];
    }

    public static function install(): void
    {
        if (self::$installed) { return; }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $missing = array_diff(self::FUNCTIONS, $disabled);
        if ($missing !== [] || filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            throw new \RuntimeException('the replay must run in a process started with ' . implode(' ', self::phpArgs())
                . ($missing !== [] ? ' (enabled: ' . implode(', ', $missing) . ')' : ' (allow_url_fopen is on)'));
        }
        foreach (self::FUNCTIONS as $f) {
            // Disabled functions are gone from the function table: a stand-in of the same name takes their place.
            eval('function ' . $f . '(...$a) { return \\' . self::class . '::refuse(' . var_export($f, true) . ', $a); }');
        }
        foreach (self::WRAPPERS as $w) {
            if (in_array($w, stream_get_wrappers(), true)) { stream_wrapper_unregister($w); }
            stream_wrapper_register($w, NetworkGuardStream::class);
        }
        self::$installed = true;
    }

    /** A stand-in was called: recorded, then refused. */
    public static function refuse(string $what, array $args): never
    {
        $target = $args[0] ?? '';
        if (is_object($target) || is_resource($target)) { $target = $what === 'curl_exec' && $target instanceof \CurlHandle ? (string) curl_getinfo($target, CURLINFO_EFFECTIVE_URL) : ''; }
        self::$attempts[] = [$what, is_scalar($target) ? (string) $target : ''];
        throw new \RuntimeException("a replay opens no connection: $what refused");
    }

    /** @return list<array{0: string, 1: string}> every attempt, in order */
    public static function attempts(): array
    {
        return self::$attempts;
    }

    /** @internal NetworkGuardStream's record of a url open. */
    public static function recordUrl(string $url): void
    {
        self::$attempts[] = [(string) parse_url($url, PHP_URL_SCHEME), $url];
    }
}

/** The stream wrapper in place of http, https, ftp and ftps: an open is recorded and fails. */
final class NetworkGuardStream
{
    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        NetworkGuard::recordUrl($path);
        return false;
    }

    public function url_stat(string $path, int $flags): array|false
    {
        NetworkGuard::recordUrl($path);
        return false;
    }
}
