<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Queue\Queue;
use Taphra\Config;

/**
 * `php taphra queue:work [queue] [--connection=default] [--sleep=3] [--tries=3] [--concurrency=1]`
 *
 * Process jobs from the queue continuously.
 *
 * ## Retry / backoff
 *
 * When a job throws or returns false, the worker re-enqueues it with
 * exponential backoff: wait 2^(attempt-1) × sleep seconds before requeue.
 * After --tries attempts the job is permanently deleted (dead-lettered).
 *
 * ## Concurrency
 *
 * --concurrency=N forks N-1 child worker processes (requires pcntl extension).
 * Each child handles the same queue independently. The parent process also
 * works; it waits for all children before exiting on SIGTERM.
 *
 * ## Redis queue (recommended)
 *
 * With the Redis driver, pull() uses BRPOP — zero polling, sub-millisecond
 * job pickup. The --sleep value is the BRPOP timeout; the worker wakes the
 * instant a job arrives, not on a polling interval.
 *
 * ## Graceful shutdown
 *
 * SIGTERM / SIGINT let the current job complete before the worker exits.
 */
#[AsCommand(name: 'queue:work')]
class QueueWorkCommand extends Command
{
    protected static $defaultName = 'queue:work';

    /** @var bool  Set to true by SIGTERM/SIGINT signal handlers. */
    private $shouldStop = false;

    /**
     * Declare the optional queue name and the --connection, --sleep, --tries and
     * --concurrency options.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Process queued jobs continuously')
            ->addArgument('queue', InputArgument::OPTIONAL, 'Queue channel name', null)
            ->addOption('connection',   null, InputOption::VALUE_OPTIONAL, 'Named connection from queue.yml',  'default')
            ->addOption('sleep',        null, InputOption::VALUE_OPTIONAL, 'Seconds to wait when queue is empty (also BRPOP timeout for Redis)', '3')
            ->addOption('tries',        null, InputOption::VALUE_OPTIONAL, 'Max attempts before permanently failing a job', '3')
            ->addOption('concurrency',  null, InputOption::VALUE_OPTIONAL, 'Number of parallel worker processes (requires pcntl)', '1');
    }

    /**
     * Work the queue (app.queue.defaultQueue by default) until SIGTERM or SIGINT.
     * With --concurrency=N and pcntl, N-1 child workers are forked first, and the
     * parent waits for them after its own loop ends. Returns FAILURE when a
     * worker could not connect to the queue (that worker stops at once) or a
     * child worker exited with an error.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $queueName   = $input->getArgument('queue')
            ?? Config::get('app.queue.defaultQueue', 'default');
        $connection  = (string) $input->getOption('connection');
        $sleep       = max(1, (int) $input->getOption('sleep'));
        $maxTries    = max(1, (int) $input->getOption('tries'));
        $concurrency = max(1, (int) $input->getOption('concurrency'));

        // ── Fork child workers ────────────────────────────────────────────────
        if ($concurrency > 1) {
            if (!function_exists('pcntl_fork')) {
                $output->writeln('<comment>pcntl extension not available; running with concurrency=1.</comment>');
                $concurrency = 1;
            } else {
                for ($i = 1; $i < $concurrency; $i++) {
                    $pid = pcntl_fork();
                    if ($pid === -1) {
                        $output->writeln('<error>pcntl_fork() failed for worker ' . $i . '</error>');
                        continue;
                    }
                    if ($pid === 0) {
                        // Child process — run the loop then exit.
                        $this->shouldStop = false;
                        $ok = $this->runLoop($queueName, $connection, $sleep, $maxTries, $output, $i);
                        exit($ok ? 0 : 1);
                    }
                }
            }
        }

        // Parent (or only process) runs worker 0.
        $ok = $this->runLoop($queueName, $connection, $sleep, $maxTries, $output, 0);

        // Parent waits for all children before returning.
        if ($concurrency > 1 && function_exists('pcntl_wait')) {
            while (pcntl_wait($status) > 0) {
                if (pcntl_wifexited($status) && pcntl_wexitstatus($status) !== 0) {
                    $ok = false;
                }
            }
        }

        return $ok ? Command::SUCCESS : Command::FAILURE;
    }

    // -------------------------------------------------------------------------
    // Worker loop
    // -------------------------------------------------------------------------

    /**
     * Pull and run jobs until SIGTERM or SIGINT, retrying failed jobs with
     * backoff up to $maxTries attempts.
     *
     * @param string          $queueName   Channel name (e.g. 'default', 'emails')
     * @param string          $connection  queue.yml connection name
     * @param int             $sleep       Seconds to wait / BRPOP timeout
     * @param int             $maxTries    Max attempts per job
     * @param OutputInterface $output
     * @param int             $workerId    0 = parent / only worker
     * @return bool  false when the queue connection could not be opened, true after a normal stop.
     */
    private function runLoop(
        string          $queueName,
        string          $connection,
        int             $sleep,
        int             $maxTries,
        OutputInterface $output,
        int             $workerId
    ): bool {
        // Register signal handlers in this process (child or parent).
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGTERM, function () { $this->shouldStop = true; });
            pcntl_signal(SIGINT,  function () { $this->shouldStop = true; });
        }

        $prefix = $workerId > 0 ? "[w{$workerId}] " : '';
        $output->writeln("<info>{$prefix}Worker started. Queue: {$queueName}, connection: {$connection}</info>");

        // Each worker process gets its own Queue connection.
        try {
            $queue = Queue::connection($connection);
        } catch (\Throwable $e) {
            $output->writeln("<error>{$prefix}Cannot connect to queue '{$connection}': " . $e->getMessage() . '</error>');
            return false;
        }

        // In-process attempt counter: jobId → attempt count.
        // Persists across re-queues within this worker's lifetime.
        $attempts = [];

        while (!$this->shouldStop) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }

            try {
                // pull() blocks up to $sleep seconds (BRPOP for Redis, poll for DB).
                $job = $queue->pull($queueName, $sleep);

                if (!$job) {
                    // Timeout with no jobs — loop and try again.
                    continue;
                }

                $jobId = (string) $job->getId();
                $msg   = Queue::decodeJob($job->getData());

                if (!is_array($msg) || !isset($msg['type']) || $msg['type'] !== 'job') {
                    $output->writeln("<comment>{$prefix}Skipping unrecognised job payload (id={$jobId}).</comment>");
                    $job->done();
                    continue;
                }

                if (!isset($msg['method'])) {
                    $output->writeln("<error>{$prefix}Job missing 'method' (id={$jobId}), deleting it.</error>");
                    $job->delete();
                    continue;
                }

                $attempts[$jobId] = ($attempts[$jobId] ?? 0) + 1;
                $attempt          = $attempts[$jobId];

                try {
                    $callable = Queue::resolveJobCallable($msg);
                } catch (\Throwable $e) {
                    $output->writeln("<error>{$prefix}Job refused (id={$jobId}): " . $e->getMessage() . ' Deleting.</error>');
                    $job->delete();
                    unset($attempts[$jobId]);
                    continue;
                }

                try {
                    $params = isset($msg['params']) && is_array($msg['params']) ? array_values($msg['params']) : [];
                    $result = call_user_func_array($callable, $params);

                    if ($result === false) {
                        throw new \RuntimeException('Job handler returned false.');
                    }

                    $job->done();
                    unset($attempts[$jobId]);
                    $output->writeln(
                        '[' . date('Y-m-d H:i:s') . "] {$prefix}Done: "
                        . ($msg['name'] ?? ($msg['class'] ?? '') . '::' . $msg['method'])
                    );

                } catch (\Throwable $e) {
                    if ($attempt < $maxTries) {
                        // Exponential backoff: 1s, 2s, 4s, 8s … capped at 60s.
                        $backoff = min((int) pow(2, $attempt - 1), 60);
                        $output->writeln(
                            '<comment>[' . date('Y-m-d H:i:s') . "] {$prefix}Failed "
                            . "(attempt {$attempt}/{$maxTries}, retry in {$backoff}s): "
                            . $e->getMessage() . '</comment>'
                        );
                        sleep($backoff);
                        $job->requeue();
                    } else {
                        $output->writeln(
                            '<error>[' . date('Y-m-d H:i:s') . "] {$prefix}Permanently failed "
                            . "after {$maxTries} attempts (id={$jobId}): "
                            . $e->getMessage() . '</error>'
                        );
                        $job->delete();
                        unset($attempts[$jobId]);
                    }
                }

            } catch (\Throwable $e) {
                $output->writeln('<error>[' . date('Y-m-d H:i:s') . "] {$prefix}Worker error: " . $e->getMessage() . '</error>');
                sleep($sleep);
            }
        }

        $output->writeln("<info>{$prefix}Worker stopped gracefully.</info>");
        return true;
    }
}
