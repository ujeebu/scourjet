<?php
namespace Taphra\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 middleware that writes one JSON line per request to a log file.
 *
 * Powers `php taphra debug:request` and `debug:request --watch`.
 *
 * Enable in app.yml:
 *   logging:
 *     log_requests: true
 *
 * Or wire explicitly in the pipeline:
 *   $pipeline->pipe(new \Taphra\Http\RequestLogMiddleware());
 *
 * Each entry:
 *   { time, method, uri, status, duration_ms, headers, body, queries[] }
 *
 * Includes SQL queries captured by QueryLog (active automatically in dev mode).
 * The body is truncated at 2 KB (on a UTF-8 character boundary) to keep the
 * log from bloating on large uploads; bytes that are not valid UTF-8 are
 * written as U+FFFD, so an entry is never lost.
 *
 * Credentials are never written: the value of a header, query parameter or
 * body field (JSON or form) whose name looks sensitive (isSensitiveName():
 * Cookie, Authorization, a session id, a name with token, secret, password,
 * csrf in it, or the word key, pass, pw, otp, code, jwt, pin, sid or auth)
 * is logged as [redacted]. A body that is neither JSON nor form data (or
 * JSON that does not parse) is redacted whole, and a long token-like path
 * segment (/reset/<token>) is redacted.
 */
class RequestLogMiddleware implements MiddlewareInterface
{
    /** What a sensitive value is logged as. */
    public const REDACTED = '[redacted]';

    private string $logFile;

    /** $logFile defaults to app/tmp/Log/requests.log (see defaultLogFile()). */
    public function __construct(?string $logFile = null)
    {
        $this->logFile = $logFile ?? self::defaultLogFile();
    }

    /**
     * Run the request, then append its log line (status and duration in ms).
     * The response is returned unchanged.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $start    = microtime(true);
        $response = $handler->handle($request);
        $duration = round((microtime(true) - $start) * 1000, 2);

        $this->write($request, $response->getStatusCode(), $duration);

        return $response;
    }

    // ── Static convenience ────────────────────────────────────────────────────

    /**
     * Write an entry outside the middleware pipeline (e.g. from legacy FrontController).
     */
    public static function writeEntry(
        string $method,
        string $uri,
        int    $status,
        float  $durationMs,
        array  $headers = [],
        string $body    = ''
    ): void {
        $logFile = self::defaultLogFile();
        $dir     = dirname($logFile);
        if (!is_dir($dir)) {
            return;
        }

        $entry = self::buildEntry($method, $uri, $status, $durationMs, $headers, $body);
        file_put_contents($logFile, json_encode($entry, JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
    }

    // ── Internals ─────────────────────────────────────────────────────────────

    /** Append one redacted JSON line for the request; nothing is written when the log folder does not exist. */
    private function write(ServerRequestInterface $request, int $status, float $durationMs): void
    {
        $dir = dirname($this->logFile);
        if (!is_dir($dir)) {
            return;
        }

        $headers = array_map(fn($v) => implode(', ', $v), $request->getHeaders());
        $body    = (string) $request->getBody();
        $entry   = self::buildEntry(
            $request->getMethod(),
            $request->getUri()->getPath(),
            $status,
            $durationMs,
            $headers,
            $body
        );

        file_put_contents($this->logFile, json_encode($entry, JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * The log entry: URI, headers and body redacted, the body cut at 2 KB
     * without splitting a UTF-8 character, and every query QueryLog captured
     * so far with its duration.
     *
     * @param  array<string, mixed> $headers name => value
     * @return array<string, mixed>
     */
    private static function buildEntry(
        string $method,
        string $uri,
        int    $status,
        float  $durationMs,
        array  $headers,
        string $body
    ): array {
        $queries = [];
        if (class_exists(\Taphra\QueryLog::class)) {
            foreach (\Taphra\QueryLog::all() as $q) {
                $queries[] = sprintf('%s  (%s ms)', $q['sql'], $q['duration_ms']);
            }
        }

        $body = self::redactBody($body);

        return [
            'time'        => date('Y-m-d H:i:s'),
            'method'      => $method,
            'uri'         => self::redactUri($uri),
            'status'      => $status,
            'duration_ms' => $durationMs,
            'headers'     => self::redactHeaders($headers),
            'body'        => strlen($body) > 2048 ? mb_strcut($body, 0, 2048, 'UTF-8') . '…[truncated]' : $body,
            'queries'     => $queries,
        ];
    }

    // ── Redaction ─────────────────────────────────────────────────────────────

    /** Name parts that mark a credential wherever they appear (newPassword, X-CSRF-Token, Mcp-Session-Id). */
    private const SENSITIVE_PARTS = [
        'token', 'secret', 'passw', 'passphrase', 'passcode', 'pwd', 'csrf', 'xsrf', 'cookie',
        'authorization', 'apikey', 'session', 'sessid', 'credential', 'signature',
    ];

    /** Short words that mark a credential as a whole word of the name only (pin, not shipping). */
    private const SENSITIVE_WORDS = ['key', 'pass', 'pw', 'otp', 'totp', 'mfa', 'code', 'jwt', 'pin', 'sid', 'auth', 'sig', 'hmac'];

    /**
     * Whether a header, parameter or field name may carry a credential:
     * Cookie, Set-Cookie, (Proxy-)Authorization, a session id, a name
     * containing token, secret, password, passwd, passphrase, passcode, pwd,
     * csrf, xsrf, credential or signature, or one of the words key, pass, pw,
     * otp, totp, mfa, code, jwt, pin, sid, auth, sig or hmac (X-Api-Key,
     * api_key, reset_code, userPin; not keyword or shipping). Works on header
     * names as sent and on $_SERVER keys (HTTP_COOKIE).
     */
    public static function isSensitiveName(string $name): bool
    {
        // Words of the name: split on anything but letters and digits, and
        // between a lower-case letter and an upper-case one (newPassword).
        $words  = preg_split('/[^a-z0-9]+/', strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $joined = implode('', $words);
        foreach (self::SENSITIVE_PARTS as $part) {
            if (str_contains($joined, $part)) {
                return true;
            }
        }
        return array_intersect($words, self::SENSITIVE_WORDS) !== [];
    }

    /**
     * Whether a path segment looks like a token rather than a name or an id:
     * 16 characters or more of letters, digits and . _ ~ + = -, with a piece
     * (between those signs) that mixes letters and digits. A reset token, a
     * JWT or an API key is; a slug (2026-11-29-release-notes) or a number is
     * not.
     */
    public static function looksLikeToken(string $segment): bool
    {
        if (strlen($segment) < 16 || !preg_match('/^[A-Za-z0-9._~+=-]+$/', $segment)) {
            return false;
        }
        foreach (preg_split('/[._~+=-]+/', $segment, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            if (preg_match('/[A-Za-z]/', $piece) && preg_match('/[0-9]/', $piece)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param  array<string, mixed> $headers name => value
     * @return array<string, mixed>
     */
    public static function redactHeaders(array $headers): array
    {
        foreach ($headers as $name => $value) {
            if (self::isSensitiveName((string) $name)) {
                $headers[$name] = self::REDACTED;
            }
        }
        return $headers;
    }

    /**
     * The URI with token-like path segments (looksLikeToken()) and the values
     * of sensitive query parameters redacted.
     */
    public static function redactUri(string $uri): string
    {
        $q = strpos($uri, '?');
        if ($q === false) {
            return self::redactPath($uri);
        }
        $fragment = '';
        $hash     = strpos($uri, '#', $q);
        if ($hash !== false) {
            $fragment = substr($uri, $hash);
            $uri      = substr($uri, 0, $hash);
        }
        return self::redactPath(substr($uri, 0, $q)) . '?' . self::redactPairs(substr($uri, $q + 1)) . $fragment;
    }

    /** The path with each token-like segment (looksLikeToken(), checked URL-decoded) replaced by REDACTED. */
    private static function redactPath(string $path): string
    {
        $segments = explode('/', $path);
        foreach ($segments as $i => $segment) {
            if (self::looksLikeToken(rawurldecode($segment))) {
                $segments[$i] = self::REDACTED;
            }
        }
        return implode('/', $segments);
    }

    /**
     * A JSON body with the values of sensitive fields (at any depth)
     * redacted, or a form-encoded body with those pairs redacted. A JSON
     * body with nothing to redact is returned as is. Any other body (JSON
     * that does not parse, text, XML) cannot be checked field by field and is
     * redacted whole.
     */
    public static function redactBody(string $body): string
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return $body;
        }
        if ($trimmed[0] === '{' || $trimmed[0] === '[') {
            $data = json_decode($body, true);
            if (is_array($data)) {
                $changed  = false;
                $redacted = self::redactArray($data, $changed);
                return $changed
                    ? (string) json_encode($redacted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
                    : $body;
            }
        }
        // name=value&name=value with no whitespace: a form-encoded body.
        if (preg_match('/^[^\s=&]+=[^\s]*$/', $body) === 1) {
            return self::redactPairs($body);
        }
        return self::REDACTED . ' (' . strlen($body) . ' bytes, not JSON or form data)';
    }

    /**
     * @param  array<mixed> $data
     * @return array<mixed>
     */
    private static function redactArray(array $data, bool &$changed): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveName($key) && $value !== null && $value !== '') {
                $data[$key] = self::REDACTED;
                $changed    = true;
            } elseif (is_array($value)) {
                $data[$key] = self::redactArray($value, $changed);
            }
        }
        return $data;
    }

    /** name=value pairs joined by & with the values of sensitive names redacted. */
    private static function redactPairs(string $pairs): string
    {
        $parts = explode('&', $pairs);
        foreach ($parts as $i => $pair) {
            $eq = strpos($pair, '=');
            if ($eq !== false && $eq < strlen($pair) - 1 && self::isSensitiveName(urldecode(substr($pair, 0, $eq)))) {
                $parts[$i] = substr($pair, 0, $eq + 1) . self::REDACTED;
            }
        }
        return implode('&', $parts);
    }

    /** APP_TMP_PATH/Log/requests.log, or tphr_requests.log in the system temp folder outside an app. */
    private static function defaultLogFile(): string
    {
        if (defined('APP_TMP_PATH')) {
            return APP_TMP_PATH . DIRECTORY_SEPARATOR . 'Log' . DIRECTORY_SEPARATOR . 'requests.log';
        }
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tphr_requests.log';
    }
}
