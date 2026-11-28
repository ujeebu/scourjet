<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra make:console <Name>`
 *
 * Generates both a Taphra\Console\Command subclass (modern) in app/Console/
 * and a legacy ConsoleController stub in app/Controllers/ for BC.
 */
#[AsCommand(name: 'make:console')]
class MakeConsoleCommand extends Command
{
    protected static $defaultName = 'make:console';

    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new console command stub (app/Console/)')
            ->addArgument('name', InputArgument::REQUIRED, 'Command class name');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name      = ucfirst($input->getArgument('name'));
        $consolePath = APP_PATH . DIRECTORY_SEPARATOR . 'Console';
        $filename  = $consolePath . DIRECTORY_SEPARATOR . "{$name}Command.php";

        if (!is_dir($consolePath)) {
            mkdir($consolePath, 0755, true);
        }

        if (file_exists($filename)) {
            $output->writeln("<error>Command already exists: $filename</error>");
            return Command::FAILURE;
        }

        $cmdName = strtolower(preg_replace('/([A-Z])/', '-$1', lcfirst($name)));
        $ns      = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl  = $ns ? "namespace {$ns}\\Console;\n\n" : '';

        $stub = <<<PHP
<?php
{$nsDecl}use Taphra\Console\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class {$name}Command extends Command {

  protected static \$defaultName = 'app:$cmdName';

  protected function configure(): void {
    \$this->setDescription('Describe your command here');
  }

  protected function handle(): int {
    \$this->info('Hello from {$name}Command!');
    return 0;
  }
}
PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Console command created:</info> $filename");
        $output->writeln("Run it with: <comment>php taphra app:$cmdName</comment>");

        return Command::SUCCESS;
    }
}
