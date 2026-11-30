<?php
namespace Taphra;

use Taphra\Cache\Cache;
use Taphra\Cache\CacheRules;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * Singleton that exposes every property of the current HTTP request.
 *
 * On construction the URL is parsed and stored.  All accessor methods are
 * static; the singleton is created lazily on first use.
 *
 * ## Input accessors
 *
 * - `input($key, $default)` — POST wins over GET (unified accessor)
 * - `fromGet($key, $default)` / `fromPost($key, $default)` — source-explicit
 * - `int()`, `bool()`, `str()`, `float()`, `array()` — typed accessors
 * - `only([...])` / `except([...])` — whitelisting / blacklisting
 *
 * No sanitization is applied at the input boundary. Escape at the point of
 * use in the correct context: `e()` for HTML, parameterized queries for SQL,
 * `json_encode()` for JSON output.
 *
 * ## What else is available
 *
 * - Request headers (`headers()`)
 * - Raw `$_GET` / `$_POST` arrays via `GET()` / `POST()`
 * - Browser properties: name, version, JS support, cookie support, mobile flag
 *   (requires the `browscap` directive to be set in `php.ini`)
 * - Request type: POST/GET, Ajax/regular
 * - Client IP address and OS
 * - Full URL breakdown (host, scheme, port, path, query string)
 * - Referer header
 *
 * ## Note on `browscap`
 *
 * `browserProperties()`, `clientOS()`, `browserJSEnabled()`,
 * `browserCookiesEnabled()`, `browserIdentity()`, and `isMobile()` all rely on
 * PHP's `get_browser()` function, which requires the `browscap` ini directive
 * to point to a valid `browscap.ini` file.  When `browscap` is not configured,
 * `get_browser()` returns false and all these methods return `false` silently
 * rather than throwing.
 */
class Request
{
    /** @var static|false  Singleton instance. */
    static protected $instance = false;

    /** @var array|false  Parsed URL components from parse_url(). */
    private $urlComponents = false;

    /** @var object|false  Result of get_browser(), or false when unavailable. */
    private $browserProperties = false;

    /** @var array|false  HTTP_ headers extracted from $_SERVER. */
    private $httpHeaders = false;

    /**
     * Parse the current request URL into components on construction.
     *
     * Non-standard ports (anything other than 80 and 443) are included in the
     * URL so that `urlComponents()` returns the correct host string.
     */
    protected function __construct()
    {
        $port = (int) static::server('SERVER_PORT', 80);
        $portSuffix = ($port === 80 || $port === 443) ? '' : ":$port";

        $this->urlComponents = parse_url(
            static::server('REQUEST_SCHEME', 'http') .
            '://' .
            static::server('SERVER_NAME', 'localhost') . $portSuffix .
            '/' . static::server('REQUEST_URI', '')
        );
    }

    /**
     * Create the singleton instance.
     * Called lazily by accessor methods that require the parsed URL.
     */
    static protected function createInstance(): void
    {
        self::$instance = new static();
    }

    // ── Unified input accessors ───────────────────────────────────────────────

    /**
     * Return a value from POST or GET (POST wins), or $default when absent.
     *
     * No sanitization is applied — escape at the point of use.
     *
     * @param  string $name
     * @param  mixed  $default
     * @return mixed
     */
    public static function input(string $name, mixed $default = null): mixed
    {
        if (isset($_POST[$name])) {
            return $_POST[$name];
        }
        if (isset($_GET[$name])) {
            return $_GET[$name];
        }
        return $default;
    }

    /**
     * Return a value from $_GET only, or $default when absent.
     *
     * @param  string $name
     * @param  mixed  $default
     * @return mixed
     */
    public static function fromGet(string $name, mixed $default = null): mixed
    {
        return isset($_GET[$name]) ? $_GET[$name] : $default;
    }

    /**
     * Return a value from $_POST only, or $default when absent.
     *
     * @param  string $name
     * @param  mixed  $default
     * @return mixed
     */
    public static function fromPost(string $name, mixed $default = null): mixed
    {
        return isset($_POST[$name]) ? $_POST[$name] : $default;
    }

    // ── Type-casting accessors ────────────────────────────────────────────────

    /**
     * Return input cast to int, or $default when absent.
     *
     * @param  string $name
     * @param  int    $default
     * @return int
     */
    public static function int(string $name, int $default = 0): int
    {
        $val = static::input($name);
        return $val !== null ? (int) $val : $default;
    }

    /**
     * Return input cast to float, or $default when absent.
     *
     * @param  string $name
     * @param  float  $default
     * @return float
     */
    public static function float(string $name, float $default = 0.0): float
    {
        $val = static::input($name);
        return $val !== null ? (float) $val : $default;
    }

    /**
     * Return input trimmed to string, or $default when absent.
     *
     * @param  string $name
     * @param  string $default
     * @return string
     */
    public static function str(string $name, string $default = ''): string
    {
        $val = static::input($name);
        return $val !== null ? trim((string) $val) : $default;
    }

    /**
     * Return input cast to bool, or $default when absent.
     *
     * Truthy string values: '1', 'true', 'on', 'yes' (case-insensitive).
     * Everything else (including '0', 'false', 'off', 'no', '') is false.
     *
     * @param  string $name
     * @param  bool   $default
     * @return bool
     */
    public static function bool(string $name, bool $default = false): bool
    {
        $val = static::input($name);
        if ($val === null) {
            return $default;
        }
        return filter_var($val, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Return input as array, or $default when absent or not an array.
     *
     * Useful for checkbox groups and multi-select fields.
     *
     * @param  string  $name
     * @param  array   $default
     * @return array
     */
    public static function array(string $name, array $default = []): array
    {
        $val = static::input($name);
        if ($val === null) {
            return $default;
        }
        return is_array($val) ? $val : [$val];
    }

    // ── Whitelisting / blacklisting ───────────────────────────────────────────

    /**
     * Return only the listed keys from input() (POST wins over GET per key).
     *
     * Missing keys are included with a null value so the result always has
     * exactly the requested shape, making it safe to pass directly to a
     * DataStore or Validator without mass-assignment risk.
     *
     * @param  string[] $keys
     * @return array<string, mixed>
     */
    public static function only(array $keys): array
    {
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = static::input($key);
        }
        return $result;
    }

    /**
     * Return all input() values except the listed keys.
     *
     * Merges GET and POST (POST wins on collision), then removes $keys.
     * Useful for stripping CSRF tokens, method overrides, etc.
     *
     * @param  string[] $keys
     * @return array<string, mixed>
     */
    public static function except(array $keys): array
    {
        $all    = array_merge($_GET, $_POST);
        $reject = array_flip($keys);
        return array_diff_key($all, $reject);
    }

    // ── Raw superglobal passthrough ───────────────────────────────────────────

    /**
     * Return a raw value from `$_GET`, or the entire array when $name is false.
     *
     * @param  string|false $name
     * @return mixed
     */
    public static function GET(string|false $name = false): mixed
    {
        return $name ? ($_GET[$name] ?? null) : $_GET;
    }

    /**
     * Return a raw value from `$_POST`, or the entire array when $name is false.
     *
     * @param  string|false $name
     * @return mixed
     */
    public static function POST(string|false $name = false): mixed
    {
        return $name ? ($_POST[$name] ?? null) : $_POST;
    }

    // ── Generic request info ──────────────────────────────────────────────────

    /**
     * Return the value of the HTTP Referer header, or an empty string if absent.
     *
     * @return string
     */
    public static function referer(): string
    {
        return isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '';
    }

    /**
     * Return all HTTP request headers as an associative array.
     *
     * Keys are normalised from `HTTP_ACCEPT_ENCODING` to `ACCEPT-ENCODING`
     * (the `HTTP_` prefix is stripped and underscores become hyphens).
     *
     * @return array<string, string>
     */
    public static function headers(): array
    {
        if (!self::$instance) {
            self::createInstance();
        }

        if (!self::$instance->httpHeaders) {
            self::$instance->httpHeaders = [];
            foreach ($_SERVER as $k => $v) {
                if (stripos($k, 'HTTP_') === 0) {
                    $k = str_replace(['HTTP_', '_'], ['', '-'], $k);
                    self::$instance->httpHeaders[$k] = $v;
                }
            }
        }

        return self::$instance->httpHeaders;
    }

    /**
     * Return the parsed URL components for the current request.
     *
     * The returned array contains the keys produced by `parse_url()`:
     * `scheme`, `host`, `port`, `path`, `query`, `fragment`.
     *
     * @return array<string, string>
     */
    public static function urlComponents(): array
    {
        if (!self::$instance) {
            self::createInstance();
        }
        return self::$instance->urlComponents ?: [];
    }

    /**
     * Return the raw request URI (path + query string), e.g. `/users?page=2`.
     *
     * @return string
     */
    public static function uri(): string
    {
        return (string) static::server('REQUEST_URI', '');
    }

    // ── Client properties ─────────────────────────────────────────────────────

    /**
     * The client's IP address.
     *
     * This is REMOTE_ADDR, the address the connection came from. Headers a
     * client can set (X-Forwarded-For, Client-IP) are only used when that
     * address is one of the proxies listed in app.trusted_proxies (IPs or CIDR
     * ranges, for example [127.0.0.1, 10.0.0.0/8]): the client is then the last
     * address in X-Forwarded-For that is not itself a trusted proxy.
     *
     * @return string  IPv4 or IPv6 address, or '0.0.0.0' as a fallback.
     */
    public static function clientIP(?array $server = null): string
    {
        if ($server !== null) {
            return self::clientIpFrom($server);
        }
        $remote = (string) static::server('REMOTE_ADDR', '0.0.0.0');
        $proxies = Config::get('app.trusted_proxies', []);
        $proxies = is_array($proxies) ? array_values(array_map('strval', $proxies)) : (is_string($proxies) && $proxies !== '' ? [$proxies] : []);
        if ($proxies === [] || !self::ipInRanges($remote, $proxies)) {
            return $remote;
        }

        $forwarded = (string) static::server('HTTP_X_FORWARDED_FOR', '');
        return self::fromForwardedHops($forwarded, $proxies, $remote);
    }

    /** clientIP() for a server-params array (a PSR-7 request's getServerParams()). */
    public static function clientIpFrom(array $server): string
    {
        $remote  = !empty($server['REMOTE_ADDR']) ? (string) $server['REMOTE_ADDR'] : '0.0.0.0';
        $proxies = Config::get('app.trusted_proxies', []);
        $proxies = is_array($proxies) ? array_values(array_map('strval', $proxies)) : (is_string($proxies) && $proxies !== '' ? [$proxies] : []);
        if ($proxies === [] || !self::ipInRanges($remote, $proxies)) {
            return $remote;
        }
        return self::fromForwardedHops((string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''), $proxies, $remote);
    }

    /** The right-most X-Forwarded-For address that is not a trusted proxy. */
    private static function fromForwardedHops(string $forwarded, array $proxies, string $remote): string
    {
        $hops      = array_values(array_filter(array_map('trim', explode(',', $forwarded)), static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false));
        for ($i = count($hops) - 1; $i >= 0; $i--) {
            if (!self::ipInRanges($hops[$i], $proxies)) {
                return $hops[$i];
            }
        }
        return $hops[0] ?? $remote;
    }

    /**
     * Whether $ip is one of $ranges (single addresses or CIDR ranges, IPv4 or IPv6).
     *
     * @param list<string> $ranges
     */
    public static function ipInRanges(string $ip, array $ranges): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        foreach ($ranges as $range) {
            [$net, $bits] = array_pad(explode('/', trim($range), 2), 2, null);
            $netPacked = @inet_pton((string) $net);
            if ($netPacked === false || strlen($netPacked) !== strlen($packed)) {
                continue;
            }
            $bits = $bits === null ? strlen($packed) * 8 : max(0, min(strlen($packed) * 8, (int) $bits));
            $bytes = intdiv($bits, 8);
            if (substr($packed, 0, $bytes) !== substr($netPacked, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($packed[$bytes]) & $mask) === (ord($netPacked[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a Content-Type header names JSON: application/json, or an
     * application/*+json type such as application/problem+json. Parameters
     * (charset) are ignored; a JSON name inside another type's parameters
     * ("text/plain; x=application/json") does not count.
     */
    public static function isJsonContentType(string $contentType): bool
    {
        $type = strtolower(trim(explode(';', $contentType, 2)[0]));
        return $type === 'application/json'
            || (str_starts_with($type, 'application/') && str_ends_with($type, '+json'));
    }

    /**
     * Forget the per-request state (the parsed URL and browser properties),
     * for long-running workers that serve many requests in one process.
     */
    public static function reset(): void
    {
        self::$instance = false;
    }

    /**
     * Return the client's operating system name as reported by `browscap`.
     *
     * Returns `false` when `browscap` is not configured.
     *
     * @return string|false
     */
    public static function clientOS()
    {
        $props = self::browserProperties();
        return isset($props->platform) ? $props->platform : false;
    }

    // ── Browser properties ────────────────────────────────────────────────────

    /**
     * Return the `get_browser()` result object for the current user agent.
     *
     * The result is cached for 24 hours via the Taphra cache layer to avoid
     * repeated `browscap.ini` lookups.
     *
     * Returns `false` (not an exception) when `browscap` is not configured in
     * php.ini or when called from the CLI (no `$_SERVER['argc']`).  All callers
     * that access properties on the return value handle `false` safely via the
     * `__get()` magic method, which returns `false` for any property access.
     *
     * @return object|false  Browser properties object, or false when unavailable.
     */
    public static function browserProperties()
    {
        if (!self::$instance) {
            self::createInstance();
        }

        // get_browser() warns (and the dev error page turns that into a 500)
        // when php.ini has no browscap file, which is the default; skip it then.
        if (!self::$instance->browserProperties && empty($_SERVER['argc']) && (string) ini_get('browscap') !== '') {
            $props = Cache::getInstance()->getCachedFunctionOutput(
                'get_browser',
                false,
                new CacheRules([], 86400)
            );
            self::$instance->browserProperties = $props;
        }

        // get_browser() returned false (browscap not configured).
        // Return the Request instance whose __get() returns false for any
        // property access so callers don't need to null-check.
        if (self::$instance->browserProperties === false) {
            return self::$instance;
        }

        return self::$instance->browserProperties;
    }

    /**
     * Return true when the browser reports JavaScript support.
     *
     * Returns false when browscap is not configured.
     *
     * @return bool|false
     */
    public static function browserJSEnabled()
    {
        $props = self::browserProperties();
        return isset($props->javascript) ? $props->javascript : false;
    }

    /**
     * Return true when the browser reports cookie support.
     *
     * Returns false when browscap is not configured.
     *
     * @return bool|false
     */
    public static function browserCookiesEnabled()
    {
        $props = self::browserProperties();
        return isset($props->cookies) ? $props->cookies : false;
    }

    /**
     * Return the browser name and version as a two-element array.
     *
     * Returns `[false, false]` when browscap is not configured.
     *
     * @return array{0: string|false, 1: string|false}
     */
    public static function browserIdentity(): array
    {
        $props = self::browserProperties();
        return [
            isset($props->browser)  ? $props->browser  : false,
            isset($props->version)  ? $props->version  : false,
        ];
    }

    // ── Request type ──────────────────────────────────────────────────────────

    /**
     * Return the raw `User-Agent` header string, or `'NOT SET'` if absent.
     *
     * @return string
     */
    public static function userAgent(): string
    {
        return (string) static::server('HTTP_USER_AGENT', 'NOT SET');
    }

    /**
     * Return true when the request was made via XMLHttpRequest (Ajax).
     *
     * Relies on the `X-Requested-With: XMLHttpRequest` header, which is set
     * automatically by jQuery and most Ajax libraries but is absent in fetch()
     * requests unless explicitly added.
     *
     * @return bool
     */
    public static function isAjax(): bool
    {
        return !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
    }

    /**
     * Return the HTTP method of the current request (GET, POST, PUT, PATCH, DELETE, HEAD, …).
     *
     * @return string  Always uppercase.
     */
    public static function requestMethod(): string
    {
        return strtoupper((string) static::server('REQUEST_METHOD', 'GET'));
    }

    /**
     * Return true when the browser reports being a mobile device.
     *
     * Returns false when browscap is not configured.
     *
     * @return bool
     */
    public static function isMobile(): bool
    {
        $props = self::browserProperties();
        return !empty($props->ismobiledevice);
    }

    // ── Internal helpers ──────────────────────────────────────────────────────

    /**
     * Magic property getter — returns false for any undefined property access.
     *
     * This is intentional: `browserProperties()` may return the Request
     * instance itself when `browscap` is not configured.  Returning false for
     * every property prevents fatal errors in callers like `clientOS()` that
     * dereference `$props->platform` without null-checking.
     *
     * @param  string $prop
     * @return false
     */
    public function __get(string $prop)
    {
        return false;
    }

    /**
     * Return a value from `$_SERVER`, or $default when the key is absent or empty.
     *
     * @param  string $key      The $_SERVER key to look up.
     * @param  mixed  $default  Returned when the key does not exist or is empty.
     * @return mixed
     */
    public static function server(string $key, mixed $default = null): mixed
    {
        if (empty($_SERVER[$key])) {
            return $default;
        }
        return $_SERVER[$key];
    }

    // ── Source-explicit typed accessors ───────────────────────────────────────

    /**
     * Return a typed bag bound to a specific input source.
     *
     * Usage:
     *   Request::from('get')->int('page', 1)
     *   Request::from('post')->str('name')
     *   Request::from('post')->bool('active', false)
     *   Request::from('post')->array('tags')
     *
     * @param  string $source  'get', 'post', or 'input' (POST wins over GET)
     * @return RequestBag
     */
    public static function from(string $source): RequestBag
    {
        switch (strtolower($source)) {
            case 'get':
                return new RequestBag($_GET);
            case 'post':
                return new RequestBag($_POST);
            case 'input':
                return new RequestBag(array_merge($_GET, $_POST));
            default:
                throw new \InvalidArgumentException(
                    "Request::from() source must be 'get', 'post', or 'input'; got '$source'"
                );
        }
    }
}
