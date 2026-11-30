<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Schedule;

/**
 * `php taphra schedule:run`
 *
 * Runs all due scheduled tasks. Intended as a cron entry:
 *   * * * * * php taphra schedule:run >> /dev/null 2>&1
 *
 * A failing task does not stop the others; the command lists the failed
 * tasks at the end and exits with 1.
 */
#[AsCommand(name: 'schedule:run')]
class ScheduleRunCommand extends Command
{
    protected static $defaultName = 'schedule:run';

    /**
     * Set the command description.
     */
    protected function configure(): void
    {
        $this->setDescription('Run all scheduled tasks that are due');
    }

    /**
     * Run every task that is due now, then list the ones that failed. A failing
     * task does not stop the others; the command returns FAILURE when any failed.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $schedule = Schedule::getInstance();
        $ran = $schedule->runDue($output);
        $failures = $schedule->getFailures();

        if ($ran === 0) {
            $output->writeln('<comment>No scheduled tasks were due.</comment>');
        } else {
            $output->writeln("<info>$ran task(s) ran.</info>");
        }

        if ($failures !== []) {
            $output->writeln(sprintf('<error>%d of %d task(s) failed:</error>', count($failures), $ran));
            foreach ($failures as $failure) {
                $output->writeln('  ' . OutputFormatter::escape($failure['task'] . ': ' . $failure['message']));
            }
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
