<?php
namespace Taphra\Ai\Mcp;

/**
 * Storage for Streamable HTTP sessions (the Mcp-Session-Id header).
 *
 * Session ids are 64 lowercase hex characters made from random_bytes(), so
 * they are unguessable and contain only visible ASCII characters.
 *
 * Stores keep a bounded number of live sessions and end sessions that have
 * been idle for too long, so clients cannot fill memory or disk by opening
 * sessions without end.
 */
interface McpSessionStoreInterface
{
    /**
     * Create a session holding $data and return its new id.
     *
     * @throws McpSessionLimitReached when the store already holds its maximum
     *                                number of live sessions
     */
    public function create(array $data): string;

    /** Session data, or null when the id is unknown, malformed or expired. */
    public function get(string $id): ?array;

    /**
     * Replace the data of an existing session and count it as just used. An unknown id is
     * ignored: nothing is created.
     */
    public function update(string $id, array $data): void;

    /** End a session. Returns false when it did not exist. */
    public function delete(string $id): bool;
}
