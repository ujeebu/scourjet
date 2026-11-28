<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * BC wrapper: `php taphra update`
 */
class LegacyUpdateCommand extends Command
{
    protected static $defaultName = 'update';

    protected function configure(): void
    {
        $this
            ->setDescription('Update the Taphra framework (legacy dispatcher)')
            ->addArgument('args', InputArgument::IS_ARRAY, 'Additional arguments');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $args = (array) $input->getArgument('args');

        ob_start();
        try {
            $result = \Update::console(array_values($args));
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
