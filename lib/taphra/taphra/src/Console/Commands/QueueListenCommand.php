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
 * Like queue:work but restarts when .php or .yml files under the app change
 * (dev mode only). Changes are found by polling file times. The restarted
 * listener keeps the terminal, so Ctrl+C stops it as before.
 */
#[AsCommand(name: 'queue:listen')]
class QueueListenCommand extends Command
{
    protected static $defaultName = 'queue:listen';

    /** @var bool */
    private $shouldStop = false;

    /**
     * Declare the optional queue name and the --sleep option (seconds between
     * rounds).
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Process queued jobs and restart on code changes (dev only)')
            ->addArgument('queue', InputArgument::OPTIONAL, 'Queue name', null)
            ->addOption('sleep', null, InputOption::VALUE_OPTIONAL, 'Seconds to sleep when no jobs', '3');
    }

    /**
     * Process jobs in rounds, sleeping --sleep seconds between them, until SIGTERM
     * or SIGINT. Before each round the app's .php and .yml files are checked; when
     * one changed, the listener restarts in the foreground (see restartWorker()).
     */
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
                $output->writeln('<comment>[' . date('H:i:s') . '] File change detected, restarting the worker...</comment>');
                return $this->restartWorker($queueName, $sleep, $output);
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

    /**
     * Start a fresh queue:listen with the same queue and sleep, in the
     * foreground of this terminal so its output shows and Ctrl+C stops it.
     * With pcntl_exec() the new listener replaces this process; without it,
     * it runs as a child and its exit code is returned when it ends. Returns
     * FAILURE when the console script (APP_PATH/../taphra) is not found.
     */
    private function restartWorker(string $queue, int $sleep, OutputInterface $output): int
    {
        $bin = defined('APP_PATH') ? APP_PATH . '/../taphra' : '';
        if ($bin === '' || !is_file($bin)) {
            $output->writeln('<error>Cannot restart: the console script was not found. Run php taphra queue:listen again.</error>');
            return Command::FAILURE;
        }
        $args = self::restartArguments($bin, $queue, $sleep);

        if (function_exists('pcntl_exec')) {
            pcntl_exec(PHP_BINARY, $args); // returns only when the exec failed
        }
        passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', array_map('escapeshellarg', $args)), $code);
        return $code === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Arguments for PHP that start the replacement listener: the console
     * script, queue:listen, the queue and --sleep. Nothing sends it to the
     * background or discards its output.
     *
     * @return list<string>
     */
    public static function restartArguments(string $script, string $queue, int $sleep): array
    {
        return [$script, 'queue:listen', $queue, '--sleep=' . $sleep];
    }
}
