<?php
namespace Taphra\Ai\Mcp;

/**
 * Transport independent MCP server core (JSON-RPC 2.0).
 *
 * Implements the handshake based MCP revisions 2025-11-25, 2025-06-18,
 * 2025-03-26 and 2024-11-05: initialize with version negotiation, ping,
 * tools, resources and prompts with cursor pagination. The stateless
 * 2026-07-28 revision is not implemented; its `server/discover` probe gets
 * a "method not found" error so dual-era clients fall back to initialize.
 *
 * Both transports use it: McpStdioServer (newline-delimited JSON over
 * stdin/stdout) and McpHttpTransport (Streamable HTTP).
 */
class McpServer
{
    /** Supported protocol revisions, latest first. */
    public const SUPPORTED_PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
    public const LATEST_PROTOCOL_VERSION     = '2025-11-25';

    /** First revision with structuredContent / outputSchema / titles. */
    private const STRUCTURED_CONTENT_SINCE = '2025-06-18';

    private const SERVER_NAME    = 'Taphra MCP Server';
    private const SERVER_VERSION = '1.0.0';

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /** @var McpDiscovery */
    protected $discovery;

    private string $serverName;
    private string $serverVersion;
    private ?string $serverTitle;
    private ?string $instructions;
    private int $pageSize;

    private ?string $protocolVersion = null;
    private bool $initialized        = false;

    /** @var callable(\Throwable):void */
    private $errorLogger;

    /** Message sent to clients when a handler fails with an unexpected exception. */
    public const GENERIC_TOOL_ERROR     = 'The tool failed. The details are in the server log.';
    public const GENERIC_INTERNAL_ERROR = 'Internal error. The details are in the server log.';

    /**
     * Handler exceptions are logged with `error_logger` (default: PHP's
     * error_log(), which is stderr in the CLI) and the client gets a generic
     * message. Throw McpToolException (or McpError) for messages the client
     * should see.
     *
     * @param array{name?:string, version?:string, title?:string, instructions?:string, page_size?:int, error_logger?:callable(\Throwable):void} $options
     */
    public function __construct(McpDiscovery $discovery, array $options = [])
    {
        $this->discovery     = $discovery;
        $this->serverName    = (string) ($options['name'] ?? self::SERVER_NAME);
        $this->serverVersion = (string) ($options['version'] ?? self::SERVER_VERSION);
        $this->serverTitle   = isset($options['title']) ? (string) $options['title'] : null;
        $this->instructions  = isset($options['instructions']) ? (string) $options['instructions'] : null;
        $this->pageSize      = max(1, (int) ($options['page_size'] ?? 100));
        $this->errorLogger   = $options['error_logger'] ?? [self::class, 'logToErrorLog'];
    }

    /** Default error logger: one line per exception with its class, message and location. */
    public static function logToErrorLog(\Throwable $e): void
    {
        error_log(sprintf('MCP handler error: %s: %s in %s:%d', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
    }

    /**
     * Pass a handler exception to the error logger. A logger that throws is ignored, so
     * logging can never break the response.
     */
    private function logError(\Throwable $e): void
    {
        try {
            ($this->errorLogger)($e);
        } catch (\Throwable) {
            // A broken logger must not break the response.
        }
    }

    // ── Version helpers ───────────────────────────────────────────────────────

    public static function isSupportedVersion(string $version): bool
    {
        return in_array($version, self::SUPPORTED_PROTOCOL_VERSIONS, true);
    }

    /**
     * The version the server answers to an initialize request: the requested
     * one when supported, otherwise the latest supported revision.
     */
    public static function negotiateVersion(?string $requested): string
    {
        return ($requested !== null && self::isSupportedVersion($requested))
            ? $requested
            : self::LATEST_PROTOCOL_VERSION;
    }

    /** The protocol version agreed during initialize, or null before it. */
    public function protocolVersion(): ?string
    {
        return $this->protocolVersion;
    }

    /**
     * Whether the client has sent notifications/initialized (or the session was resumed as
     * initialized).
     */
    public function isInitialized(): bool
    {
        return $this->initialized;
    }

    /**
     * Restore session state (used by the HTTP transport between requests).
     */
    public function resume(string $protocolVersion, bool $initialized = true): void
    {
        $this->protocolVersion = $protocolVersion;
        $this->initialized     = $initialized;
    }

    /**
     * The tools, resources and prompts this server serves.
     */
    public function discovery(): McpDiscovery
    {
        return $this->discovery;
    }

    // ── Message level API ─────────────────────────────────────────────────────

    /**
     * Handle one raw JSON text (a single message or a batch).
     * Returns the JSON text to send back, or null when nothing must be sent
     * (notifications and client responses).
     */
    public function handleJson(string $json): ?string
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return $this->encode($this->errorResponse(null, McpError::PARSE_ERROR, 'Parse error'));
        }

        $response = $this->handleDecoded($decoded);
        return $response === null ? null : $this->encode($response);
    }

    /**
     * Handle an already decoded message or batch.
     *
     * @return array<string, mixed>|array<int, array<string, mixed>>|null
     */
    public function handleDecoded(mixed $decoded): ?array
    {
        if (is_array($decoded) && $decoded !== [] && array_is_list($decoded)) {
            $responses = [];
            foreach ($decoded as $message) {
                $r = $this->handleMessage($message);
                if ($r !== null) {
                    $responses[] = $r;
                }
            }
            return $responses === [] ? null : $responses;
        }

        return $this->handleMessage($decoded);
    }

    /**
     * Handle one JSON-RPC message. Returns the response envelope for a
     * request, or null for a notification or a client response.
     *
     * @return array<string, mixed>|null
     */
    public function handleMessage(mixed $message): ?array
    {
        if (!is_array($message) || $message === [] || array_is_list($message)) {
            return $this->errorResponse(null, McpError::INVALID_REQUEST, 'Invalid Request');
        }

        $hasId = array_key_exists('id', $message);

        // A response from the client (to a server request). Nothing to answer.
        if (!isset($message['method']) && $hasId && (array_key_exists('result', $message) || array_key_exists('error', $message))) {
            return null;
        }

        $id = $hasId ? $message['id'] : null;
        $validId = is_string($id) || is_int($id);

        if (($message['jsonrpc'] ?? null) !== '2.0' || !isset($message['method']) || !is_string($message['method'])) {
            return $hasId ? $this->errorResponse($validId ? $id : null, McpError::INVALID_REQUEST, 'Invalid Request') : null;
        }

        $params = $message['params'] ?? [];
        if (!is_array($params)) {
            return $hasId ? $this->errorResponse($validId ? $id : null, McpError::INVALID_REQUEST, 'Invalid Request: params must be an object') : null;
        }

        if (!$hasId) {
            $this->handleNotification($message['method'], $params);
            return null;
        }

        if (!$validId) {
            return $this->errorResponse(null, McpError::INVALID_REQUEST, 'Invalid Request: id must be a string or an integer');
        }

        try {
            $result = $this->dispatch($message['method'], $params);
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result === [] ? new \stdClass() : $result];
        } catch (McpError $e) {
            return $this->errorResponse($id, $e->rpcCode(), $e->getMessage(), $e->data());
        } catch (McpToolException $e) {
            return $this->errorResponse($id, McpError::INTERNAL_ERROR, $e->getMessage());
        } catch (\Throwable $e) {
            $this->logError($e);
            return $this->errorResponse($id, McpError::INTERNAL_ERROR, self::GENERIC_INTERNAL_ERROR);
        }
    }

    /**
     * Encode a response (or batch) as one line of JSON. json_encode escapes
     * newlines inside strings, so the output never contains a raw newline.
     */
    public function encode(array $response): string
    {
        try {
            return json_encode($response, self::JSON_FLAGS | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $id = $response['id'] ?? null;
            $this->logError($e);
            return json_encode($this->errorResponse(is_string($id) || is_int($id) ? $id : null, McpError::INTERNAL_ERROR, 'Response could not be encoded as JSON'), self::JSON_FLAGS);
        }
    }

    // ── Method dispatch ───────────────────────────────────────────────────────

    /**
     * Run one request method and return its result.
     *
     * @throws McpError for protocol errors (unknown method, invalid params, ...)
     */
    public function dispatch(string $method, array $params): array
    {
        return match ($method) {
            'initialize'               => $this->handleInitialize($params),
            'ping'                     => [],
            'tools/list'               => $this->handleToolsList($params),
            'tools/call'               => $this->handleToolsCall($params),
            'resources/list'           => $this->handleResourcesList($params),
            'resources/templates/list' => $this->handleResourceTemplatesList($params),
            'resources/read'           => $this->handleResourcesRead($params),
            'prompts/list'             => $this->handlePromptsList($params),
            'prompts/get'              => $this->handlePromptsGet($params),
            default                    => throw McpError::methodNotFound($method),
        };
    }

    /**
     * Act on a notification (a message without an id). Only notifications/initialized changes
     * anything: it marks the session initialized. Notifications never get an answer.
     */
    private function handleNotification(string $method, array $params): void
    {
        if ($method === 'notifications/initialized') {
            $this->initialized = true;
        }
        // notifications/cancelled, notifications/roots/list_changed and any
        // other notification need no action: requests run synchronously.
    }

    /**
     * Answer initialize: agree on the protocol version (the client's when supported, else the
     * latest) and return the capabilities, the server info and the instructions. The server
     * title is sent only from revision 2025-06-18 on.
     */
    private function handleInitialize(array $params): array
    {
        $requested = isset($params['protocolVersion']) && is_string($params['protocolVersion'])
            ? $params['protocolVersion']
            : null;

        $this->protocolVersion = self::negotiateVersion($requested);

        $serverInfo = ['name' => $this->serverName, 'version' => $this->serverVersion];
        if ($this->serverTitle !== null && $this->usesStructuredFields()) {
            $serverInfo['title'] = $this->serverTitle;
        }

        $result = [
            'protocolVersion' => $this->protocolVersion,
            'capabilities'    => $this->capabilities(),
            'serverInfo'      => $serverInfo,
        ];
        if ($this->instructions !== null && $this->instructions !== '') {
            $result['instructions'] = $this->instructions;
        }
        return $result;
    }

    /** Capabilities for what the discovery actually holds. */
    private function capabilities(): object
    {
        $caps = [];
        if ($this->discovery->getTools() !== []) {
            $caps['tools'] = ['listChanged' => false];
        }
        if ($this->discovery->getResources() !== []) {
            $caps['resources'] = ['subscribe' => false, 'listChanged' => false];
        }
        if ($this->discovery->getPrompts() !== []) {
            $caps['prompts'] = ['listChanged' => false];
        }
        return (object) $caps;
    }

    // ── Tools ─────────────────────────────────────────────────────────────────

    private function handleToolsList(array $params): array
    {
        $structured = $this->usesStructuredFields();
        $tools = array_map(function (array $t) use ($structured): array {
            $tool = [
                'name'        => $t['name'],
                'description' => $t['description'],
                'inputSchema' => self::objectSchema($t['inputSchema'] ?? []),
            ];
            if ($structured && isset($t['title'])) {
                $tool['title'] = $t['title'];
            }
            if ($structured && isset($t['outputSchema'])) {
                $tool['outputSchema'] = self::objectSchema($t['outputSchema']);
            }
            if (isset($t['annotations'])) {
                $tool['annotations'] = $t['annotations'];
            }
            return $tool;
        }, $this->discovery->getTools());

        return $this->paginate('tools', $tools, $params);
    }

    /**
     * Run a tool and return its MCP result. An error thrown by the tool comes back as a result
     * with isError true, so the model can correct itself: the message of McpToolException and
     * McpError is shown, any other error is logged and replaced by a generic message.
     *
     * @throws McpError When the name is missing or unknown, or the arguments are not an object
     */
    private function handleToolsCall(array $params): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw McpError::invalidParams('Missing tool name');
        }

        $tool = $this->discovery->findTool($name);
        if ($tool === null) {
            throw McpError::invalidParams("Unknown tool: $name");
        }

        $arguments = $params['arguments'] ?? [];
        if (!is_array($arguments)) {
            throw McpError::invalidParams('Tool arguments must be an object');
        }

        try {
            $result = $this->discovery->callHandler($tool['_handler'], $arguments);
        } catch (\Throwable $e) {
            // Tool execution errors go back to the model as a result so it
            // can correct itself; they are not protocol errors. Only messages
            // meant for the client are sent; anything else is logged.
            if ($e instanceof McpToolException || $e instanceof McpError) {
                $text = $e->getMessage() !== '' ? $e->getMessage() : 'The tool failed.';
            } else {
                $this->logError($e);
                $text = self::GENERIC_TOOL_ERROR;
            }
            return [
                'content' => [['type' => 'text', 'text' => $text]],
                'isError' => true,
            ];
        }

        return $this->toolResult($result);
    }

    /**
     * Turn a tool handler's return value into an MCP tool result. A full result (with a
     * 'content' list) passes through; null gives no content; a string is the text; anything else
     * is sent as JSON text, and an associative array also as structuredContent from revision
     * 2025-06-18 on.
     */
    private function toolResult(mixed $result): array
    {
        $structured = $this->usesStructuredFields();

        // A handler that already returns a full MCP tool result.
        if (is_array($result) && isset($result['content']) && is_array($result['content']) && array_is_list($result['content'])) {
            $out = ['content' => $result['content'], 'isError' => (bool) ($result['isError'] ?? false)];
            if ($structured && isset($result['structuredContent']) && is_array($result['structuredContent'])) {
                $out['structuredContent'] = $result['structuredContent'] === [] ? new \stdClass() : $result['structuredContent'];
            }
            return $out;
        }

        $result = self::plainValue($result);

        if ($result === null) {
            return ['content' => [], 'isError' => false];
        }
        if (is_string($result)) {
            return ['content' => [['type' => 'text', 'text' => $result]], 'isError' => false];
        }
        if (is_scalar($result)) {
            return ['content' => [['type' => 'text', 'text' => json_encode($result)]], 'isError' => false];
        }

        $text = json_encode($result, self::JSON_FLAGS | JSON_PRESERVE_ZERO_FRACTION);
        $out  = ['content' => [['type' => 'text', 'text' => $text === false ? '' : $text]], 'isError' => false];
        if ($structured && is_array($result) && $result !== [] && !array_is_list($result)) {
            $out['structuredContent'] = $result;
        }
        return $out;
    }

    // ── Resources ─────────────────────────────────────────────────────────────

    private function handleResourcesList(array $params): array
    {
        $structured = $this->usesStructuredFields();
        $resources = array_map(function (array $r) use ($structured): array {
            $res = ['uri' => $r['uri'], 'name' => $r['name']];
            if ($structured && isset($r['title'])) {
                $res['title'] = $r['title'];
            }
            if (($r['description'] ?? '') !== '') {
                $res['description'] = $r['description'];
            }
            if (isset($r['mimeType'])) {
                $res['mimeType'] = $r['mimeType'];
            }
            return $res;
        }, $this->discovery->getResources());

        return $this->paginate('resources', $resources, $params);
    }

    /**
     * Answer resources/templates/list. Resource templates are not supported, so the list is
     * always empty.
     */
    private function handleResourceTemplatesList(array $params): array
    {
        return $this->paginate('resourceTemplates', [], $params);
    }

    /**
     * Read a resource: its handler gets ['uri' => $uri] and what it returns becomes the
     * contents (see resourceContents()).
     *
     * @throws McpError When the uri is missing (invalid params) or no resource has it (resource not found)
     */
    private function handleResourcesRead(array $params): array
    {
        $uri = $params['uri'] ?? null;
        if (!is_string($uri) || $uri === '') {
            throw McpError::invalidParams('Missing resource uri');
        }

        $resource = $this->discovery->findResource($uri);
        if ($resource === null) {
            throw McpError::resourceNotFound($uri);
        }

        $content = $this->discovery->callHandler($resource['_handler'], ['uri' => $uri]);

        return ['contents' => $this->resourceContents($uri, $resource['mimeType'] ?? null, $content)];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function resourceContents(string $uri, ?string $mimeType, mixed $content): array
    {
        if (is_array($content) && isset($content['contents']) && is_array($content['contents'])) {
            $items = [];
            foreach ($content['contents'] as $item) {
                if (is_string($item)) {
                    $item = ['text' => $item];
                }
                if (!is_array($item) || (!isset($item['text']) && !isset($item['blob']))) {
                    continue;
                }
                $entry = ['uri' => isset($item['uri']) && is_string($item['uri']) ? $item['uri'] : $uri];
                $mime  = $item['mimeType'] ?? $mimeType;
                if ($mime !== null) {
                    $entry['mimeType'] = (string) $mime;
                }
                if (isset($item['blob'])) {
                    $entry['blob'] = (string) $item['blob'];
                } else {
                    $entry['text'] = is_string($item['text']) ? $item['text'] : (string) json_encode($item['text'], self::JSON_FLAGS);
                }
                $items[] = $entry;
            }
            return $items;
        }

        $content = self::plainValue($content);
        if (is_string($content)) {
            $entry = ['uri' => $uri];
            if ($mimeType !== null) {
                $entry['mimeType'] = $mimeType;
            }
            $entry['text'] = $content;
            return [$entry];
        }

        return [[
            'uri'      => $uri,
            'mimeType' => $mimeType ?? 'application/json',
            'text'     => (string) json_encode($content, self::JSON_FLAGS | JSON_PRESERVE_ZERO_FRACTION),
        ]];
    }

    // ── Prompts ───────────────────────────────────────────────────────────────

    private function handlePromptsList(array $params): array
    {
        $structured = $this->usesStructuredFields();
        $prompts = array_map(function (array $p) use ($structured): array {
            $prompt = ['name' => $p['name']];
            if ($structured && isset($p['title'])) {
                $prompt['title'] = $p['title'];
            }
            if (($p['description'] ?? '') !== '') {
                $prompt['description'] = $p['description'];
            }
            if (!empty($p['arguments'])) {
                $prompt['arguments'] = $p['arguments'];
            }
            return $prompt;
        }, $this->discovery->getPrompts());

        return $this->paginate('prompts', $prompts, $params);
    }

    /**
     * Render a prompt: check the required arguments, run its handler and turn what it returns
     * into prompt messages. The description is the handler's own when it returns one, else the
     * declared one.
     *
     * @throws McpError When the name is missing or unknown, the arguments are not an object, or
     *                  a required argument is missing
     */
    private function handlePromptsGet(array $params): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw McpError::invalidParams('Missing prompt name');
        }

        $prompt = $this->discovery->findPrompt($name);
        if ($prompt === null) {
            throw McpError::invalidParams("Unknown prompt: $name");
        }

        $args = $params['arguments'] ?? [];
        if (!is_array($args)) {
            throw McpError::invalidParams('Prompt arguments must be an object');
        }
        foreach ($prompt['arguments'] ?? [] as $arg) {
            if (!empty($arg['required']) && !array_key_exists($arg['name'], $args)) {
                throw McpError::invalidParams("Missing required argument: {$arg['name']}");
            }
        }

        $raw = $this->discovery->callHandler($prompt['_handler'], $args);

        $result = [];
        if (is_array($raw) && isset($raw['description']) && is_string($raw['description'])) {
            $result['description'] = $raw['description'];
        } elseif (($prompt['description'] ?? '') !== '') {
            $result['description'] = $prompt['description'];
        }
        $result['messages'] = $this->promptMessages($raw);

        return $result;
    }

    /**
     * Normalise a prompt handler's return value into PromptMessage objects
     * whose content is a single content block ({type: text, text: ...}).
     *
     * @return array<int, array{role:string, content:array}>
     */
    private function promptMessages(mixed $raw): array
    {
        $raw = self::plainValue($raw);

        if (is_string($raw)) {
            return [['role' => 'user', 'content' => ['type' => 'text', 'text' => $raw]]];
        }
        if (!is_array($raw)) {
            return [['role' => 'user', 'content' => ['type' => 'text', 'text' => (string) json_encode($raw, self::JSON_FLAGS)]]];
        }

        $messages = isset($raw['messages']) && is_array($raw['messages'])
            ? $raw['messages']
            : (array_is_list($raw) ? $raw : [$raw]);

        $out = [];
        foreach ($messages as $message) {
            if (is_string($message)) {
                $out[] = ['role' => 'user', 'content' => ['type' => 'text', 'text' => $message]];
                continue;
            }
            if (!is_array($message)) {
                continue;
            }
            $role    = in_array($message['role'] ?? 'user', ['user', 'assistant'], true) ? $message['role'] ?? 'user' : 'user';
            $content = $message['content'] ?? ($message['text'] ?? '');

            foreach (self::contentBlocks($content) as $block) {
                $out[] = ['role' => $role, 'content' => $block];
            }
        }
        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function contentBlocks(mixed $content): array
    {
        if (is_string($content)) {
            return [['type' => 'text', 'text' => $content]];
        }
        if (is_array($content) && isset($content['type'])) {
            return [$content];
        }
        if (is_array($content) && array_is_list($content)) {
            $blocks = [];
            foreach ($content as $c) {
                foreach (self::contentBlocks($c) as $b) {
                    $blocks[] = $b;
                }
            }
            return $blocks;
        }
        return [['type' => 'text', 'text' => (string) json_encode($content, self::JSON_FLAGS)]];
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Cursor pagination. Cursors are opaque to clients; here they encode
     * the offset of the next page.
     */
    private function paginate(string $key, array $items, array $params): array
    {
        $offset = 0;
        if (isset($params['cursor'])) {
            $offset = self::decodeCursor($params['cursor']);
            if ($offset === null || $offset > count($items)) {
                throw McpError::invalidParams('Invalid cursor');
            }
        }

        $page   = array_slice($items, $offset, $this->pageSize);
        $result = [$key => $page];
        $next   = $offset + $this->pageSize;
        if ($next < count($items)) {
            $result['nextCursor'] = self::encodeCursor($next);
        }
        return $result;
    }

    /**
     * An opaque pagination cursor for $offset: base64url of "o:<offset>", without padding.
     */
    private static function encodeCursor(int $offset): string
    {
        return rtrim(strtr(base64_encode('o:' . $offset), '+/', '-_'), '=');
    }

    /**
     * The offset in a cursor made by encodeCursor(), or null when $cursor is not one.
     */
    private static function decodeCursor(mixed $cursor): ?int
    {
        if (!is_string($cursor) || $cursor === '') {
            return null;
        }
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($decoded === false || !preg_match('/^o:(\d{1,9})$/', $decoded, $m)) {
            return null;
        }
        return (int) $m[1];
    }

    /** JSON Schema for an object, with `properties` encoded as a JSON object. */
    private static function objectSchema(array $schema): array
    {
        if ($schema === []) {
            return ['type' => 'object', 'properties' => new \stdClass()];
        }
        if (!isset($schema['type'])) {
            $schema = ['type' => 'object'] + $schema;
        }
        if (array_key_exists('properties', $schema) && $schema['properties'] === []) {
            $schema['properties'] = new \stdClass();
        }
        return $schema;
    }

    /**
     * Turn collections and value objects into plain arrays so they can be
     * sent as JSON (for example a DataStoreCollection from find()).
     */
    private static function plainValue(mixed $value): mixed
    {
        if (!is_object($value)) {
            return $value;
        }
        if ($value instanceof \JsonSerializable) {
            return $value->jsonSerialize();
        }
        if (method_exists($value, 'toArray')) {
            return $value->toArray();
        }
        if ($value instanceof \Traversable) {
            return iterator_to_array($value);
        }
        if (method_exists($value, '__toString')) {
            return (string) $value;
        }
        return get_object_vars($value);
    }

    /**
     * Whether the agreed revision has titles, outputSchema and structuredContent (2025-06-18 and
     * later). True before initialize, when no version is agreed yet.
     */
    private function usesStructuredFields(): bool
    {
        return $this->protocolVersion === null
            || strcmp($this->protocolVersion, self::STRUCTURED_CONTENT_SINCE) >= 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function errorResponse(string|int|null $id, int $code, string $message, mixed $data = null): array
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error];
    }
}
