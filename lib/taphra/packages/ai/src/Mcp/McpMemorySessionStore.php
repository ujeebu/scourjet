<?php
namespace Taphra\Ai\Mcp;

/**
 * In-process session store. Sessions live as long as the PHP process, so
 * this suits tests and long-running servers, not PHP-FPM.
 *
 * At most $maxSessions sessions are live at a time, and a session that has
 * not been used for $idleSeconds is ended.
 */
class McpMemorySessionStore implements McpSessionStoreInterface
{
    public const DEFAULT_MAX_SESSIONS = 1000;
    public const DEFAULT_IDLE_SECONDS = 3600;

    /** @var array<string, array{data: array, seen: int}> */
    private array $sessions = [];

    /** @var callable():int */
    private $clock;

    /**
     * @param callable():int|null $clock  current time in seconds (tests); defaults to time()
     */
    public function __construct(
        private readonly int $maxSessions = self::DEFAULT_MAX_SESSIONS,
        private readonly int $idleSeconds = self::DEFAULT_IDLE_SECONDS,
        ?callable $clock = null
    ) {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /**
     * Remove expired sessions, then add a new one and return its id.
     *
     * @throws McpSessionLimitReached When $maxSessions sessions are live already
     */
    public function create(array $data): string
    {
        $this->prune();
        if ($this->maxSessions > 0 && count($this->sessions) >= $this->maxSessions) {
            throw new McpSessionLimitReached($this->maxSessions);
        }
        $id = McpSessionId::generate();
        $this->sessions[$id] = ['data' => $data, 'seen' => ($this->clock)()];
        return $id;
    }

    /**
     * The session data, or null when the id is malformed, unknown or expired. Reading a
     * session restarts its idle time.
     */
    public function get(string $id): ?array
    {
        if (!McpSessionId::isValid($id) || !isset($this->sessions[$id])) {
            return null;
        }
        if ($this->expired($this->sessions[$id]['seen'])) {
            unset($this->sessions[$id]);
            return null;
        }
        $this->sessions[$id]['seen'] = ($this->clock)();
        return $this->sessions[$id]['data'];
    }

    /**
     * Replace the data of an existing session and restart its idle time. An unknown id is ignored.
     */
    public function update(string $id, array $data): void
    {
        if (isset($this->sessions[$id])) {
            $this->sessions[$id] = ['data' => $data, 'seen' => ($this->clock)()];
        }
    }

    /**
     * End a session. False when it did not exist.
     */
    public function delete(string $id): bool
    {
        if (!isset($this->sessions[$id])) {
            return false;
        }
        unset($this->sessions[$id]);
        return true;
    }

    /** Number of live sessions (expired ones are removed first). */
    public function count(): int
    {
        $this->prune();
        return count($this->sessions);
    }

    /**
     * Drop every session idle for longer than $idleSeconds.
     */
    private function prune(): void
    {
        foreach ($this->sessions as $id => $s) {
            if ($this->expired($s['seen'])) {
                unset($this->sessions[$id]);
            }
        }
    }

    /**
     * Whether a session last used at $seen (Unix time) has been idle for longer than
     * $idleSeconds. Never true when $idleSeconds is 0.
     */
    private function expired(int $seen): bool
    {
        return $this->idleSeconds > 0 && $seen < ($this->clock)() - $this->idleSeconds;
    }
}
