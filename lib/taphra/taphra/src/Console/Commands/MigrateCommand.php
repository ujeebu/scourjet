<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Migration;

/**
 * Modern migration commands:
 *   php taphra migrate           → migrate up (all pending)
 *   php taphra migrate:up [id]   → run up to specific id
 *   php taphra migrate:down [id] → rollback to id
 *   php taphra migrate:status    → show migration state
 *   php taphra migrate:reset     → run all down, then all up
 *
 * All delegate to Migration::console() for identical semantics.
 */
#[AsCommand(name: 'migrate')]
class MigrateCommand extends Command
{
    protected static $defaultName = 'migrate';

    /**
     * Declare the optional target id, the migrate:up alias and the --dry-run
     * option.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Run pending database migrations')
            ->setAliases(['migrate:up'])
            ->addArgument('id', InputArgument::OPTIONAL, 'Migration ID to migrate up to')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show which migrations would run without executing them');
    }

    /**
     * Run the pending migrations, up to the given id when one is given.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $args = ['up', $input->getArgument('id')];
        if ($input->getOption('dry-run')) {
            $args[] = '--dry-run';
        }
        return $this->runLegacy($args, $output);
    }

    /**
     * Run Migration::console() with $args (sub-command first; null and empty values
     * are dropped), print what it echoed and returned, and return FAILURE when it
     * throws an exception.
     */
    protected function runLegacy(array $args, OutputInterface $output): int
    {
        $args = array_values(array_filter($args, fn($v) => $v !== null && $v !== ''));

        ob_start();
        try {
            $result = Migration::console($args);
        } catch (\Exception $e) {
            ob_end_clean();
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $buffered = ob_get_clean();

        if ($buffered !== '') {
            $output->write($buffered);
        }
        if (is_string($result) && $result !== '') {
            $output->writeln($result);
        }

        return Command::SUCCESS;
    }
}
