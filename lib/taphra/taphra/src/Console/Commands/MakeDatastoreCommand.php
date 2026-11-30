<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:datastore <Name> [--connection=app_master] [--table=tablename]`
 */
#[AsCommand(name: 'make:datastore')]
class MakeDatastoreCommand extends Command
{
    protected static $defaultName = 'make:datastore';

    /**
     * Declare the name argument and the --connection (default app_master) and
     * --table options.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new DataStore stub')
            ->addArgument('name', InputArgument::REQUIRED, 'DataStore name (without "DataStore" suffix)')
            ->addOption('connection', 'c', InputOption::VALUE_OPTIONAL, 'Database connection key', 'app_master')
            ->addOption('table', 't', InputOption::VALUE_OPTIONAL, 'Table/collection name', null);
    }

    /**
     * Write app/DataStores/<Name>DataStore.php, extending AppDataStore. The table
     * defaults to the lowercase name plus "s". Returns INVALID for a bad name,
     * table or connection, and fails when the file already exists.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name       = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
        $conn       = $input->getOption('connection');
        $table      = $input->getOption('table') ?? strtolower($name) . 's';
        if (!GeneratorInput::isTable((string) $table)) {
            $output->writeln(GeneratorInput::valueError('table name', (string) $table, '--table=blog_posts'));
            return Command::INVALID;
        }
        if (!GeneratorInput::isConnection((string) $conn)) {
            $output->writeln(GeneratorInput::valueError('connection name', (string) $conn, '--connection=app_master'));
            return Command::INVALID;
        }
        $dsPath     = APP_PATH . DIRECTORY_SEPARATOR . 'DataStores';
        $filename   = $dsPath . DIRECTORY_SEPARATOR . "{$name}DataStore.php";

        if (!is_dir($dsPath)) {
            mkdir($dsPath, 0755, true);
        }

        if (file_exists($filename)) {
            $output->writeln("<error>DataStore already exists: $filename</error>");
            return Command::FAILURE;
        }

        $ns     = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl = $ns ? "namespace {$ns}\\DataStores;\n\n" : '';

        $stub = <<<PHP
<?php
{$nsDecl}class {$name}DataStore extends AppDataStore {

  var \$connection    = '$conn';
  var \$objectName   = '$table';
  var \$dataDefinition = false;

  // Optional: declare casts
  protected \$casts = [
    // 'is_active' => 'bool',
    // 'settings'  => 'json',
  ];
}
PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>DataStore created:</info> $filename");

        return Command::SUCCESS;
    }
}
