<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Ai\Mcp\McpClassFinder;
use Taphra\Ai\Mcp\McpController;
use Taphra\Ai\Mcp\McpDiscovery;
use Taphra\Ai\Mcp\McpStdioServer;

/**
 * `php taphra mcp:serve`
 *
 * Starts the MCP stdio server: it reads JSON-RPC from stdin and writes
 * responses to stdout, so any MCP client that launches a subprocess can
 * use it. Every class under app/Controllers (namespaced or not, `.php` or
 * `.class.php`) that declares #[McpTool], #[McpResource] or #[McpPrompt]
 * methods is discovered, as is every concrete McpController subclass
 * together with the controllers it registers.
 *
 * The command does not depend on the working directory. Client config
 * (a desktop client's mcpServers section, for example):
 *
 *   {
 *     "mcpServers": {
 *       "myapp": {
 *         "command": "php",
 *         "args": ["/absolute/path/to/myapp/taphra", "mcp:serve"]
 *       }
 *     }
 *   }
 *
 * `php taphra mcp:serve --list` prints what would be served and exits.
 */
#[AsCommand(name: 'mcp:serve')]
class McpServeCommand extends Command
{
    protected static $defaultName = 'mcp:serve';

    /**
     * Declare the --list option.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Start the MCP stdio server (for desktop apps, IDEs and other MCP clients)')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Print the discovered tools, resources and prompts, then exit');
    }

    /**
     * Discover the MCP tools, resources and prompts and serve them over
     * stdin/stdout until stdin closes. Messages go to stderr, because stdout
     * carries only JSON-RPC. With --list, print what was found and exit instead.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $list = (bool) $input->getOption('list');

        if (!$list) {
            $this->protectStdout();
        }

        [$discovery, $problems] = $this->buildDiscovery();

        if ($list) {
            return $this->printList($output, $discovery, $problems);
        }

        // Stdout is reserved for JSON-RPC from here on.
        $output->setVerbosity(OutputInterface::VERBOSITY_QUIET);

        $stderr = defined('STDERR') ? STDERR : null;
        if ($stderr !== null) {
            foreach ($problems as $p) {
                fwrite($stderr, "[mcp:serve] $p\n");
            }
            if ($discovery->isEmpty()) {
                fwrite($stderr, '[mcp:serve] No MCP tools, resources or prompts found in ' . $this->controllersPath() . "\n");
            }
        }

        $server = new McpStdioServer($discovery, $this->serverOptions());
        $server->serve(); // blocks until stdin closes

        return Command::SUCCESS;
    }

    /**
     * Discover every MCP capability under the app's controllers directory.
     *
     * @return array{0: McpDiscovery, 1: string[]}
     */
    public function buildDiscovery(?string $directory = null): array
    {
        $directory ??= $this->controllersPath();
        $discovery = new McpDiscovery();

        if ($directory === '' || !is_dir($directory)) {
            return [$discovery, $directory === '' ? ['APP_CTRL_PATH is not defined: run this command through the project CLI.'] : []];
        }

        $finder    = new McpClassFinder();
        $classes   = $finder->find($directory, [McpController::class]);
        $instances = $finder->instantiate($classes);

        foreach ($instances as $instance) {
            if ($instance instanceof McpController) {
                $discovery->merge(McpController::discoveryOf($instance));
            } else {
                $discovery->discover($instance);
            }
        }

        return [$discovery, array_merge($finder->problems(), $discovery->skipped())];
    }

    /**
     * APP_CTRL_PATH, or '' when it is not defined.
     */
    private function controllersPath(): string
    {
        return defined('APP_CTRL_PATH') ? (string) APP_CTRL_PATH : '';
    }

    /**
     * Options for McpStdioServer: the server name from app.app_name when it is set,
     * else none, so the server uses its default name.
     *
     * @return array{name?: string}
     */
    private function serverOptions(): array
    {
        $name = '';
        try {
            if (class_exists(\Taphra\Config::class)) {
                $name = (string) (\Taphra\Config::get('app.app_name') ?? '');
            }
        } catch (\Throwable $e) {
            $name = '';
        }
        return $name !== '' ? ['name' => $name] : [];
    }

    /**
     * Keep stdout clean for JSON-RPC: PHP notices and uncaught errors go to
     * stderr, and the framework's pretty error page handler is switched off.
     */
    private function protectStdout(): void
    {
        ini_set('display_errors', 'stderr');
        ini_set('html_errors', '0');

        if (class_exists(\Taphra\PrettyErrorsHandler::class, false) && \Taphra\PrettyErrorsHandler::$instance !== null) {
            try {
                (new \Taphra\PrettyErrorsHandler())->unregister();
            } catch (\Throwable $e) {
                // best effort
            }
        }

        set_error_handler(static function (int $no, string $message, string $file = '', int $line = 0): bool {
            if (!(error_reporting() & $no)) {
                return false;
            }
            if (defined('STDERR')) {
                fwrite(STDERR, "[mcp:serve] PHP error: $message in $file:$line\n");
            }
            return true;
        });

        set_exception_handler(static function (\Throwable $e): void {
            if (defined('STDERR')) {
                fwrite(STDERR, '[mcp:serve] ' . get_class($e) . ': ' . $e->getMessage() . "\n");
            }
        });
    }

    /**
     * Print the controllers folder, the discovered tools, resources and prompts,
     * and the discovery problems (for --list).
     *
     * @param string[] $problems
     */
    private function printList(OutputInterface $output, McpDiscovery $discovery, array $problems): int
    {
        $output->writeln('<info>MCP controllers directory:</info> ' . ($this->controllersPath() ?: '(not defined)'));
        foreach (['Tools' => $discovery->getTools(), 'Resources' => $discovery->getResources(), 'Prompts' => $discovery->getPrompts()] as $label => $items) {
            $output->writeln("<info>{$label}:</info> " . count($items));
            foreach ($items as $item) {
                $output->writeln('  ' . ($item['name'] ?? '') . (isset($item['uri']) ? '  ' . $item['uri'] : ''));
            }
        }
        foreach ($problems as $p) {
            $output->writeln("<comment>$p</comment>");
        }
        return Command::SUCCESS;
    }
}
