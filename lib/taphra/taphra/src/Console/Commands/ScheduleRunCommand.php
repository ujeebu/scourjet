<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Schedule;

/**
 * `php taphra schedule:run`
 *
 * Runs all due scheduled tasks. Intended as a cron entry:
 *   * * * * * php taphra schedule:run >> /dev/null 2>&1
 */
#[AsCommand(name: 'schedule:run')]
class ScheduleRunCommand extends Command
{
    protected static $defaultName = 'schedule:run';

    protected function configure(): void
    {
        $this->setDescription('Run all scheduled tasks that are due');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $schedule = Schedule::getInstance();
        $ran = $schedule->runDue($output);

        if ($ran === 0) {
            $output->writeln('<comment>No scheduled tasks were due.</comment>');
        } else {
            $output->writeln("<info>$ran task(s) ran.</info>");
        }

        return Command::SUCCESS;
    }
}
