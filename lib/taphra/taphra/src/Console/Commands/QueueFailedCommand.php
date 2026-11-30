<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra queue:failed`
 *
 * Lists failed jobs. Currently a stub — full implementation requires
 * a failed_jobs table (created via migrate) and Queue integration.
 */
#[AsCommand(name: 'queue:failed')]
class QueueFailedCommand extends Command
{
    protected static $defaultName = 'queue:failed';

    /**
     * Set the command description.
     */
    protected function configure(): void
    {
        $this->setDescription('List failed queue jobs');
    }

    /**
     * Listing failed jobs is not implemented: this only prints how to create a
     * failed_jobs table, and always succeeds.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('<comment>Failed jobs list requires a failed_jobs table.</comment>');
        $output->writeln('Run <info>php taphra make:migration create_failed_jobs_table</info> to create it.');

        return Command::SUCCESS;
    }
}
