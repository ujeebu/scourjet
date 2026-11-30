<?php
namespace Taphra\Ai\Mcp;

/**
 * Thrown by a session store when it already holds its maximum number of
 * live sessions. The HTTP transport answers 503.
 */
class McpSessionLimitReached extends McpError
{
    /**
     * The error for a store that already holds $max live sessions.
     *
     * @param int $max The store's session limit, shown in the message
     */
    public function __construct(int $max)
    {
        parent::__construct("Too many open MCP sessions (limit $max)", self::INTERNAL_ERROR);
    }
}
