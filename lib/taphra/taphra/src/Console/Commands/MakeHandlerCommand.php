<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:handler <Name> [--query]`
 *
 * Generates <Name>Handler in app/Handlers/, the handler CommandBus finds for
 * <Name>Command. With --query it generates <Name>QueryHandler in
 * app/QueryHandlers/, the handler QueryBus finds for <Name>Query once
 * setHandlerNamespace() names that folder's namespace.
 * Pair with `make:command` to generate the command object; a query object is
 * a plain class you write.
 */
#[AsCommand(name: 'make:handler')]
class MakeHandlerCommand extends Command
{
    protected static $defaultName = 'make:handler';

    /** App folder override (tests); null uses APP_PATH. */
    private ?string $appPathOverride;

    /**
     * Create the command. Tests pass $appPath to write into instead of APP_PATH.
     */
    public function __construct(?string $appPath = null)
    {
        $this->appPathOverride = $appPath;
        parent::__construct();
    }

    /**
     * Declare the name argument (without the Handler suffix) and the --query flag.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new command or query handler stub')
            ->addArgument('name', InputArgument::REQUIRED, 'Handler name without "Handler" suffix (e.g. RegisterUser)')
            ->addOption('query', null, InputOption::VALUE_NONE, 'Generate a query handler (<Name>QueryHandler) in app/QueryHandlers/ instead');
    }

    /**
     * Write app/Handlers/<Name>Handler.php, whose handle() takes a <Name>Command,
     * or with --query app/QueryHandlers/<Name>QueryHandler.php, whose handle()
     * takes a <Name>Query, and print the setHandlerNamespace() call that lets
     * the bus find it. Fails when the file exists; an invalid name returns
     * INVALID.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $appPath = $this->appPathOverride ?? (defined('APP_PATH') ? (string) APP_PATH : null);
        if ($appPath === null) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name    = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
        $isQuery = (bool) $input->getOption('query');
        $subDir  = $isQuery ? 'QueryHandlers' : 'Handlers';
        $msgType = $isQuery ? 'Query' : 'Command';
        // The names the buses look for: RegisterUserCommand -> RegisterUserHandler,
        // GetUserQuery -> GetUserQueryHandler.
        $class   = $name . ($isQuery ? 'QueryHandler' : 'Handler');
        $dir     = $appPath . DIRECTORY_SEPARATOR . $subDir;

        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            $output->writeln("<error>Could not create directory: $dir</error>");
            return Command::FAILURE;
        }

        $filename = $dir . DIRECTORY_SEPARATOR . "{$class}.php";

        if (file_exists($filename)) {
            $output->writeln("<error>File already exists: $filename</error>");
            return Command::FAILURE;
        }

        $ns        = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl    = $ns ? "namespace {$ns}\\{$subDir};\n\n" : '';
        $msgDir    = $isQuery ? 'Queries' : 'Commands';
        $msgFqn    = $ns ? "{$ns}\\{$msgDir}\\{$name}{$msgType}" : "{$name}{$msgType}";
        $dsFqn     = $ns ? "{$ns}\\DataStores\\UserDataStore" : 'UserDataStore';

        $stub = <<<PHP
<?php
{$nsDecl}class {$class}
{
    // Inject dependencies via the constructor; the bus uses the container.
    // public function __construct(private \\{$dsFqn} \$users) {}

    /**
     * Handle a {$name}{$msgType}.
     *
     * @param  \\{$msgFqn} \$command
     * @return mixed
     */
    public function handle(\\{$msgFqn} \$command): mixed
    {
        // TODO: implement
        return null;
    }
}

PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Handler created:</info> $filename");
        $handlerNs = $ns ? "{$ns}\\{$subDir}" : '';
        $output->writeln('Let the bus find it by name:  <comment>$bus->setHandlerNamespace(' . var_export($handlerNs, true) . ');</comment>');

        return Command::SUCCESS;
    }
}
