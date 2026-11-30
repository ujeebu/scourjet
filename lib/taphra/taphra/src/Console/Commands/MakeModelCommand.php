<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:model <Name>`
 */
#[AsCommand(name: 'make:model')]
class MakeModelCommand extends Command
{
    protected static $defaultName = 'make:model';

    /**
     * Declare the name argument: the model class name.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new model stub')
            ->addArgument('name', InputArgument::REQUIRED, 'Model name');
    }

    /**
     * Write APP_MDL_PATH/<Name>.php, a class extending AppModel. Fails when
     * APP_MDL_PATH is not defined or the file exists; an invalid name returns
     * INVALID.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_MDL_PATH')) {
            $output->writeln('<error>APP_MDL_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name     = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
        $filename = APP_MDL_PATH . DIRECTORY_SEPARATOR . "{$name}.php";

        if (file_exists($filename)) {
            $output->writeln("<error>Model already exists: $filename</error>");
            return Command::FAILURE;
        }

        $ns     = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl = $ns ? "namespace {$ns}\\Models;\n\n" : '';

        $stub = <<<PHP
<?php
{$nsDecl}class {$name} extends AppModel {

  public function __construct() {
    // \$this->someDataStore = new {$name}DataStore();
  }
}
PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Model created:</info> $filename");

        return Command::SUCCESS;
    }
}
