<?php
namespace App\Lib\Production;

/**
 * Secrets and salts come from the process environment, or from one KEY=value file outside the
 * repository whose path is in SCOURJET_ENV_FILE (for a host where the service manager can't set
 * them). Never from committed config: the repository holds names only (.env.example).
 *
 * The file is refused when it lies inside the repository, or when anyone but its owner (and its
 * group, for reading) may read or change it: mode 600 or 640. Lines are KEY=value (an `export `
 * prefix and quotes around the value are allowed; # starts a comment). A variable the real
 * environment already sets is never replaced. A refusal names the rule broken, never a value; the
 * web entry point and the hosted scripts keep it in problem(), and production refuses to start on it.
 */
final class EnvFile
{
    public const VAR = 'SCOURJET_ENV_FILE';

    private static ?string $problem = null;

    /** Loads the file SCOURJET_ENV_FILE names, if any. @return int how many variables it set */
    public static function loadFromEnvironment(): int
    {
        self::$problem = null;
        $path = (string) getenv(self::VAR);
        if ($path === '') { return 0; }
        try {
            return self::load($path);
        } catch (\RuntimeException $e) {
            self::$problem = $e->getMessage();
            return 0;
        }
    }

    /** For a command-line script: loads the file, or says why not on stderr and exits 1. */
    public static function loadOrExit(string $script): void
    {
        self::loadFromEnvironment();
        if (self::$problem !== null) {
            fwrite(STDERR, $script . ': ' . self::$problem . "\n");
            exit(1);
        }
    }

    /** Why the last loadFromEnvironment() loaded nothing, or null. */
    public static function problem(): ?string { return self::$problem; }

    /** @return int how many variables it set @throws \RuntimeException when the file breaks a rule */
    public static function load(string $path, ?string $repoRoot = null): int
    {
        $real = realpath($path);
        if ($real === false || !is_file($real)) { throw new \RuntimeException(self::VAR . ' names a file that does not exist.'); }
        $root = realpath($repoRoot ?? dirname(__DIR__, 3));
        if ($root !== false && ($real === $root || str_starts_with($real, $root . '/'))) {
            throw new \RuntimeException(self::VAR . ' names a file inside the repository: keep it outside, where git never sees it.');
        }
        if ((fileperms($real) & 0o037) !== 0) {
            throw new \RuntimeException(self::VAR . ' names a file others may read or change: chmod 600 (or 640).');
        }
        $text = @file_get_contents($real);
        if ($text === false) { throw new \RuntimeException(self::VAR . ' names a file this process cannot read.'); }
        $set = 0;
        foreach (preg_split('/\R/', $text) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') { continue; }
            if (!preg_match('/^(?:export\s+)?([A-Z][A-Z0-9_]*)\s*=\s*(.*)$/', $line, $m)) {
                throw new \RuntimeException(self::VAR . ' file, line ' . ($n + 1) . ': not KEY=value.');
            }
            $value = $m[2];
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[strlen($value) - 1] === $value[0]) {
                $value = substr($value, 1, -1);
            }
            if (getenv($m[1]) !== false) { continue; }   // the real environment wins
            putenv($m[1] . '=' . $value);
            $_ENV[$m[1]] = $value;
            $set++;
        }
        return $set;
    }
}
