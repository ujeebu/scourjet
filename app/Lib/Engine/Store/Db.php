<?php

declare(strict_types=1);

namespace App\Lib\Engine\Store;

use App\Lib\Production\AppMode;
use PDO;
use PDOException;

/**
 * The PostgreSQL 16 connection of the engine (one database server, no other kind).
 *
 * Where it is: host, port and user from the environment (SCOURJET_V2_DB_HOST, _PORT, _USER), else from the
 * git-ignored settings file (<storage>/settings/v2-db.env, KEY=value lines, mode 600), else db.json's defaults.
 * The password (SCOURJET_V2_DB_PASSWORD) comes from the environment or that file only, and is never in a
 * message. The database name is SCOURJET_V2_DB, else the one of the app's mode (db.json).
 */
final class Db
{
    /** The variables a connection is read from, by setting. */
    public const ENV = ['host' => 'SCOURJET_V2_DB_HOST', 'port' => 'SCOURJET_V2_DB_PORT', 'user' => 'SCOURJET_V2_DB_USER', 'password' => 'SCOURJET_V2_DB_PASSWORD'];

    /** The settings file, under the storage (SCOURJET_STORAGE, then the checkout's storage/scourjet). */
    public const SETTINGS_FILE = 'settings/v2-db.env';

    /** Every database is created UTF-8 with byte-order (C) collation: keys compare exactly, as normalised. */
    private const CREATE = " ENCODING 'UTF8' LC_COLLATE 'C' LC_CTYPE 'C' TEMPLATE template0";

    /** SQLSTATE of CREATE DATABASE on a name that exists (a concurrent ensure won). */
    private const DUPLICATE_DATABASE = '42P04';

    /** db.json, read once. Reads no environment and opens no connection (PersonGuard depends on that). @return array<string, mixed> */
    public static function config(): array
    {
        static $cfg = null;
        return $cfg ??= json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Config/engine/db.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** The database every server has, connected to for creating, finding and dropping the engine's. */
    public static function maintenance(): string
    {
        return (string) (self::config()['maintenance_database'] ?? 'postgres');
    }

    /**
     * @param array<string, mixed>|null $env the environment to read; null is the process's own and the settings file
     */
    public static function connect(?string $database = null, ?array $env = null): PDO
    {
        return self::open($database ?? self::databaseName($env), self::settings($env));
    }

    /** SCOURJET_V2_DB if set, else the production database in production, else the dev one. */
    public static function databaseName(?array $env = null): string
    {
        $name = self::envName($env) ?? (string) self::config()['database'][AppMode::fromEnvironment($env) === AppMode::PROD ? 'prod' : 'dev'];
        self::assertName($name);
        return $name;
    }

    private static function envName(?array $env): ?string
    {
        $v = $env !== null ? ($env['SCOURJET_V2_DB'] ?? false) : getenv('SCOURJET_V2_DB');
        return is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * Where the server is and who logs in. Each of host, port and user: the environment, else the settings file,
     * else db.json; the password: the environment, else the settings file, else none.
     *
     * @param array<string, mixed>|null $env an environment to read instead of the process's; then no settings file is read
     * @return array{host: string, port: int, user: string, password: string, file: string|null}
     * @throws \RuntimeException when the settings file breaks a rule, \InvalidArgumentException for a malformed value
     */
    public static function settings(?array $env = null): array
    {
        $cfg = self::config();
        $file = $env === null ? self::settingsFile() : null;
        $fromFile = $file === null ? [] : self::readSettings($file);
        $pick = static function (string $key) use ($env, $fromFile): ?string {
            $v = $env !== null ? ($env[self::ENV[$key]] ?? false) : getenv(self::ENV[$key]);
            if (is_string($v) && $v !== '') {
                return $v;
            }
            return $fromFile[self::ENV[$key]] ?? null;
        };
        $host = $pick('host') ?? (string) ($cfg['host'] ?? '127.0.0.1');
        $port = $pick('port') ?? (string) ($cfg['port'] ?? 5432);
        $user = $pick('user') ?? (string) ($cfg['user'] ?? '');
        // a host name or address, or the directory of a unix socket; nothing that could end the DSN's field
        if (preg_match('#^(?:[A-Za-z0-9.:-]+|/[A-Za-z0-9._/-]+)$#', $host) !== 1) {
            throw new \InvalidArgumentException('not a database host: ' . $host);
        }
        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            throw new \InvalidArgumentException('not a database port: ' . $port);
        }
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $user) !== 1) {
            throw new \InvalidArgumentException('not a database user: ' . $user);
        }
        return ['host' => $host, 'port' => (int) $port, 'user' => $user, 'password' => (string) ($pick('password') ?? ''), 'file' => $file];
    }

    /**
     * Whether this process is given a database: one of the connection's variables in the environment (ENV), or a settings
     * file. Without either only db.json's defaults are left, which no server is set up for (production today): the engine
     * keeps its file stores and never tries to connect.
     *
     * @param array<string, mixed>|null $env an environment to read instead of the process's; then no settings file is looked for
     */
    public static function configured(?array $env = null): bool
    {
        foreach (self::ENV as $var) {
            $v = $env !== null ? ($env[$var] ?? false) : getenv($var);
            if (is_string($v) && $v !== '') { return true; }
        }
        return $env === null && self::settingsFile() !== null;
    }

    /** The settings file in use: under SCOURJET_STORAGE if one is there, else under the checkout's storage/scourjet; null when neither has one. */
    public static function settingsFile(): ?string
    {
        $storage = getenv('SCOURJET_STORAGE');
        foreach ([is_string($storage) && $storage !== '' ? $storage : null, dirname(__DIR__, 4) . '/storage/scourjet'] as $dir) {
            if ($dir !== null && is_file(rtrim($dir, '/') . '/' . self::SETTINGS_FILE)) {
                return rtrim($dir, '/') . '/' . self::SETTINGS_FILE;
            }
        }
        return null;
    }

    /**
     * The connection keys of a settings file (the four of ENV; other keys are left alone). Lines are KEY=value,
     * # starts a comment, quotes around a value are allowed. Refused when others may read or change it.
     *
     * @return array<string, string>
     * @throws \RuntimeException naming the rule broken, never a value
     */
    public static function readSettings(string $file): array
    {
        if ((fileperms($file) & 0o037) !== 0) {
            throw new \RuntimeException('the database settings file ' . $file . ' may be read or changed by others: chmod 600');
        }
        $text = @file_get_contents($file);
        if ($text === false) {
            throw new \RuntimeException('the database settings file ' . $file . ' cannot be read');
        }
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (preg_match('/^(?:export\s+)?([A-Z][A-Z0-9_]*)\s*=\s*(.*)$/', $line, $m) !== 1) {
                throw new \RuntimeException('the database settings file ' . $file . ', line ' . ($n + 1) . ': not KEY=value');
            }
            $v = $m[2];
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[strlen($v) - 1] === $v[0]) {
                $v = substr($v, 1, -1);
            }
            if (in_array($m[1], self::ENV, true) && $v !== '') {
                $out[$m[1]] = $v;
            }
        }
        return $out;
    }

    /** One plain line saying why the database can't be reached, or null when it can. Never holds the password. */
    public static function problem(?array $env = null): ?string
    {
        if (!extension_loaded('pdo_pgsql')) {
            return 'PHP has no PostgreSQL driver (pdo_pgsql): install php8.4-pgsql';
        }
        try {
            $s = self::settings($env);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return 'the database settings are refused: ' . $e->getMessage();
        }
        try {
            self::open(self::maintenance(), $s);
            return null;
        } catch (PDOException $e) {
            $why = trim((string) preg_replace('/\s+/', ' ', preg_replace('/^SQLSTATE\[[^\]]*\]\s*(\[\d+\])?\s*/', '', $e->getMessage())));
            if ($s['password'] !== '') {
                $why = str_replace($s['password'], '[password]', $why);
            }
            $hint = $s['file'] === null && $s['password'] === '' && $env === null
                ? ' (no settings: bin/v2-db-dev.sh start writes storage/scourjet/' . self::SETTINGS_FILE . ')'
                : '';
            return 'the database is unreachable at ' . $s['host'] . ':' . $s['port'] . ' as ' . $s['user'] . ': ' . mb_substr($why, 0, 160) . $hint;
        }
    }

    /** Whether the database $name exists on the server. */
    public static function exists(string $name): bool
    {
        self::assertName($name);
        $st = self::connect(self::maintenance())->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $st->execute([$name]);
        return $st->fetchColumn() !== false;
    }

    /**
     * The engine database $name, created when missing (UTF-8, C collation), connected. Only a name starting with
     * db.json's name_prefix (scourjet_) and made of [a-z0-9_] is accepted, so a CLI never creates or opens another
     * database by a mistyped SCOURJET_V2_DB. A database that exists is only connected to: creating one needs the
     * CREATEDB right, which a production role need not have.
     *
     * @throws \InvalidArgumentException for any other name
     */
    public static function ensure(string $name): PDO
    {
        $prefix = (string) (self::config()['name_prefix'] ?? '');
        if ($prefix === '' || !str_starts_with($name, $prefix)) {
            throw new \InvalidArgumentException('the engine database name must start with ' . ($prefix === '' ? 'the name_prefix of db.json' : $prefix) . ': ' . $name);
        }
        self::assertName($name);
        if (!self::exists($name)) {
            try {
                self::connect(self::maintenance())->exec('CREATE DATABASE ' . self::ident($name) . self::CREATE);
            } catch (PDOException $e) {
                if ((string) ($e->errorInfo[0] ?? $e->getCode()) !== self::DUPLICATE_DATABASE) {
                    throw $e;
                }
            }
        }
        return self::connect($name);
    }

    /** @return array{0: PDO, 1: string} a fresh database named test_prefix + 8 hex, connected */
    public static function throwaway(): array
    {
        $name = self::testPrefix() . bin2hex(random_bytes(4));
        self::assertName($name);
        self::connect(self::maintenance())->exec('CREATE DATABASE ' . self::ident($name) . self::CREATE);
        try {
            return [self::connect($name), $name];
        } catch (\Throwable $e) {
            // created but not reachable: not left behind
            self::drop($name);
            throw $e;
        }
    }

    /** Drops a test database, ending any session still on it (a test's leftover connection). */
    public static function drop(string $name): void
    {
        if (!str_starts_with($name, self::testPrefix())) {
            throw new \InvalidArgumentException('only databases starting with ' . self::testPrefix() . ' can be dropped');
        }
        self::assertName($name);
        self::connect(self::maintenance())->exec('DROP DATABASE IF EXISTS ' . self::ident($name) . ' WITH (FORCE)');
    }

    private static function testPrefix(): string
    {
        return (string) self::config()['test_prefix'];
    }

    private static function assertName(string $name): void
    {
        if (preg_match('/^[a-z0-9_]{1,63}$/', $name) !== 1) {
            throw new \InvalidArgumentException('not a database name: ' . $name);
        }
    }

    /** A checked name, quoted as an identifier. */
    private static function ident(string $name): string
    {
        self::assertName($name);
        return '"' . $name . '"';
    }

    /** @param array{host: string, port: int, user: string, password: string} $s */
    private static function open(string $database, array $s): PDO
    {
        self::assertName($database);
        return new PDO(
            'pgsql:host=' . $s['host'] . ';port=' . $s['port'] . ';dbname=' . $database . ';connect_timeout=5;client_encoding=UTF8;application_name=scourjet',
            $s['user'],
            $s['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
    }
}
