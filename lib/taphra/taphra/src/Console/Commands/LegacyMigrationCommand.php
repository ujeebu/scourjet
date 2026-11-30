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
 * BC wrapper: `php taphra migration <subcommand> [args]`
 *
 * Delegates to the existing Migration::console() so all original
 * behaviour is preserved exactly.
 */
#[AsCommand(name: 'migration')]
class LegacyMigrationCommand extends Command
{
    protected static $defaultName = 'migration';

    /**
     * Declare the sub-command, its arguments and the --dry-run option.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Run database migrations (legacy dispatcher)')
            ->setHelp('Usage: php taphra migration <up|down|create|state> [args]')
            ->addArgument('subcommand', InputArgument::OPTIONAL, 'Subcommand (up, down, create, state)', '')
            ->addArgument('args', InputArgument::IS_ARRAY, 'Additional arguments')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show which migrations would run without executing them');
    }

    /**
     * Pass the sub-command and its arguments to Migration::console() and print what
     * it echoed and returned. Returns FAILURE only when it throws an exception.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $args = array_filter(
            array_merge(
                [$input->getArgument('subcommand')],
                (array) $input->getArgument('args')
            ),
            fn($v) => $v !== ''
        );

        if ($input->getOption('dry-run')) {
            $args[] = '--dry-run';
        }

        ob_start();
        try {
            $result = Migration::console(array_values($args));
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
