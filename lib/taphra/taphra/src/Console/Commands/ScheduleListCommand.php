<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Schedule;

/**
 * `php taphra schedule:list`
 *
 * Show all scheduled commands and their next run time.
 */
#[AsCommand(name: 'schedule:list')]
class ScheduleListCommand extends Command
{
    protected static $defaultName = 'schedule:list';

    protected function configure(): void
    {
        $this->setDescription('List all scheduled tasks and their next run time');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $schedule = Schedule::getInstance();
        $tasks = $schedule->getTasks();

        if (empty($tasks)) {
            $output->writeln('<comment>No scheduled tasks defined.</comment>');
            $output->writeln('Define tasks in app/Console/Kernel.php using the Schedule DSL.');
            return Command::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['Command / Callback', 'Expression', 'Next Run']);

        foreach ($tasks as $task) {
            $table->addRow([
                $task['name'],
                $task['expression'],
                $task['next'] ?? 'unknown',
            ]);
        }

        $table->render();

        return Command::SUCCESS;
    }
}
