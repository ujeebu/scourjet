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
 * Wraps `php -S` pointing at the app's Static/ folder.
 * Prints all registered routes on startup.
 * --tunnel: opens a public URL via ngrok or expose (beyondcode/expose).
 */
#[AsCommand(name: 'serve')]
class ServeCommand extends Command
{
    protected static $defaultName = 'serve';

    protected function configure(): void
    {
        $this
            ->setDescription('Start the PHP built-in development server')
            ->addOption('host',   null, InputOption::VALUE_OPTIONAL, 'Hostname to bind', '127.0.0.1')
            ->addOption('port',   null, InputOption::VALUE_OPTIONAL, 'Port to listen on', '8000')
            ->addOption('tunnel', null, InputOption::VALUE_NONE,     'Open a public URL via ngrok or expose');
    }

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
            $this->startTunnel((int) $port, $output);
        }

        $output->writeln('  Press Ctrl+C to stop.');
        $output->writeln('');

        $this->printRoutes($output);

        $cmd = sprintf(
            '%s -S %s:%s -t %s',
            PHP_BINARY,
            escapeshellarg($host),
            (int) $port,
            escapeshellarg($docRoot)
        );

        passthru($cmd, $exitCode);

        return $exitCode === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    private function startTunnel(int $port, OutputInterface $output): void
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
            $output->writeln('  Tunnel: <comment>ngrok started — check http://127.0.0.1:4040 for the public URL</comment>');
        } elseif ($expose !== '') {
            $output->writeln("  <comment>Starting expose tunnel on port $port…</comment>");
            shell_exec(sprintf('%s share http://%d > /dev/null 2>&1 &', escapeshellarg($expose), $port));
            $output->writeln('  Tunnel: <comment>expose started — check the expose dashboard for the public URL</comment>');
        } else {
            $output->writeln('  <comment>--tunnel: neither ngrok nor expose found. Install one and retry.</comment>');
        }
    }

    private function printRoutes(OutputInterface $output): void
    {
        if (!defined('APP_CONFIG_PATH')) {
            return;
        }

        $routesFile = APP_CONFIG_PATH . DIRECTORY_SEPARATOR . 'routes.yml';
        if (!file_exists($routesFile)) {
            return;
        }

        try {
            $routes = \Symfony\Component\Yaml\Yaml::parseFile($routesFile);
            if (!is_array($routes)) {
                return;
            }

            $output->writeln('<comment>Registered routes:</comment>');
            foreach ($routes as $pattern => $target) {
                $output->writeln("  <info>$pattern</info> → " . (is_string($target) ? $target : json_encode($target)));
            }
            $output->writeln('');
        } catch (\Throwable $e) {
            // silently skip if routes can't be parsed
        }
    }
}
