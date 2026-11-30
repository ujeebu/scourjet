<?php
namespace Taphra\Ai\Mcp;

/**
 * MCP stdio transport.
 *
 * Reads newline-delimited JSON-RPC messages from stdin and writes one JSON
 * line per response to stdout. Notifications and client responses get no
 * reply. Nothing but MCP messages is written to stdout: anything a handler
 * prints is captured and sent to stderr instead.
 *
 * Invoked via: `php taphra mcp:serve`
 *
 * The protocol itself (versions, methods, result shapes) lives in McpServer.
 */
class McpStdioServer extends McpServer
{
    /**
     * Start the stdio event loop. Blocks until the input stream is closed.
     *
     * @param resource|null $input  defaults to STDIN
     * @param resource|null $output defaults to STDOUT
     * @param resource|null $errors defaults to STDERR (where stray output and logs go)
     */
    public function serve($input = null, $output = null, $errors = null): void
    {
        $input  ??= STDIN;
        $output ??= STDOUT;
        $errors ??= (defined('STDERR') ? STDERR : null);

        while (($line = fgets($input)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            ob_start();
            try {
                $reply = $this->handleJson($line);
            } finally {
                $stray = ob_get_clean();
            }

            if ($stray !== false && $stray !== '' && $errors !== null) {
                fwrite($errors, $stray . (str_ends_with($stray, "\n") ? '' : "\n"));
            }

            if ($reply !== null) {
                fwrite($output, $reply . "\n");
                fflush($output);
            }
        }
    }
}
