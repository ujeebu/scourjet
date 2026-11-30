<?php
namespace Taphra;

/**
 * Reads the app's .env file into the environment at boot.
 *
 * taphra/bootstrap.php calls Env::load(ROOT_PATH . '/.env'). A variable that
 * the real environment already sets (server config, Docker, systemd, the
 * shell) is never overridden: .env only fills in what is missing. Values are
 * then readable with getenv(), $_ENV and $_SERVER, and with Env::get().
 *
 * Format, one variable per line:
 *
 *   # a comment
 *   APP_ENV=dev
 *   export MAIL_HOST=smtp.example.com
 *   APP_NAME="My app"          # double quotes: \n \t \" \\ escapes, may span lines
 *   GREETING='Hello $USER'     # single quotes: taken as written
 *   EMPTY=
 *
 * There is no ${VAR} interpolation. A quote that is never closed is an
 * error (it would swallow every later line): parse() throws and names the
 * line.
 */
final class Env
{
    /** Names Env::load() set, so a second load (worker boot) can refresh them. */
    private static array $fromFile = [];

    /**
     * Load a .env file. Missing or unreadable files are ignored.
     *
     * @return int  How many variables the file set.
     */
    public static function load(string $file): int
    {
        if (!is_file($file) || !is_readable($file)) {
            return 0;
        }
        $set = 0;
        foreach (self::parse((string) file_get_contents($file)) as $name => $value) {
            if (self::inRealEnvironment($name)) {
                continue;
            }
            self::$fromFile[$name] = true;
            $_ENV[$name]    = $value;
            $_SERVER[$name] = $value;
            putenv($name . '=' . $value);
            $set++;
        }
        return $set;
    }

    /** An environment variable (real or from .env), or $default when unset. */
    public static function get(string $name, ?string $default = null): ?string
    {
        $value = getenv($name);
        if ($value !== false) {
            return $value;
        }
        if (isset($_ENV[$name]) && is_scalar($_ENV[$name])) {
            return (string) $_ENV[$name];
        }
        if (isset($_SERVER[$name]) && is_scalar($_SERVER[$name])) {
            return (string) $_SERVER[$name];
        }
        return $default;
    }

    /**
     * Parse .env content into name => value. Lines that are not a valid
     * assignment are skipped.
     *
     * @return array<string, string>
     * @throws \RuntimeException  When a quoted value is never closed.
     */
    public static function parse(string $content): array
    {
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        $vars  = [];
        $lines = explode("\n", $content);
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = ltrim($lines[$i]);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (!preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/s', $line, $m)) {
                continue;
            }
            $name = $m[1];
            $rest = $m[2];

            if ($rest !== '' && ($rest[0] === '"' || $rest[0] === "'")) {
                $quote = $rest[0];
                $body  = substr($rest, 1);
                $start = $i + 1;
                // A quoted value may continue on the next lines.
                while (($end = self::closingQuote($body, $quote)) === null && $i + 1 < $count) {
                    $body .= "\n" . $lines[++$i];
                }
                if ($end === null) {
                    // Skipping it would also drop every line after it.
                    throw new \RuntimeException(
                        ".env line {$start}: the value of {$name} opens a {$quote} quote that is never closed. "
                        . "Close the quote (a value may span lines inside quotes) or remove it."
                    );
                }
                $value = substr($body, 0, $end);
                if ($quote === '"') {
                    $value = strtr($value, ['\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\"' => '"', '\\\\' => '\\']);
                }
                $vars[$name] = $value;
                continue;
            }

            // Unquoted: a " #" starts a comment; surrounding spaces are dropped.
            $value = preg_replace('/\s+#.*$/', '', $rest) ?? $rest;
            $vars[$name] = trim($value);
        }
        return $vars;
    }

    /** Offset of the closing quote in $body, or null when it is not there. */
    private static function closingQuote(string $body, string $quote): ?int
    {
        $len = strlen($body);
        for ($j = 0; $j < $len; $j++) {
            if ($quote === '"' && $body[$j] === '\\') {
                $j++;
                continue;
            }
            if ($body[$j] === $quote) {
                return $j;
            }
        }
        return null;
    }

    /** Set by the server or the process, not by an earlier Env::load(). */
    private static function inRealEnvironment(string $name): bool
    {
        if (isset(self::$fromFile[$name])) {
            return false;
        }
        return getenv($name) !== false || array_key_exists($name, $_ENV) || array_key_exists($name, $_SERVER);
    }
}
