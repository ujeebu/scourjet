<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:console <Name>`
 *
 * Generates a Taphra\Console\Command subclass in app/Console/.
 */
#[AsCommand(name: 'make:console')]
class MakeConsoleCommand extends Command
{
    protected static $defaultName = 'make:console';

    /**
     * Declare the name argument: the class name, without the Command suffix.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new console command stub (app/Console/)')
            ->addArgument('name', InputArgument::REQUIRED, 'Command class name');
    }

    /**
     * Write app/Console/<Name>Command.php, a Taphra\Console\Command named
     * app:<kebab-name> (SendEmails gives app:send-emails). The application finds it
     * there on the next run. Fails when the file already exists.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name      = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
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
{$nsDecl}use Symfony\Component\Console\Attribute\AsCommand;
use Taphra\Console\Command;

#[AsCommand(name: 'app:$cmdName', description: 'Describe your command here')]
class {$name}Command extends Command {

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
