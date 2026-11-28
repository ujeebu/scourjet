<?php
namespace App\Lib\Production;

/**
 * Where an error a visitor must not see goes instead: PHP's error log (php-fpm's log in the
 * container, the server's stderr under php -S), one line per error, each starting "SJ error".
 * An exception's line holds its class, message, file and line, then its trace on the next lines.
 * Nothing here is ever sent to the browser.
 *
 * No line ever holds a credential (spec 3.4): every line is redacted, always for anything shaped
 * like one (a bearer token, an API key, an access token), and while an API request runs also for
 * the exact values of its Authorization, PAYMENT-SIGNATURE and X-Claim-Secret headers (secrets(),
 * set by ApiGate). The API request's id starts its lines (forRequest()), so staff find what a
 * person quotes.
 */
final class ErrorLog
{
    /** @var (callable(string):void)|null test seam */
    private static $sink = null;

    /** @var list<string> the current request's secret header values */
    private static array $secrets = [];

    private static ?string $request = null;

    public static function line(string $text): void
    {
        self::write('SJ error: ' . self::prefix() . str_replace(["\r", "\n"], ' ', $text));
    }

    public static function exception(\Throwable $e, string $where = ''): void
    {
        self::write('SJ error: ' . self::prefix() . ($where !== '' ? $where . ': ' : '') . $e::class . ': ' . str_replace(["\r", "\n"], ' ', $e->getMessage())
            . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
    }

    /**
     * $text with every credential in it replaced by [redacted]: the current request's secret values, a bearer
     * token, an API key (its prefix kept) and an access token.
     */
    public static function redact(string $text): string
    {
        foreach (self::$secrets as $v) { $text = str_replace($v, '[redacted]', $text); }
        $text = (string) preg_replace('/\b(Bearer)\s+(?!\[redacted\])\S+/i', '$1 [redacted]', $text);
        $text = (string) preg_replace('/\b(sj_(?:live|test)_)[A-Za-z0-9]+/', '$1[redacted]', $text);
        return (string) preg_replace('/\b(sjx_)[A-Za-z0-9_\-]+/', '$1[redacted]', $text);
    }

    /**
     * The values to redact while the current request runs (ApiGate: the Authorization, PAYMENT-SIGNATURE and
     * X-Claim-Secret headers); [] when it ends. Values under 8 characters are not secrets worth a match.
     * @param array<array-key, string> $values
     */
    public static function secrets(array $values): void
    {
        $keep = [];
        foreach ($values as $v) {
            $v = trim((string) $v);
            if (strlen($v) >= 8) { $keep[] = $v; }
            if (preg_match('/^\S+\s+(\S{8,})$/', $v, $m)) { $keep[] = $m[1]; }   // "Bearer <token>": the token alone too
        }
        usort($keep, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));   // the longest first
        self::$secrets = array_values(array_unique($keep));
    }

    /** The API request whose id starts each line from now (null: none). */
    public static function forRequest(?string $requestId): void { self::$request = $requestId; }

    /** Test seam: collect the lines instead of logging them (null: back to the error log). @param (callable(string):void)|null $sink */
    public static function sendTo(?callable $sink): void { self::$sink = $sink; }

    private static function prefix(): string
    {
        return self::$request !== null ? '[' . self::$request . '] ' : '';
    }

    private static function write(string $text): void
    {
        $text = self::redact(str_replace("\0", '', $text));   // a NUL (an anonymous class's name) would cut the line short
        self::$sink !== null ? (self::$sink)($text) : error_log($text);
    }
}
