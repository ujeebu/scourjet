<?php
namespace Taphra\Ai\Mcp;

/**
 * Throw this from an MCP tool, resource or prompt handler to send its
 * message to the client, for example "title is required". Every other
 * exception is logged on the server and the client only gets a generic
 * error, so database errors, paths and other internals never leave the
 * server.
 */
class McpToolException extends \RuntimeException implements \Taphra\TaphraExceptionInterface
{
}
