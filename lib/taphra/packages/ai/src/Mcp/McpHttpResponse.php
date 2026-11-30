<?php
namespace Taphra\Ai\Mcp;

/**
 * What McpHttpTransport wants sent back: status, headers and body.
 */
final class McpHttpResponse
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers = [],
        public readonly string $body = ''
    ) {}

    /**
     * The value of the header named $name (any case), or null when it is not set.
     */
    public function header(string $name): ?string
    {
        foreach ($this->headers as $k => $v) {
            if (strcasecmp($k, $name) === 0) {
                return $v;
            }
        }
        return null;
    }
}
