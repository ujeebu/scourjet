<?php
namespace Taphra\Ai\Mcp;

use Taphra\Controller;

/**
 * HTTP/SSE MCP transport — mountable at any route.
 *
 * Mount in routes.yml:
 *   /mcp: {controller: Mcp, action: handle}
 *
 * Then create app/Controllers/McpController.php extending AppMcpController:
 *   class McpController extends AppMcpController {
 *     /** @McpTool(name="get_time", description="Return the current server time") *\/
 *     public function getTime(array $params): string { return date('c'); }
 *   }
 *
 * GET  /mcp        → SSE stream for real-time MCP communication
 * POST /mcp        → Single JSON-RPC request/response
 *
 * The HTTP transport follows the MCP streamable-HTTP spec:
 *   POST carries a JSON-RPC object; response is JSON-RPC or SSE.
 */
abstract class McpController extends Controller
{
    /** @var McpDiscovery */
    protected $discovery;

    public function __construct()
    {
        parent::__construct();
        $this->discovery = (new McpDiscovery())->discover($this);
    }

    /**
     * Main entry point for both GET (SSE) and POST (JSON-RPC) requests.
     */
    public function handle(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        if ($method === 'GET') {
            $this->handleSse();
        } else {
            $this->handlePost();
        }
    }

    private function handlePost(): void
    {
        header('Content-Type: application/json');

        $body    = file_get_contents('php://input');
        $request = json_decode((string) $body, true);

        if ($request === null) {
            echo json_encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]);
            return;
        }

        try {
            $server   = new McpStdioServer($this->discovery);
            $result   = $this->dispatchRequest($request['method'] ?? '', $request['params'] ?? []);
            echo json_encode(['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => $result]);
        } catch (\Throwable $e) {
            echo json_encode(['jsonrpc' => '2.0', 'id' => $request['id'] ?? null,
                'error' => ['code' => -32603, 'message' => $e->getMessage()]]);
        }
    }

    private function handleSse(): void
    {
        // SSE endpoint for streaming MCP — clients subscribe and receive events
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');

        // Send server capabilities immediately
        $caps = json_encode([
            'jsonrpc' => '2.0',
            'method'  => 'notifications/initialized',
            'params'  => [
                'protocolVersion' => '2024-11-05',
                'tools'     => $this->discovery->getTools(),
                'resources' => $this->discovery->getResources(),
                'prompts'   => $this->discovery->getPrompts(),
            ],
        ]);
        echo "data: $caps\n\n";
        flush();

        // Keep-alive ping loop
        while (!connection_aborted()) {
            sleep(15);
            echo ": ping\n\n";
            flush();
        }

        exit(0);
    }

    private function dispatchRequest(string $method, array $params): array
    {
        // Delegate to McpStdioServer's dispatch logic by simulating a server
        $server = new McpStdioServer($this->discovery);
        // Use reflection to call private dispatch
        $ref    = new \ReflectionMethod($server, 'dispatch');
        $ref->setAccessible(true);
        return $ref->invoke($server, $method, $params);
    }
}
