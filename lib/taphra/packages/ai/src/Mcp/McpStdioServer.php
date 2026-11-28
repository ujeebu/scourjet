<?php
namespace Taphra\Ai\Mcp;

use Taphra\Ai\AiException;

/**
 * MCP stdio transport server.
 *
 * Reads JSON-RPC requests from stdin, dispatches to the controller,
 * and writes JSON-RPC responses to stdout.
 *
 * Invoked via: `php taphra mcp:serve`
 *
 * MCP protocol (simplified): each message is a newline-delimited JSON object.
 * Supported methods: initialize, tools/list, tools/call,
 *                    resources/list, resources/read,
 *                    prompts/list, prompts/get
 */
class McpStdioServer
{
    private const PROTOCOL_VERSION = '2024-11-05';
    private const SERVER_NAME      = 'Taphra MCP Server';
    private const SERVER_VERSION   = '1.0.0';

    /** @var McpDiscovery */
    private $discovery;

    public function __construct(McpDiscovery $discovery)
    {
        $this->discovery = $discovery;
    }

    /**
     * Start the stdio event loop. Blocks until stdin is closed.
     */
    public function serve(): void
    {
        while (($line = fgets(STDIN)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $request = json_decode($line, true);
            if ($request === null) {
                $this->sendError(null, -32700, 'Parse error');
                continue;
            }

            $id     = $request['id']     ?? null;
            $method = $request['method'] ?? '';
            $params = $request['params'] ?? [];

            try {
                $result = $this->dispatch($method, $params);
                $this->sendResult($id, $result);
            } catch (\Throwable $e) {
                $this->sendError($id, -32603, $e->getMessage());
            }
        }
    }

    private function dispatch(string $method, array $params): array
    {
        switch ($method) {
            case 'initialize':
                return $this->handleInitialize($params);
            case 'tools/list':
                return $this->handleToolsList();
            case 'tools/call':
                return $this->handleToolsCall($params);
            case 'resources/list':
                return $this->handleResourcesList();
            case 'resources/read':
                return $this->handleResourcesRead($params);
            case 'prompts/list':
                return $this->handlePromptsList();
            case 'prompts/get':
                return $this->handlePromptsGet($params);
            default:
                throw new AiException("Method not found: $method");
        }
    }

    private function handleInitialize(array $params): array
    {
        return [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'serverInfo'      => [
                'name'    => self::SERVER_NAME,
                'version' => self::SERVER_VERSION,
            ],
            'capabilities' => [
                'tools'     => ['listChanged' => false],
                'resources' => ['listChanged' => false],
                'prompts'   => ['listChanged' => false],
            ],
        ];
    }

    private function handleToolsList(): array
    {
        $emptySchema = ['type' => 'object', 'properties' => new \stdClass()];

        $tools = array_map(function ($t) use ($emptySchema) {
            return [
                'name'        => $t['name'],
                'description' => $t['description'],
                'inputSchema' => !empty($t['inputSchema']) ? $t['inputSchema'] : $emptySchema,
            ];
        }, $this->discovery->getTools());

        return ['tools' => $tools];
    }

    private function handleToolsCall(array $params): array
    {
        $name       = $params['name']      ?? '';
        $callParams = $params['arguments'] ?? [];

        $tool = null;
        foreach ($this->discovery->getTools() as $t) {
            if ($t['name'] === $name) {
                $tool = $t;
                break;
            }
        }

        if ($tool === null) {
            throw new AiException("Tool not found: $name");
        }

        $result = $this->discovery->callHandler($tool['_handler'], $callParams);

        return [
            'content' => [
                ['type' => 'text', 'text' => is_string($result) ? $result : json_encode($result)],
            ],
        ];
    }

    private function handleResourcesList(): array
    {
        $resources = array_map(function ($r) {
            return [
                'uri'         => $r['uri'],
                'name'        => $r['name'],
                'description' => $r['description'],
            ];
        }, $this->discovery->getResources());

        return ['resources' => $resources];
    }

    private function handleResourcesRead(array $params): array
    {
        $uri      = $params['uri'] ?? '';
        $resource = null;
        foreach ($this->discovery->getResources() as $r) {
            if ($r['uri'] === $uri) {
                $resource = $r;
                break;
            }
        }

        if ($resource === null) {
            throw new AiException("Resource not found: $uri");
        }

        $content = $this->discovery->callHandler($resource['_handler'], ['uri' => $uri]);

        return [
            'contents' => [
                ['uri' => $uri, 'text' => is_string($content) ? $content : json_encode($content)],
            ],
        ];
    }

    private function handlePromptsList(): array
    {
        $prompts = array_map(fn($p) => [
            'name'        => $p['name'],
            'description' => $p['description'],
        ], $this->discovery->getPrompts());

        return ['prompts' => $prompts];
    }

    private function handlePromptsGet(array $params): array
    {
        $name    = $params['name']      ?? '';
        $args    = $params['arguments'] ?? [];
        $prompt  = null;

        foreach ($this->discovery->getPrompts() as $p) {
            if ($p['name'] === $name) {
                $prompt = $p;
                break;
            }
        }

        if ($prompt === null) {
            throw new AiException("Prompt not found: $name");
        }

        $messages = $this->discovery->callHandler($prompt['_handler'], $args);

        return ['messages' => is_array($messages) ? $messages : [['role' => 'user', 'content' => (string) $messages]]];
    }

    // ── Transport helpers ─────────────────────────────────────────────────────

    private function sendResult($id, array $result): void
    {
        $this->writeLine(json_encode([
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => $result,
        ]));
    }

    private function sendError($id, int $code, string $message): void
    {
        $this->writeLine(json_encode([
            'jsonrpc' => '2.0',
            'id'      => $id,
            'error'   => ['code' => $code, 'message' => $message],
        ]));
    }

    private function writeLine(string $json): void
    {
        fwrite(STDOUT, $json . "\n");
        fflush(STDOUT);
    }
}
