<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra serve [--host=127.0.0.1] [--port=8000] [--tunnel]`
 *
 * Wraps `php -S` pointing at the app's Static/ folder, with taphra/server.php
 * as the router script so clean URLs reach index.php the way .htaccess does
 * under Apache. Prints all registered routes on startup.
 * --tunnel: opens a public URL via ngrok or expose (beyondcode/expose).
 */
#[AsCommand(name: 'serve')]
class ServeCommand extends Command
{
    protected static $defaultName = 'serve';

    /**
     * Declare the --host (default 127.0.0.1), --port (default 8000) and --tunnel
     * options.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Start the PHP built-in development server')
            ->addOption('host',   null, InputOption::VALUE_OPTIONAL, 'Hostname to bind', '127.0.0.1')
            ->addOption('port',   null, InputOption::VALUE_OPTIONAL, 'Port to listen on', '8000')
            ->addOption('tunnel', null, InputOption::VALUE_NONE,     'Open a public URL via ngrok or expose');
    }

    /**
     * Start PHP's built-in server on app/Static/ and block until it stops. Prints
     * the URL and the routes first, and opens a tunnel with --tunnel. APP_ENV is
     * set to dev when it is unset or empty. Returns FAILURE when the server exits
     * with an error.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $host   = $input->getOption('host');
        $port   = $input->getOption('port');
        $tunnel = $input->getOption('tunnel');

        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined. Run from within an app directory.</error>');
            return Command::FAILURE;
        }

        $docRoot = APP_PATH . DIRECTORY_SEPARATOR . 'Static';
        if (!is_dir($docRoot)) {
            $output->writeln("<error>Static directory not found: $docRoot</error>");
            return Command::FAILURE;
        }

        $output->writeln("<info>Taphra development server started.</info>");
        $output->writeln("  Local: <href=http://$host:$port>http://$host:$port</>");

        if ($tunnel) {
            $this->startTunnel((string) $host, (int) $port, $output);
        }

        $output->writeln('  Press Ctrl+C to stop.');
        $output->writeln('');

        $this->printRoutes($output);

        $cmd = self::serverCommand((string) $host, (int) $port, $docRoot);

        // A development server runs the app in development mode unless APP_ENV
        // says otherwise (an unset APP_ENV means production everywhere else).
        if (getenv('APP_ENV') === false || getenv('APP_ENV') === '') {
            putenv('APP_ENV=dev');
            $output->writeln('  Mode: development (APP_ENV=dev)');
        }

        passthru($cmd, $exitCode);

        return $exitCode === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * The shell command that starts PHP's built-in server for $docRoot.
     */
    public static function serverCommand(string $host, int $port, string $docRoot): string
    {
        return sprintf(
            '%s -S %s:%d -t %s %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($host),
            $port,
            escapeshellarg($docRoot),
            escapeshellarg(self::routerScript())
        );
    }

    /**
     * Path of the router script (taphra/server.php), found next to this file
     * so it works for any vendor folder or install layout.
     */
    public static function routerScript(): string
    {
        return dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'server.php';
    }

    /**
     * The shell command that starts expose in the background, sharing the
     * server on $host:$port. A server bound to every interface (0.0.0.0, ::)
     * is shared through 127.0.0.1.
     */
    public static function exposeCommand(string $expose, string $host, int $port): string
    {
        $target = in_array($host, ['', '0.0.0.0', '::', '[::]'], true) ? '127.0.0.1' : $host;
        if (str_contains($target, ':') && $target[0] !== '[') {
            $target = '[' . $target . ']'; // an IPv6 address in a URL
        }
        return sprintf('%s share %s > /dev/null 2>&1 &', escapeshellarg($expose), escapeshellarg("http://$target:$port"));
    }

    /**
     * Start ngrok (preferred) or expose in the background for the server on
     * $host:$port, and print the public URL when ngrok's local API reports one.
     * On Windows, or when neither tool is installed, only prints a hint.
     */
    private function startTunnel(string $host, int $port, OutputInterface $output): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $output->writeln('  <comment>--tunnel: tunnel auto-detection is not supported on Windows.</comment>');
            $output->writeln('  <comment>  Start ngrok manually: ngrok http ' . $port . '</comment>');
            return;
        }

        // Try ngrok first, then beyondcode/expose
        $ngrok  = trim((string) shell_exec('which ngrok 2>/dev/null'));
        $expose = trim((string) shell_exec('which expose 2>/dev/null'));

        if ($ngrok !== '') {
            $output->writeln("  <comment>Starting ngrok tunnel on port $port…</comment>");
            // Run ngrok in background; its UI shows on its own terminal
            shell_exec(sprintf('%s http %d > /dev/null 2>&1 &', escapeshellarg($ngrok), $port));
            sleep(1);
            // Fetch the public URL from the ngrok API
            $apiJson = @file_get_contents('http://127.0.0.1:4040/api/tunnels');
            if ($apiJson) {
                $data    = json_decode($apiJson, true);
                $tunnels = $data['tunnels'] ?? [];
                foreach ($tunnels as $t) {
                    if (($t['proto'] ?? '') === 'https') {
                        $output->writeln('  Tunnel: <href=' . $t['public_url'] . '>' . $t['public_url'] . '</>');
                        return;
                    }
                }
            }
            $output->writeln('  Tunnel: <comment>ngrok started, check http://127.0.0.1:4040 for the public URL</comment>');
        } elseif ($expose !== '') {
            $output->writeln("  <comment>Starting expose tunnel on port $port…</comment>");
            shell_exec(self::exposeCommand($expose, $host, $port));
            $output->writeln('  Tunnel: <comment>expose started, check the expose dashboard for the public URL</comment>');
        } else {
            $output->writeln('  <comment>--tunnel: neither ngrok nor expose found. Install one and retry.</comment>');
        }
    }

    /**
     * Print the registered routes. Prints nothing when there are none or the
     * router cannot be loaded, so the server still starts.
     */
    private function printRoutes(OutputInterface $output): void
    {
        try {
            $rows = RouteListCommand::routeRows(\Taphra\Router::getInstance());
        } catch (\Throwable $e) {
            return; // the routes are a convenience here; serve anyway
        }
        if ($rows === []) {
            return;
        }

        $output->writeln('<comment>Registered routes:</comment>');
        foreach ($rows as [$method, $pattern, $target]) {
            $output->writeln("  <info>$method $pattern</info> -> $target");
        }
        $output->writeln('');
    }
}
