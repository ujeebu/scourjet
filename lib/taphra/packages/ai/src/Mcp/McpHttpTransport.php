<?php
namespace Taphra\Ai\Mcp;

/**
 * MCP Streamable HTTP transport, independent of any web framework.
 *
 * Give it the request method, headers and body; it returns the status,
 * headers and body to send. What it does:
 *
 *   POST    one JSON-RPC message (or a batch). Requests get an
 *           application/json response; notifications and client responses
 *           get 202 Accepted with no body.
 *   GET     405 Method Not Allowed: this server does not open
 *           server-initiated SSE streams.
 *   DELETE  ends the session named in Mcp-Session-Id.
 *
 * Sessions: initialize returns an Mcp-Session-Id header; every later
 * request must send it back (400 when missing, 404 when unknown or ended).
 * The MCP-Protocol-Version header is checked against the version agreed at
 * initialize (400 when unsupported or different).
 *
 * Security: when an Origin header is present it must be a loopback origin
 * (localhost, 127.0.0.1, [::1]) or listed in `allowed_origins`, otherwise
 * 403 (protects local servers against DNS rebinding). Every request must
 * pass the `authorize` callback; without one, every request is refused
 * with 401, so tools that touch data are never open by default. A POST
 * must declare the media type application/json (415 otherwise; parameters
 * such as charset are fine), so a cross-site form or text/plain request is
 * never dispatched. When the session store is full, initialize gets 503.
 * Handler errors are logged on the server; clients get a generic message.
 */
class McpHttpTransport
{
    public const SESSION_HEADER  = 'Mcp-Session-Id';
    public const VERSION_HEADER  = 'MCP-Protocol-Version';

    /** Assumed when a client sends no MCP-Protocol-Version header and no session says otherwise. */
    public const DEFAULT_HTTP_PROTOCOL_VERSION = '2025-03-26';

    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]', '::1'];

    /** @var callable|null fn(array $headers): bool */
    private $authorize;

    /** @var string[] lowercase origins such as "https://app.example.com" */
    private array $allowedOrigins;

    private array $serverOptions;

    /**
     * @param array{
     *   authorize?: callable(array<string,string>):bool,
     *   allowed_origins?: string[],
     *   server?: array<string, mixed>
     * } $options
     */
    public function __construct(
        private readonly McpDiscovery $discovery,
        private readonly McpSessionStoreInterface $sessions,
        array $options = []
    ) {
        $this->authorize      = $options['authorize'] ?? null;
        $this->allowedOrigins = array_values(array_map(
            static fn($o) => strtolower(rtrim((string) $o, '/')),
            $options['allowed_origins'] ?? []
        ));
        $this->serverOptions  = $options['server'] ?? [];
    }

    /**
     * True when the request carries "Authorization: Bearer <token>" equal to
     * $token (constant time comparison). An empty $token never matches.
     *
     * @param array<string, string> $headers
     */
    public static function bearerTokenMatches(array $headers, string $token): bool
    {
        if ($token === '') {
            return false;
        }
        $headers = self::normaliseHeaders($headers);
        $auth    = $headers['authorization'] ?? '';
        if (!preg_match('/^Bearer\s+(\S+)\s*$/i', $auth, $m)) {
            return false;
        }
        return hash_equals($token, $m[1]);
    }

    /**
     * @param array<string, string|string[]> $headers  any case; values may be lists
     */
    public function handle(string $method, array $headers, string $body): McpHttpResponse
    {
        $method  = strtoupper($method);
        $headers = self::normaliseHeaders($headers);

        // 1. Origin (DNS rebinding protection)
        if (isset($headers['origin']) && !$this->originAllowed($headers['origin'])) {
            return $this->jsonError(403, McpError::INVALID_REQUEST, 'Forbidden: origin not allowed');
        }

        // 2. Authentication
        $authorized = false;
        if ($this->authorize !== null) {
            try {
                $authorized = (bool) ($this->authorize)($headers);
            } catch (\Throwable $e) {
                $authorized = false;
            }
        }
        if (!$authorized) {
            return $this->jsonError(401, -32001, 'Unauthorized: send "Authorization: Bearer <token>" with the configured MCP token', ['WWW-Authenticate' => 'Bearer']);
        }

        try {
            return match ($method) {
                'POST'   => $this->handlePost($headers, $body),
                'DELETE' => $this->handleDelete($headers),
                default  => new McpHttpResponse(405, ['Allow' => 'POST, DELETE']),
            };
        } catch (\Throwable $e) {
            // Session storage and other failures: log the detail, answer generically.
            $this->logError($e);
            return $this->jsonError(500, McpError::INTERNAL_ERROR, McpServer::GENERIC_INTERNAL_ERROR);
        }
    }

    // ── POST ──────────────────────────────────────────────────────────────────

    private function handlePost(array $headers, string $body): McpHttpResponse
    {
        if (!self::isJsonMediaType($headers['content-type'] ?? '')) {
            return $this->jsonError(415, McpError::INVALID_REQUEST, 'Content-Type must be application/json');
        }
        if (isset($headers['accept']) && !$this->acceptsJson($headers['accept'])) {
            return $this->jsonError(406, McpError::INVALID_REQUEST, 'Accept must include application/json');
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return $this->jsonError(400, McpError::PARSE_ERROR, 'Parse error');
        }

        $isBatch  = is_array($decoded) && $decoded !== [] && array_is_list($decoded);
        $messages = $isBatch ? $decoded : [$decoded];

        if (!is_array($decoded) || $decoded === []) {
            return $this->jsonError(400, McpError::INVALID_REQUEST, 'Invalid Request');
        }

        $initCount = 0;
        foreach ($messages as $m) {
            if (is_array($m) && ($m['method'] ?? null) === 'initialize') {
                $initCount++;
            }
        }

        if ($initCount > 0) {
            if ($isBatch) {
                return $this->jsonError(400, McpError::INVALID_REQUEST, 'initialize must not be sent in a batch');
            }
            return $this->handleInitialize($decoded);
        }

        // Every other message needs a live session.
        $sessionId = $headers[strtolower(self::SESSION_HEADER)] ?? '';
        if ($sessionId === '') {
            return $this->jsonError(400, McpError::INVALID_REQUEST, 'Bad Request: missing Mcp-Session-Id header');
        }
        $session = $this->sessions->get($sessionId);
        if ($session === null) {
            return $this->jsonError(404, McpError::INVALID_REQUEST, 'Session not found');
        }

        $sessionVersion = (string) ($session['protocolVersion'] ?? self::DEFAULT_HTTP_PROTOCOL_VERSION);
        $headerVersion  = $headers[strtolower(self::VERSION_HEADER)] ?? null;
        if ($headerVersion !== null) {
            if (!McpServer::isSupportedVersion($headerVersion)) {
                return $this->jsonError(400, McpError::INVALID_REQUEST, "Unsupported MCP-Protocol-Version: $headerVersion");
            }
            if ($headerVersion !== $sessionVersion) {
                return $this->jsonError(400, McpError::INVALID_REQUEST, "MCP-Protocol-Version $headerVersion does not match the negotiated version $sessionVersion");
            }
        }

        $server = $this->newServer();
        $server->resume($sessionVersion, (bool) ($session['initialized'] ?? false));

        $response = $server->handleDecoded($decoded);

        if ($server->isInitialized() !== (bool) ($session['initialized'] ?? false)) {
            $session['initialized'] = $server->isInitialized();
            $this->sessions->update($sessionId, $session);
        }

        if ($response === null) {
            return new McpHttpResponse(202);
        }

        // A single malformed message the server cannot accept: HTTP error.
        $status = 200;
        if (!$isBatch && isset($response['error']) && ($response['id'] ?? null) === null) {
            $status = 400;
        }

        return new McpHttpResponse($status, ['Content-Type' => 'application/json'], $server->encode($response));
    }

    /**
     * Answer an initialize request and open a session: the answer carries the new
     * Mcp-Session-Id header. An initialize that fails gets its JSON-RPC error and no session
     * (HTTP 400 when it has no id); a full session store gives 503 with Retry-After.
     */
    private function handleInitialize(array $message): McpHttpResponse
    {
        $server   = $this->newServer();
        $response = $server->handleMessage($message);

        if ($response === null) {
            // initialize sent as a notification: nothing to answer.
            return new McpHttpResponse(202);
        }
        if (isset($response['error'])) {
            return new McpHttpResponse(($response['id'] ?? null) === null ? 400 : 200, ['Content-Type' => 'application/json'], $server->encode($response));
        }

        try {
            $sessionId = $this->sessions->create([
                'protocolVersion' => $server->protocolVersion(),
                'initialized'     => false,
                'created'         => time(),
            ]);
        } catch (McpSessionLimitReached $e) {
            return $this->jsonError(503, McpError::INTERNAL_ERROR, 'Too many open MCP sessions; try again later', ['Retry-After' => '60']);
        } catch (\Throwable $e) {
            $this->logError($e);
            return $this->jsonError(500, McpError::INTERNAL_ERROR, McpServer::GENERIC_INTERNAL_ERROR);
        }

        return new McpHttpResponse(200, [
            'Content-Type'      => 'application/json',
            self::SESSION_HEADER => $sessionId,
        ], $server->encode($response));
    }

    // ── DELETE ────────────────────────────────────────────────────────────────

    private function handleDelete(array $headers): McpHttpResponse
    {
        $sessionId = $headers[strtolower(self::SESSION_HEADER)] ?? '';
        if ($sessionId === '') {
            return $this->jsonError(400, McpError::INVALID_REQUEST, 'Bad Request: missing Mcp-Session-Id header');
        }
        if (!$this->sessions->delete($sessionId)) {
            return $this->jsonError(404, McpError::INVALID_REQUEST, 'Session not found');
        }
        return new McpHttpResponse(204);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function newServer(): McpServer
    {
        return new McpServer($this->discovery, $this->serverOptions);
    }

    /**
     * Pass an error to the server's error_logger option (default: error_log()). A logger that
     * throws is ignored.
     */
    private function logError(\Throwable $e): void
    {
        $logger = $this->serverOptions['error_logger'] ?? [McpServer::class, 'logToErrorLog'];
        try {
            $logger($e);
        } catch (\Throwable) {
        }
    }

    /** True when the media type (before any parameters) is exactly application/json. */
    public static function isJsonMediaType(string $contentType): bool
    {
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));
        return $mediaType === 'application/json';
    }

    /**
     * Whether a browser Origin may call this server: one listed in allowed_origins, or an
     * http(s) loopback origin (localhost, 127.0.0.1, [::1]) on any port. An empty or "null"
     * origin is refused.
     */
    private function originAllowed(string $origin): bool
    {
        $origin = strtolower(rtrim(trim($origin), '/'));
        if ($origin === '' || $origin === 'null') {
            return false;
        }
        if (in_array($origin, $this->allowedOrigins, true)) {
            return true;
        }

        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        if (!in_array($parts['scheme'], ['http', 'https'], true)) {
            return false;
        }
        return in_array($parts['host'], self::LOOPBACK_HOSTS, true);
    }

    /**
     * Whether an Accept header allows a JSON answer: application/json itself or a wildcard
     * that covers it (any application type, or any type at all). Quality values are not read.
     */
    private function acceptsJson(string $accept): bool
    {
        $accept = strtolower($accept);
        return str_contains($accept, 'application/json')
            || str_contains($accept, 'application/*')
            || str_contains($accept, '*/*');
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    private function jsonError(int $status, int $code, string $message, array $extraHeaders = []): McpHttpResponse
    {
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id'      => null,
            'error'   => ['code' => $code, 'message' => $message],
        ], JSON_UNESCAPED_SLASHES);

        return new McpHttpResponse($status, ['Content-Type' => 'application/json'] + $extraHeaders, (string) $body);
    }

    /**
     * Lowercase header names; join list values.
     *
     * @return array<string, string>
     */
    private static function normaliseHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $name => $value) {
            if (is_array($value)) {
                $value = implode(', ', array_map('strval', $value));
            }
            $out[strtolower((string) $name)] = trim((string) $value);
        }
        return $out;
    }
}
