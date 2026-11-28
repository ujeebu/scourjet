<?php
namespace App\Lib\Edition;

use Psr\Http\Message\ResponseInterface;

/**
 * The API surface (API v2, the remote MCP server, the files for agents): its paths, its problem answers, its request.
 * Self-hosted (NoApi) there is none yet: its paths are not found like any other. The hosted overlay answers them with
 * a key, never a session. A self-hosted API and stdio MCP will plug in here.
 */
interface ApiSurface
{
    /** True for the paths the API answers (/v2, /mcp, the files for agents). */
    public function handles(string $path): bool;

    /** Whether this process is answering an API request now. */
    public function handling(): bool;

    /** The workspace of the API key the request came with; null outside an API request. */
    public function workspaceId(): ?string;

    /** The API's problem answer for $code (status, title, fix and the request id), with $detail when given. */
    public function problem(string $code, ?string $detail = null): ResponseInterface;

    /** The title the API's error catalog gives $code; '' without an API. */
    public function errorTitle(string $code): string;

    /** The API request ended: its request id is let go. */
    public function requestEnd(): void;

    /** Whether the API is open to people (the API keys page and its menu item show). */
    public function isOpen(): bool;

    /** Whether the remote MCP server is open to people. */
    public function mcpOpen(): bool;
}
