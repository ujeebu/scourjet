<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra make:handler <Name> [--query]`
 *
 * Generates a handler stub in app/Handlers/ (or app/QueryHandlers/ with --query).
 * Pair with `make:command` (or `make:query`) to generate the matching message object.
 */
#[AsCommand(name: 'make:handler')]
class MakeHandlerCommand extends Command
{
    protected static $defaultName = 'make:handler';

    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new command or query handler stub')
            ->addArgument('name', InputArgument::REQUIRED, 'Handler name without "Handler" suffix (e.g. RegisterUser)')
            ->addOption('query', null, InputOption::VALUE_NONE, 'Generate a query handler in app/QueryHandlers/ instead');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name    = ucfirst($input->getArgument('name'));
        $isQuery = (bool) $input->getOption('query');
        $subDir  = $isQuery ? 'QueryHandlers' : 'Handlers';
        $msgType = $isQuery ? 'Query' : 'Command';
        $dir     = APP_PATH . DIRECTORY_SEPARATOR . $subDir;

        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            $output->writeln("<error>Could not create directory: $dir</error>");
            return Command::FAILURE;
        }

        $filename = $dir . DIRECTORY_SEPARATOR . "{$name}Handler.php";

        if (file_exists($filename)) {
            $output->writeln("<error>File already exists: $filename</error>");
            return Command::FAILURE;
        }

        $ns        = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl    = $ns ? "namespace {$ns}\\{$subDir};\n\n" : '';
        $msgFqn    = $ns ? "{$ns}\\{$msgType}s\\{$name}{$msgType}" : "{$name}{$msgType}";
        // Namespace root of the message class (everything before its last segment),
        // used only in the illustrative constructor comment below.
        $msgNsRoot = $ns ? substr($msgFqn, 0, strrpos($msgFqn, '\\')) : '';

        $stub = <<<PHP
<?php
{$nsDecl}class {$name}Handler
{
    // Inject dependencies via the constructor — the bus uses the container.
    // public function __construct(private \\{$msgNsRoot}\\UserDataStore \$users) {}

    /**
     * Handle a {$name}{$msgType}.
     *
     * @param  \\{$msgFqn} \$command
     * @return mixed
     */
    public function handle(\\{$msgFqn} \$command): mixed
    {
        // TODO: implement
    }
}
PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Handler created:</info> $filename");

        return Command::SUCCESS;
    }
}
