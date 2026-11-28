<?php
namespace App\Lib\Local\Container;

use App\Lib\Local\PrivateFile;

/**
 * The container's environment, handed to PHP-FPM through a file. FPM runs with clear_env on, so its request workers see
 * none of the container's variables; each pool carries env[SCOURJET_ENV_FILE] naming this file instead, and the app loads
 * it (Production\EnvFile), as production's pool does. Written once at start, before FPM, atomically and mode 600 in a
 * 700 directory on the container's /run tmpfs.
 *
 * Only an allowlist is written: names starting SCOURJET_, UJEEBU_, ANTHROPIC_ or SJ_ (never the whole environment, which
 * can hold anything Docker or the person set). Each value is single-quoted, so EnvFile reads it back exactly (its quotes
 * are stripped, spaces and # kept). A value EnvFile cannot carry (a line break, a NUL) is left out and named, never shown.
 * This keeps the secrets out of FPM workers' environment; it does not keep them out of `docker inspect`.
 */
final class EnvBridge
{
    public const PREFIXES = ['SCOURJET_', 'UJEEBU_', 'ANTHROPIC_', 'SJ_'];

    /**
     * The file's text and the names left out. @param array<string, string> $env
     * @return array{text: string, names: list<string>, skipped: list<string>}
     */
    public static function render(array $env): array
    {
        ksort($env);
        $lines = ['# Written by the container at start (bin/scourjet-serve.php): the allowlisted environment for PHP-FPM.'];
        $names = [];
        $skipped = [];
        foreach ($env as $name => $value) {
            $name = (string) $name;
            if ($name === 'SCOURJET_ENV_FILE' || !self::allowed($name)) { continue; }
            $value = (string) $value;
            if (strpbrk($value, "\r\n\0") !== false) { $skipped[] = $name; continue; }
            $lines[] = $name . "='" . $value . "'";
            $names[] = $name;
        }
        return ['text' => implode("\n", $lines) . "\n", 'names' => $names, 'skipped' => $skipped];
    }

    public static function allowed(string $name): bool
    {
        if (preg_match('/^[A-Z][A-Z0-9_]*$/', $name) !== 1) { return false; }
        foreach (self::PREFIXES as $p) {
            if (str_starts_with($name, $p)) { return true; }
        }
        return false;
    }

    /**
     * Writes the file (600, its directory 700). @param array<string, string> $env
     * @return array{names: list<string>, skipped: list<string>} @throws \RuntimeException when it cannot be written
     */
    public static function write(string $path, array $env): array
    {
        $r = self::render($env);
        PrivateFile::write($path, $r['text']);
        return ['names' => $r['names'], 'skipped' => $r['skipped']];
    }
}
