<?php
namespace Taphra\Ai\Mcp;

use Taphra\Ai\AiConfig;
use Taphra\RestController;

/**
 * MCP over Streamable HTTP, mountable at any route.
 *
 * Extend it (directly or through your app's AppMcpController), declare
 * capabilities with #[McpTool], #[McpResource] and #[McpPrompt], and route
 * POST, GET and DELETE for one path to the handle() action:
 *
 *   # app/Config/routes.yml
 *   GET:
 *     /mcp: mcp/handle
 *   POST:
 *     /mcp: mcp/handle
 *   DELETE:
 *     /mcp: mcp/handle
 *
 * The protocol work is done by McpHttpTransport (see it for the details):
 * POST carries one JSON-RPC message and gets a JSON response (202 for
 * notifications), sessions use the Mcp-Session-Id header, GET answers 405
 * (no server-initiated SSE streams), DELETE ends a session. POST bodies must
 * be sent as application/json. Sessions are capped and expire when idle
 * (see McpFileSessionStore). Handler exceptions are logged with error_log()
 * and clients get a generic message; throw McpToolException for a message
 * the client should see.
 *
 * Security defaults:
 *   - Every request is refused (401) until you either set a token of at
 *     least 32 bytes (TAPHRA_MCP_TOKEN environment variable, or `mcp.token`
 *     in app/Config/ai.yml) that clients send as "Authorization: Bearer
 *     <token>", or override authorizeMcp() with your own check. A shorter
 *     token refuses every request too (and says so in the error log).
 *   - Requests with an Origin header are refused (403) unless the origin is
 *     a loopback address or listed in `mcp.allowed_origins` in ai.yml.
 *
 * For local desktop clients prefer the stdio transport (`php taphra mcp:serve`).
 */
abstract class McpController extends RestController
{
    /** The shortest token the default authorizeMcp() accepts, in bytes. */
    public const MIN_TOKEN_BYTES = 32;

    /** @var McpDiscovery */
    protected $discovery;

    /**
     * Discover this controller's #[McpTool], #[McpResource] and #[McpPrompt] methods.
     */
    public function __construct()
    {
        parent::__construct();
        $this->discovery = (new McpDiscovery())->discover($this);
    }

    /**
     * The capabilities a controller exposes (its own attributes plus any
     * controllers registered with $this->discovery->discover()). Static so it
     * can never be reached as an action from a URL.
     */
    public static function discoveryOf(McpController $controller): McpDiscovery
    {
        return $controller->discovery;
    }

    /**
     * Entry point for POST, GET and DELETE on the MCP endpoint.
     */
    public function handle(): void
    {
        $this->autoRender = false;

        $response = $this->mcpTransport()->handle(
            $this->mcpRequestMethod(),
            $this->mcpRequestHeaders(),
            $this->mcpRequestBody()
        );

        http_response_code($response->status);
        foreach ($response->headers as $name => $value) {
            $this->header($name, $value);
        }

        echo $response->body;
    }

    // ── Hooks (override in your controller) ───────────────────────────────────

    /**
     * Decide whether a request may use this MCP endpoint.
     *
     * The default accepts only "Authorization: Bearer <token>" matching the
     * configured token, and refuses everything when no token is configured
     * or when it is shorter than MIN_TOKEN_BYTES (a short token can be
     * guessed). Override to plug in your own authentication (sessions, JWT,
     * API keys).
     *
     * @param array<string, string> $headers lowercase header names
     */
    protected function authorizeMcp(array $headers): bool
    {
        $token = $this->mcpToken();
        if ($token !== '' && strlen($token) < self::MIN_TOKEN_BYTES) {
            error_log('MCP: the token (TAPHRA_MCP_TOKEN or mcp.token) is shorter than ' . self::MIN_TOKEN_BYTES
                . ' bytes, so every request is refused. Make one with: php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"');
            return false;
        }
        return McpHttpTransport::bearerTokenMatches($headers, $token);
    }

    /** The shared secret clients must send as a bearer token. */
    protected function mcpToken(): string
    {
        $env = getenv('TAPHRA_MCP_TOKEN');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        try {
            return (string) (AiConfig::get('mcp.token', '') ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Browser origins allowed besides loopback ones, for example
     * ["https://app.example.com"].
     *
     * @return string[]
     */
    protected function mcpAllowedOrigins(): array
    {
        try {
            $origins = AiConfig::get('mcp.allowed_origins', []);
        } catch (\Throwable $e) {
            return [];
        }
        return is_array($origins) ? array_values(array_filter($origins, 'is_string')) : [];
    }

    /**
     * Where HTTP sessions are kept: one file per session in APP_TMP_PATH/mcp_sessions (the
     * system temp directory without the framework). Override to use another store.
     */
    protected function mcpSessionStore(): McpSessionStoreInterface
    {
        $base = defined('APP_TMP_PATH') ? APP_TMP_PATH : sys_get_temp_dir();
        return new McpFileSessionStore($base . DIRECTORY_SEPARATOR . 'mcp_sessions');
    }

    /** Options for the MCP server core (name, version, title, instructions, page_size). */
    protected function mcpServerOptions(): array
    {
        return [];
    }

    /**
     * The Streamable HTTP transport for this request, wired to this controller's discovery,
     * session store, authorizeMcp() and allowed origins.
     */
    protected function mcpTransport(): McpHttpTransport
    {
        return new McpHttpTransport($this->discovery, $this->mcpSessionStore(), [
            'authorize'       => fn(array $headers): bool => $this->authorizeMcp($headers),
            'allowed_origins' => $this->mcpAllowedOrigins(),
            'server'          => $this->mcpServerOptions(),
        ]);
    }

    // ── Request access (overridable for tests and other runtimes) ─────────────

    protected function mcpRequestMethod(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    /** @return array<string, string> */
    protected function mcpRequestHeaders(): array
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }
        // Some servers only expose Authorization through getallheaders().
        if (!isset($headers['authorization']) && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (strcasecmp((string) $name, 'Authorization') === 0) {
                    $headers['authorization'] = (string) $value;
                }
            }
        }
        if (!isset($headers['authorization']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        return $headers;
    }

    /**
     * The raw request body (php://input).
     */
    protected function mcpRequestBody(): string
    {
        return (string) file_get_contents('php://input');
    }
}
