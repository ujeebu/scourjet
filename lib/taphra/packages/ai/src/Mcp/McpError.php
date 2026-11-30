<?php
namespace Taphra\Ai\Mcp;

use Taphra\Ai\AiException;

/**
 * A JSON-RPC error raised while handling an MCP request.
 *
 * Carries the JSON-RPC error code (and optional data) so transports can
 * turn it into a spec-compliant error response.
 */
class McpError extends AiException
{
    public const PARSE_ERROR        = -32700;
    public const INVALID_REQUEST    = -32600;
    public const METHOD_NOT_FOUND   = -32601;
    public const INVALID_PARAMS     = -32602;
    public const INTERNAL_ERROR     = -32603;
    public const RESOURCE_NOT_FOUND = -32002;

    /**
     * An error with this message and JSON-RPC code (internal error by default).
     *
     * @param int   $rpcCode JSON-RPC error code, also used as the exception code
     * @param mixed $data    Extra error data sent to the client (omitted when null)
     */
    public function __construct(
        string $message,
        private readonly int $rpcCode = self::INTERNAL_ERROR,
        private readonly mixed $data = null
    ) {
        parent::__construct($message, $rpcCode);
    }

    /**
     * The JSON-RPC error code to send.
     */
    public function rpcCode(): int
    {
        return $this->rpcCode;
    }

    /**
     * Extra error data for the client, or null for none.
     */
    public function data(): mixed
    {
        return $this->data;
    }

    /**
     * Error -32601 for a method the server does not implement.
     */
    public static function methodNotFound(string $method): self
    {
        return new self("Method not found: $method", self::METHOD_NOT_FOUND);
    }

    /**
     * Error -32602 for missing or malformed request parameters.
     */
    public static function invalidParams(string $message, mixed $data = null): self
    {
        return new self($message, self::INVALID_PARAMS, $data);
    }

    /**
     * Error -32600 for a message that is not a valid JSON-RPC request.
     */
    public static function invalidRequest(string $message = 'Invalid Request'): self
    {
        return new self($message, self::INVALID_REQUEST);
    }

    /**
     * Error -32002 for resources/read on a URI no resource has; the URI goes in the error data.
     */
    public static function resourceNotFound(string $uri): self
    {
        return new self('Resource not found', self::RESOURCE_NOT_FOUND, ['uri' => $uri]);
    }
}
