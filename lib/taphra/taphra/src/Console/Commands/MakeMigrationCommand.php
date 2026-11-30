<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Migration;

/**
 * `php taphra make:migration <description>`
 *
 * Wraps `migration create` with a friendlier interface.
 */
#[AsCommand(name: 'make:migration')]
class MakeMigrationCommand extends Command
{
    protected static $defaultName = 'make:migration';

    /**
     * Declare the description words, which become the migration class name.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Create a new migration file')
            ->addArgument('description', InputArgument::IS_ARRAY, 'Migration description (becomes the class name)', []);
    }

    /**
     * Create a migration file with Migration::console() ('create' plus the
     * description) and print its output. Fails when no description is given or
     * the call throws an exception.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $description = $input->getArgument('description');

        if (empty($description)) {
            $output->writeln('<error>Please provide a migration description.</error>');
            $output->writeln('Example: php taphra make:migration create users table');
            return Command::FAILURE;
        }

        // Delegate to Migration::console(['create', ...description])
        $args = array_merge(['create'], $description);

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
