<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra make:datastore <Name> [--connection=app_master] [--table=tablename]`
 */
#[AsCommand(name: 'make:datastore')]
class MakeDatastoreCommand extends Command
{
    protected static $defaultName = 'make:datastore';

    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new DataStore stub')
            ->addArgument('name', InputArgument::REQUIRED, 'DataStore name (without "DataStore" suffix)')
            ->addOption('connection', 'c', InputOption::VALUE_OPTIONAL, 'Database connection key', 'app_master')
            ->addOption('table', 't', InputOption::VALUE_OPTIONAL, 'Table/collection name', null);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name       = ucfirst($input->getArgument('name'));
        $conn       = $input->getOption('connection');
        $table      = $input->getOption('table') ?? strtolower($name) . 's';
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
