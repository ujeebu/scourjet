<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:command <Name>`
 *
 * Generates a command object stub in app/Commands/.
 * Pair with `make:handler` to generate the matching handler.
 */
#[AsCommand(name: 'make:command')]
class MakeCommandCommand extends Command
{
    protected static $defaultName = 'make:command';

    /**
     * Declare the name argument: the command name, without the Command suffix.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new bus command object stub')
            ->addArgument('name', InputArgument::REQUIRED, 'Command name without "Command" suffix (e.g. RegisterUser)');
    }

    /**
     * Write app/Commands/<Name>Command.php, an empty value object for the command
     * bus, and suggest make:handler for its handler. Fails when the file exists;
     * an invalid name returns INVALID.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
        $dir  = APP_PATH . DIRECTORY_SEPARATOR . 'Commands';

        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            $output->writeln("<error>Could not create directory: $dir</error>");
            return Command::FAILURE;
        }

        $filename = $dir . DIRECTORY_SEPARATOR . "{$name}Command.php";

        if (file_exists($filename)) {
            $output->writeln("<error>File already exists: $filename</error>");
            return Command::FAILURE;
        }

        $ns     = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl = $ns ? "namespace {$ns}\\Commands;\n\n" : '';

        $stub = <<<PHP
<?php
{$nsDecl}/**
 * {$name}Command: intent to perform the "{$name}" action.
 *
 * Carry only the data the handler needs; keep it as a plain value object
 * (public readonly properties, no business logic).
 */
class {$name}Command
{
    public function __construct(
        // public readonly string \$example,
    ) {}
}
PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Command created:</info> $filename");
        $output->writeln("Run <comment>php taphra make:handler {$name}</comment> to generate the matching handler.");

        return Command::SUCCESS;
    }
}
