<?php
namespace App\Lib\Account;

/**
 * A small JSON document on disk, read and changed under an exclusive lock, written by rename.
 * The account stores (workspaces, sessions, invites, the dev fake) are small, so a whole-file
 * rewrite per change is fine for the beta. Files are created 0600: they hold account data.
 */
final class JsonFile
{
    /**
     * @param bool $strict for money records (the key ledger, the spend guards): a file that exists but cannot be read
     *        or decoded throws instead of reading as empty (they fail closed), and a write checks its bytes and is
     *        flushed to disk (fsync) before the rename
     * @param ?bool $durable whether a write is flushed to disk (default: as $strict)
     */
    public function __construct(private readonly string $path, private readonly bool $strict = false, ?bool $durable = null)
    {
        $this->durable = $durable ?? $strict;
    }

    private readonly bool $durable;

    /** @return array<mixed> */
    public function read(): array
    {
        if (!is_file($this->path)) { return []; }
        $raw = file_get_contents($this->path);
        $d = is_string($raw) ? json_decode($raw, true) : null;
        if ($this->strict && !is_array($d)) {
            throw new \RuntimeException('Unreadable record ' . basename($this->path) . ': refusing to read it as empty');
        }
        return is_array($d) ? $d : [];
    }

    /**
     * A token that changes each time the file is written ('' while there is none): its time, size and inode, read past
     * the stat cache (a write replaces the file, so the inode moves even within one second). For a reader that keeps what
     * it read and reads again only once the file moved.
     */
    public function version(): string
    {
        clearstatcache(true, $this->path);
        $s = @stat($this->path);
        return $s === false ? '' : $s['mtime'] . ':' . $s['size'] . ':' . $s['ino'];
    }

    /**
     * Applies $change to the current content under the lock and saves what it returns.
     * @param callable(array): array $change
     * @return array<mixed> the saved content
     */
    public function update(callable $change): array
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {   // another process may make it at the same moment
            throw new \RuntimeException('Cannot make the directory of ' . basename($this->path));
        }
        $lock = fopen($this->path . '.lock', 'c');
        if ($lock === false) { throw new \RuntimeException('Cannot lock ' . basename($this->path)); }
        try {
            flock($lock, LOCK_EX);
            $next = $change($this->read());
            $tmp = $this->path . '.' . bin2hex(random_bytes(4)) . '.tmp';
            // Strict: a value JSON cannot encode throws here, before anything is written (never an empty record).
            $json = $this->strict ? json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : (string) json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if ($this->strict) {
                self::writeChecked($tmp, $json, $this->durable);
            } else {
                file_put_contents($tmp, $json);
            }
            chmod($tmp, 0600);
            if (!rename($tmp, $this->path) && $this->strict) {
                @unlink($tmp);
                throw new \RuntimeException('Could not replace ' . basename($this->path) . ': the record is left as it was');
            }
            // Durable: the rename itself is flushed too (the directory's entry), so a crash after it keeps the new record.
            if ($this->strict && $this->durable) { self::syncDirectory($dir); }
            return $next;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** All of $data in $file (flushed to disk when $durable); else the file is removed and it throws (the record is left as it was). */
    private static function writeChecked(string $file, string $data, bool $durable): void
    {
        $h = @fopen($file, 'xb');
        $ok = $h !== false;
        if ($ok) {
            $ok = @fwrite($h, $data) === strlen($data) && @fflush($h) && (!$durable || @fsync($h));
            @fclose($h);
        }
        if (!$ok) {
            @unlink($file);
            throw new \RuntimeException('Could not write ' . basename($file) . ' in full: the record is left as it was');
        }
    }

    /** Flushes a directory's entries to disk (its renames); a system that cannot open a directory leaves it to its own flush. */
    private static function syncDirectory(string $dir): void
    {
        $h = @fopen($dir, 'r');
        if ($h === false) { return; }
        @fsync($h);
        @fclose($h);
    }

    public function delete(): void
    {
        if (is_file($this->path)) { unlink($this->path); }
    }
}
