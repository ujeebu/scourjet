<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Ai\Mcp\McpDiscovery;
use Taphra\Ai\Mcp\McpStdioServer;

/**
 * `php taphra mcp:serve`
 *
 * Starts the MCP stdio server. The process reads JSON-RPC from stdin
 * and writes responses to stdout — attach it to any MCP client
 * (Claude Desktop, Continue.dev, etc.) as a stdio server process.
 *
 * Configure in claude_desktop_config.json:
 *   {
 *     "mcpServers": {
 *       "myapp": {
 *         "command": "php",
 *         "args": ["/path/to/app/taphra", "mcp:serve"]
 *       }
 *     }
 *   }
 */
#[AsCommand(name: 'mcp:serve')]
class McpServeCommand extends Command
{
    protected static $defaultName = 'mcp:serve';

    protected function configure(): void
    {
        $this->setDescription('Start the MCP stdio server (for Claude Desktop, Continue.dev, etc.)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Suppress all normal output — stdout is reserved for JSON-RPC
        $output->setVerbosity(OutputInterface::VERBOSITY_QUIET);

        // Discover the app's MCP controller
        $controller = $this->findMcpController();
        $discovery  = new McpDiscovery();

        if ($controller !== null) {
            $discovery->discover($controller);
        }

        $server = new McpStdioServer($discovery);
        $server->serve(); // blocking

        return Command::SUCCESS;
    }

    private function findMcpController(): ?object
    {
        if (!defined('APP_CTRL_PATH')) {
            return null;
        }

        // Look for AppMcpController or any *McpController.
        // PSR-4: try the namespaced class first; fall back to require_once for bare-class apps.
        $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';

        foreach (glob(APP_CTRL_PATH . DIRECTORY_SEPARATOR . '*McpController.php') as $file) {
            $shortName = basename($file, '.php');

            if ($ns) {
                $fqn = $ns . '\\Controllers\\' . $shortName;
                if (class_exists($fqn)) {
                    return new $fqn();
                }
            }

            require_once $file;
            if (class_exists($shortName)) {
                return new $shortName();
            }
        }

        return null;
    }
}
