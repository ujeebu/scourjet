<?php
namespace Taphra\Ai\Mcp;

/**
 * Generates and validates Mcp-Session-Id values.
 */
final class McpSessionId
{
    /**
     * A new session id: 64 lowercase hex characters from 32 random bytes.
     */
    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Whether $id has the form generate() produces. Stores check this before using an id.
     */
    public static function isValid(string $id): bool
    {
        return preg_match('/^[0-9a-f]{64}$/D', $id) === 1;
    }
}
