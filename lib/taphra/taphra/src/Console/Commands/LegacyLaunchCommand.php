<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * BC wrapper: `php taphra launch <controller> [<action>] [args]`
 */
#[AsCommand(name: 'launch')]
class LegacyLaunchCommand extends Command
{
    protected static $defaultName = 'launch';

    protected function configure(): void
    {
        $this
            ->setDescription('Run a console controller action (legacy dispatcher)')
            ->setHelp('Usage: php taphra launch <controller> <action> [args]')
            ->addArgument('controller', InputArgument::OPTIONAL, 'Controller name', '')
            ->addArgument('args', InputArgument::IS_ARRAY, 'Additional arguments')
            ->addOption('withstats', null, InputOption::VALUE_NONE, 'Output execution stats JSON at the end');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $args = array_filter(
            array_merge(
                [$input->getArgument('controller')],
                (array) $input->getArgument('args')
            ),
            fn($v) => $v !== ''
        );

        if ($input->getOption('withstats')) {
            $args[] = '--withstats';
        }

        require_once __DIR__ . '/../../Deprecated/Launch.php';
        ob_start();
        try {
            $result = \Taphra\Launch::console(array_values($args));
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
