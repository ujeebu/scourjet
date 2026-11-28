<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * BC wrapper: `php taphra utils <subcommand> [args]`
 */
#[AsCommand(name: 'utils')]
class LegacyUtilsCommand extends Command
{
    protected static $defaultName = 'utils';

    protected function configure(): void
    {
        $this
            ->setDescription('Framework utilities (legacy dispatcher)')
            ->setHelp('Usage: php taphra utils <app|datastore|model|controller|console|clearcache|prepare> [args]')
            ->addArgument('subcommand', InputArgument::OPTIONAL, 'Subcommand', '')
            ->addArgument('args', InputArgument::IS_ARRAY, 'Additional arguments');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $args = array_filter(
            array_merge(
                [$input->getArgument('subcommand')],
                (array) $input->getArgument('args')
            ),
            fn($v) => $v !== ''
        );

        require_once __DIR__ . '/../../Deprecated/Utils.php';
        ob_start();
        try {
            $result = \Taphra\Utils::console(array_values($args));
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
