<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Config;

/**
 * `php taphra queue:listen [queue_name] [--sleep=3]`
 *
 * Like queue:work but restarts the worker process when .php or .yml
 * files change (dev mode only). Uses polling; falls back gracefully
 * if inotifywait is not available.
 */
#[AsCommand(name: 'queue:listen')]
class QueueListenCommand extends Command
{
    protected static $defaultName = 'queue:listen';

    /** @var bool */
    private $shouldStop = false;

    protected function configure(): void
    {
        $this
            ->setDescription('Process queued jobs and restart on code changes (dev only)')
            ->addArgument('queue', InputArgument::OPTIONAL, 'Queue name', null)
            ->addOption('sleep', null, InputOption::VALUE_OPTIONAL, 'Seconds to sleep when no jobs', '3');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $queueName = $input->getArgument('queue')
            ?? Config::get('app.queue.defaultQueue', 'default');
        $sleep = (int) $input->getOption('sleep');

        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGTERM, function () { $this->shouldStop = true; });
            pcntl_signal(SIGINT,  function () { $this->shouldStop = true; });
        }

        $output->writeln("<info>Queue listener started for queue: $queueName</info>");
        $output->writeln('  Watching for file changes… Press Ctrl+C to stop.');
        $output->writeln('');

        // Take a snapshot of all PHP/YAML file mtimes under APP_PATH
        $snapshot = $this->fileSnapshot();

        while (!$this->shouldStop) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }

            // Restart worker process if files changed
            $current = $this->fileSnapshot();
            if ($current !== $snapshot) {
                $output->writeln('<comment>[' . date('H:i:s') . '] File change detected — restarting worker…</comment>');
                $snapshot = $current;
                // Re-exec the worker as a fresh child process and exit this one
                $this->restartWorker($queueName, $sleep);
                return Command::SUCCESS;
            }

            try {
                \Taphra\Queue\Queue::processJobs($queueName, 1);
            } catch (\Throwable $e) {
                $output->writeln('<error>[' . date('H:i:s') . '] ' . $e->getMessage() . '</error>');
            }

            sleep($sleep);
        }

        $output->writeln('<info>Listener stopped.</info>');

        return Command::SUCCESS;
    }

    /**
     * Map of file path → mtime for all .php and .yml files under APP_PATH.
     */
    private function fileSnapshot(): array
    {
        if (!defined('APP_PATH')) {
            return [];
        }

        $map   = [];
        $flags = \RecursiveDirectoryIterator::SKIP_DOTS;
        $iter  = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(APP_PATH, $flags)
        );

        /** @var \SplFileInfo $file */
        foreach ($iter as $file) {
            $ext = $file->getExtension();
            if ($ext === 'php' || $ext === 'yml' || $ext === 'yaml') {
                $map[$file->getPathname()] = $file->getMTime();
            }
        }

        return $map;
    }

    private function restartWorker(string $queue, int $sleep): void
    {
        if (!defined('APP_PATH')) {
            return;
        }
        $bin = APP_PATH . '/../taphra';
        $cmd = sprintf(
            '%s %s queue:listen %s --sleep=%d > /dev/null 2>&1 &',
            PHP_BINARY,
            escapeshellarg($bin),
            escapeshellarg($queue),
            $sleep
        );
        shell_exec($cmd);
    }
}
