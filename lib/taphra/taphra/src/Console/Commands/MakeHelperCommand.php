<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra make:helper <Name>`
 */
#[AsCommand(name: 'make:helper')]
class MakeHelperCommand extends Command
{
    protected static $defaultName = 'make:helper';

    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new ViewHelper stub')
            ->addArgument('name', InputArgument::REQUIRED, 'Helper name (without "Helper" suffix)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name        = ucfirst($input->getArgument('name'));
        $helperPath  = APP_PATH . DIRECTORY_SEPARATOR . 'Helpers';
        $filename    = $helperPath . DIRECTORY_SEPARATOR . "{$name}Helper.php";

        if (!is_dir($helperPath)) {
            mkdir($helperPath, 0755, true);
        }

        if (file_exists($filename)) {
            $output->writeln("<error>Helper already exists: $filename</error>");
            return Command::FAILURE;
        }

        $appHandle = defined('APP_HANDLE') ? ucfirst(strtolower(APP_HANDLE)) : 'App';
        $parent    = $appHandle . 'Helper';
        $ns        = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl    = $ns ? "namespace {$ns}\\Helpers;\n\n" : '';

        $stub = <<<PHP
<?php
{$nsDecl}class {$name}Helper extends $parent {

}
PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Helper created:</info> $filename");

        return Command::SUCCESS;
    }
}
