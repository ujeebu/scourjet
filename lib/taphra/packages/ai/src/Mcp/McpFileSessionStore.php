<?php
namespace Taphra\Ai\Mcp;

/**
 * File based session store: one JSON file per session in a private
 * directory. Works with PHP-FPM and other shared-nothing setups.
 *
 * Ids are validated before any file access, so a client supplied id can
 * never point outside the directory. A session idle for longer than the TTL
 * is ended, expired session files are removed whenever a session is
 * created, and at most $maxSessions sessions are live at a time.
 */
class McpFileSessionStore implements McpSessionStoreInterface
{
    public const DEFAULT_TTL_SECONDS  = 3600;
    public const DEFAULT_MAX_SESSIONS = 1000;

    private string $dir;

    /**
     * Keep sessions as files in $directory.
     *
     * @param string $directory   Private directory for the session files, created on first use
     * @param int    $ttlSeconds  Idle time after which a session ends; 0 = never
     * @param int    $maxSessions Live sessions allowed at a time; 0 = no limit
     */
    public function __construct(
        string $directory,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        private readonly int $maxSessions = self::DEFAULT_MAX_SESSIONS
    ) {
        $this->dir = rtrim($directory, '/\\');
    }

    /**
     * Remove expired sessions, then write a new session file and return its id.
     *
     * @throws McpSessionLimitReached When $maxSessions sessions are live already
     * @throws McpError When the directory or the file cannot be written
     */
    public function create(array $data): string
    {
        $this->ensureDirectory();
        $live = $this->prune();
        if ($this->maxSessions > 0 && $live >= $this->maxSessions) {
            throw new McpSessionLimitReached($this->maxSessions);
        }
        $id = McpSessionId::generate();
        $this->write($id, $data);
        return $id;
    }

    /**
     * The session data, or null when the id is malformed, unknown or expired (the expired file
     * is removed). Reading a session touches its file, which restarts its idle time.
     */
    public function get(string $id): ?array
    {
        $file = $this->file($id);
        if ($file === null || !is_file($file)) {
            return null;
        }

        $mtime = @filemtime($file);
        if ($this->ttlSeconds > 0 && $mtime !== false && $mtime < time() - $this->ttlSeconds) {
            @unlink($file);
            return null;
        }

        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data)) {
            return null;
        }
        @touch($file);
        return $data;
    }

    /**
     * Rewrite the session file with $data. An id with no session file is ignored.
     *
     * @throws McpError When the file cannot be written
     */
    public function update(string $id, array $data): void
    {
        if ($this->file($id) !== null && is_file((string) $this->file($id))) {
            $this->write($id, $data);
        }
    }

    /**
     * Remove the session file. False when the id is malformed or has no file.
     */
    public function delete(string $id): bool
    {
        $file = $this->file($id);
        if ($file === null || !is_file($file)) {
            return false;
        }
        return @unlink($file);
    }

    /** Number of live sessions (expired ones are removed first). */
    public function count(): int
    {
        return is_dir($this->dir) ? $this->prune() : 0;
    }

    /** Remove expired session files; return how many live ones remain. */
    private function prune(): int
    {
        $live = 0;
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
            if (!McpSessionId::isValid(basename($file, '.json')) || is_link($file)) {
                continue;
            }
            $mtime = @filemtime($file);
            if ($this->ttlSeconds > 0 && $mtime !== false && $mtime < time() - $this->ttlSeconds) {
                @unlink($file);
                continue;
            }
            $live++;
        }
        return $live;
    }

    /**
     * The session file path for $id, or null when $id is not a valid session id, so a client
     * supplied id never reaches the filesystem unchecked.
     */
    private function file(string $id): ?string
    {
        return McpSessionId::isValid($id) ? $this->dir . DIRECTORY_SEPARATOR . $id . '.json' : null;
    }

    /**
     * Write $data atomically: to a temporary file (mode 0600) renamed over the session file.
     *
     * @throws McpError When the temporary file cannot be written
     */
    private function write(string $id, array $data): void
    {
        $file = (string) $this->file($id);
        $tmp  = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new McpError('Could not write the MCP session file in ' . $this->dir);
        }
        @chmod($tmp, 0600);
        rename($tmp, $file);
    }

    /**
     * Create the session directory (mode 0700) when it does not exist yet.
     *
     * @throws McpError When it cannot be created
     */
    private function ensureDirectory(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new McpError('Could not create the MCP session directory ' . $this->dir);
        }
    }
}
