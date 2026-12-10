<?php
namespace App\Lib\Harvester\Repository;

use App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository;

/**
 * A search's rows folder (rows/{search}) copied for a copy of the search to read (an operator's check, an audit, a frozen
 * replay, the nightly backup): its files as they are, times kept, and its database (rows.db) copied by SQLite as of one
 * moment (VACUUM INTO), the rows still only in its -wal included, while a pass may write it. A copy of the file and its
 * -wal can be torn by a write between the two.
 *
 * Left out: SQLite's -wal, -shm and -journal beside the database (folded into the copy), a conversion's unfinished
 * rows.db.new (the files it is made from are copied), the files kept from before the search moved into its database
 * (.files/: the same rows again, never read), and the temp files the file store writes before renaming them (dot names
 * ending in .tmp, AtomicFile). A file that was there when listed and is gone when copied (a row deleted meanwhile) is
 * passed over; a folder that cannot be listed or a file that cannot be copied stops the copy (an exception): an
 * unreadable folder is not an empty one.
 *
 * A search that moves between its files and its database while it is copied (rows.db there when the copy began and gone
 * at its end, or the other way) is not in the copy whole: its rows left the files listed for the database not listed, or
 * the other way. Its copy is made again from the start, once, as the nightly backup writes its archive again; a search that
 * moves again meanwhile stops the copy (an exception).
 *
 * The folder's files are only read. What the database holds is never changed, but its files may be: it is opened as the
 * app's readers open it (read-write: a read-only open leaves a -wal and -shm behind, made by whoever ran the copy), so
 * SQLite's open makes the -wal and -shm when no other connection has them, and its close, as the last connection, folds
 * the -wal into rows.db and removes both. A -wal left by a process that stopped with the database open is so written into
 * rows.db by the copy: the same rows, the file's bytes and time changed (measured, SQLite 3.45.1).
 */
final class RowsCopy
{
    /**
     * The search's rows folder $from copied into $to (made when missing; what is there is replaced), made again once when the
     * search moved between its files and its database meanwhile (the class says why).
     *
     * @param ?\Closure $listed a test's seam: called with the try's number (1, 2) once the folder is listed, before its copy
     * @return int the files copied
     * @throws \RuntimeException the search moved again during the second copy, or a copy failed
     */
    public static function folder(string $from, string $to, ?\Closure $listed = null): int
    {
        if (!is_dir($from)) { return 0; }
        $db = $from . '/' . SqliteRowRepository::FILE;
        for ($try = 1; ; $try++) {
            $had = is_file($db);
            $copied = [];
            try {
                $n = self::once($from, $to, $copied, $try, $listed);
                $failed = null;
            } catch (\RuntimeException $e) {
                $failed = $e;
            }
            if (is_file($db) === $had) {
                if ($failed !== null) { throw $failed; }
                return $n;
            }
            if ($try === 2) {
                throw new \RuntimeException("The rows of {$from} moved between its files and its database during its copy, twice", 0, $failed);
            }
            foreach ($copied as $name) { self::remove($to . '/' . $name); }   // made again from the start
        }
    }

    /** One copy of the folder; $copied gets the names written in $to. @param list<string> $copied @return int the files copied */
    private static function once(string $from, string $to, array &$copied, int $try, ?\Closure $listed): int
    {
        self::dir($to);
        $names = self::names($from);
        if ($listed !== null) { $listed($try); }
        $n = 0;
        foreach ($names as $name) {
            if ($name === RowStoreConversion::ARCHIVE || self::sqliteOwn($name)) { continue; }
            $copied[] = $name;
            $n += match (true) {
                $name === SqliteRowRepository::FILE => self::database($from . '/' . $name, $to . '/' . $name),
                is_dir($from . '/' . $name) => self::tree($from . '/' . $name, $to . '/' . $name),
                default => self::file($from . '/' . $name, $to . '/' . $name),
            };
        }
        return $n;
    }

    /** A copied file or folder removed (a database with its -wal, -shm and -journal). */
    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $n) { self::remove($path . '/' . $n); }
            if (!@rmdir($path) && is_dir($path)) { throw new \RuntimeException('Could not remove ' . $path); }
            return;
        }
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if ((file_exists($path . $suffix) || is_link($path . $suffix)) && !@unlink($path . $suffix)) {
                throw new \RuntimeException('Could not remove ' . $path . $suffix);
            }
        }
    }

    /**
     * The database $from copied to $to by SQLite's VACUUM INTO, read in one transaction: whole as of one moment while another
     * process writes, in WAL mode as the store keeps it. The source is opened as the app's readers open it, never creating
     * it, and so may have its -wal folded into it on close (the class says when). Whatever is at $to (and a -wal, -shm or
     * -journal of it) is replaced.
     *
     * @return int 1 @throws \RuntimeException SQLite is not loaded, or the copy failed
     */
    public static function database(string $from, string $to): int
    {
        if (!SqliteRowRepository::available()) { throw new \RuntimeException('Could not copy ' . $from . ': SQLite (pdo_sqlite) is not loaded'); }
        if (!is_file($from)) { throw new \RuntimeException('Could not copy ' . $from . ': no such database'); }
        self::dir(dirname($to));
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (file_exists($to . $suffix) && !unlink($to . $suffix)) { throw new \RuntimeException('Could not replace ' . $to . $suffix); }
        }
        $pdo = $copy = null;
        try {
            $pdo = new \PDO('sqlite:' . $from, null, null,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READWRITE]);
            $pdo->exec('PRAGMA busy_timeout=5000');
            $pdo->prepare('VACUUM INTO ?')->execute([$to]);
            $pdo = null;   // closed now: the last connection to close removes the -wal and -shm
            // VACUUM INTO writes a rollback-journal database: put in WAL as the store keeps it, so the copy's first reader
            // changes nothing of it (closing leaves no -wal behind).
            $copy = new \PDO('sqlite:' . $to, null, null,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READWRITE]);
            $copy->exec('PRAGMA journal_mode=WAL');
            $copy = null;
        } catch (\PDOException $e) {
            throw new \RuntimeException('Could not copy ' . $from . ': ' . $e->getMessage(), 0, $e);
        } finally {
            $pdo = null;
            $copy = null;
        }
        return 1;
    }

    /** SQLite's own files beside a database, and a conversion's unfinished one: never copied as files. */
    private static function sqliteOwn(string $name): bool
    {
        return $name !== SqliteRowRepository::FILE
            && preg_match('/^' . preg_quote(SqliteRowRepository::FILE, '/') . '(\.new)?(-wal|-shm|-journal)?$/', $name) === 1;
    }

    /** Every file under $from copied into $to, folders included. @return int the files copied */
    private static function tree(string $from, string $to): int
    {
        self::dir($to);
        $n = 0;
        foreach (self::names($from) as $name) {
            $n += is_dir($from . '/' . $name) ? self::tree($from . '/' . $name, $to . '/' . $name) : self::file($from . '/' . $name, $to . '/' . $name);
        }
        return $n;
    }

    /** The names in the folder $from, but . and .. and the temp files of a write not finished (.*.tmp). @return list<string> */
    private static function names(string $from): array
    {
        $names = @scandir($from);
        if ($names === false) { throw new \RuntimeException('Could not list ' . $from); }
        return array_values(array_filter($names, static fn(string $n): bool =>
            $n !== '.' && $n !== '..' && !($n[0] === '.' && str_ends_with($n, '.tmp'))));
    }

    /** @return int 1, or 0 when the file went between the listing and the copy (a row deleted meanwhile) */
    private static function file(string $from, string $to): int
    {
        $mtime = @filemtime($from);
        if ($mtime === false) { return 0; }
        if (!@copy($from, $to)) {
            if (!file_exists($from)) { @unlink($to); return 0; }
            throw new \RuntimeException('Could not copy ' . $from);
        }
        @touch($to, $mtime);
        return 1;
    }

    private static function dir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) { throw new \RuntimeException('Could not make ' . $dir); }
    }
}
