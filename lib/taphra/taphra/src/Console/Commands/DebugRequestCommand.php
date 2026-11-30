<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra debug:request [--tail=1] [--log-file=path]`
 *
 * Dumps the last recorded request from the framework request log:
 * headers, body, matched route, controller, view vars, queries run.
 *
 * Requests are logged when APP_MODE=dev and the request log is enabled
 * in app.yml (logging.log_requests: true). The log file defaults to
 * APP_TMP_PATH/Log/requests.log (one JSON object per line).
 */
#[AsCommand(name: 'debug:request')]
class DebugRequestCommand extends Command
{
    protected static $defaultName = 'debug:request';

    /**
     * Declare the --tail (default 1), --log-file and --watch options.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Dump the last recorded HTTP request from the request log')
            ->addOption('tail',     't', InputOption::VALUE_OPTIONAL, 'Number of requests to show',       '1')
            ->addOption('log-file', 'l', InputOption::VALUE_OPTIONAL, 'Path to the request log file',     null)
            ->addOption('watch',    'w', InputOption::VALUE_NONE,      'Watch for new requests (like tail -f)');
    }

    /**
     * Print the last --tail entries of the request log (APP_TMP_PATH/Log/requests.log
     * unless --log-file is given), or with --watch print new entries as they
     * arrive. A missing or empty log is reported and still a success.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $logFile = $input->getOption('log-file');

        if ($logFile === null) {
            if (!defined('APP_TMP_PATH')) {
                $output->writeln('<error>APP_TMP_PATH is not defined.</error>');
                return Command::FAILURE;
            }
            $logFile = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'Log' . DIRECTORY_SEPARATOR . 'requests.log';
        }

        if (!file_exists($logFile)) {
            $output->writeln("<comment>No request log found at: $logFile</comment>");
            $output->writeln('Enable request logging in app.yml: <info>logging.log_requests: true</info>');
            return Command::SUCCESS;
        }

        $tail  = max(1, (int) $input->getOption('tail'));
        $watch = $input->getOption('watch');

        if ($watch) {
            $this->watchLog($logFile, $output);
            return Command::SUCCESS;
        }

        $entries = $this->readLastN($logFile, $tail);
        if (empty($entries)) {
            $output->writeln('<comment>Request log is empty.</comment>');
            return Command::SUCCESS;
        }

        foreach ($entries as $i => $entry) {
            $this->renderEntry($entry, $i + 1, count($entries), $output);
        }

        return Command::SUCCESS;
    }

    /**
     * Decode the last $n lines of the log as JSON. Lines that are not valid JSON
     * are dropped, so fewer than $n entries can come back.
     */
    private function readLastN(string $file, int $n): array
    {
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }
        $last = array_slice($lines, -$n);
        return array_filter(array_map(fn($l) => json_decode($l, true), $last));
    }

    /**
     * Print each entry appended to the log after the start, checking once a
     * second, until the process is stopped. A log that is truncated or rotated is
     * not detected.
     */
    private function watchLog(string $file, OutputInterface $output): void
    {
        $output->writeln("<info>Watching $file for new requests… (Ctrl+C to stop)</info>");
        $output->writeln('');

        $pos = filesize($file);

        while (true) {
            clearstatcache(true, $file);
            $size = filesize($file);

            if ($size > $pos) {
                $fh   = fopen($file, 'r');
                fseek($fh, $pos);
                while (($line = fgets($fh)) !== false) {
                    $entry = json_decode(trim($line), true);
                    if ($entry) {
                        $this->renderEntry($entry, 1, 1, $output);
                    }
                }
                fclose($fh);
                $pos = $size;
            }

            sleep(1);
        }
    }

    /**
     * Print one log entry: method, URI and time, then the route, controller,
     * headers, body and queries when present. $n and $total number the entry when
     * several are shown.
     */
    private function renderEntry(array $entry, int $n, int $total, OutputInterface $output): void
    {
        $sep = str_repeat('─', 60);
        $output->writeln("<comment>$sep</comment>");

        if ($total > 1) {
            $output->writeln("<comment>Request $n of $total</comment>");
        }

        $method = $entry['method'] ?? '?';
        $uri    = $entry['uri']    ?? '?';
        $time   = $entry['time']   ?? '?';
        $output->writeln("<info>$method $uri</info>  <comment>$time</comment>");

        if (!empty($entry['route'])) {
            $output->writeln('  Route:      ' . $entry['route']);
        }
        if (!empty($entry['controller'])) {
            $output->writeln('  Controller: ' . $entry['controller']);
        }

        if (!empty($entry['headers'])) {
            $output->writeln('');
            $output->writeln('<comment>Headers:</comment>');
            foreach ($entry['headers'] as $k => $v) {
                $output->writeln("  $k: $v");
            }
        }

        if (!empty($entry['body'])) {
            $output->writeln('');
            $output->writeln('<comment>Body:</comment>');
            $output->writeln('  ' . $entry['body']);
        }

        if (!empty($entry['queries'])) {
            $output->writeln('');
            $output->writeln('<comment>Queries (' . count($entry['queries']) . '):</comment>');
            foreach ($entry['queries'] as $q) {
                $output->writeln('  ' . $q);
            }
        }

        $output->writeln('');
    }
}
