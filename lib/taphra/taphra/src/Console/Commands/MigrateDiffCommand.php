<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\DatabaseConnection;

/**
 * `php taphra migrate:diff [connection]`
 *
 * Compares DataStore $dataDefinition declarations against the live DB schema.
 * Reports columns that exist in code but not in the DB, and vice versa.
 * Does NOT auto-migrate — report only.
 */
#[AsCommand(name: 'migrate:diff')]
class MigrateDiffCommand extends Command
{
    protected static $defaultName = 'migrate:diff';

    protected function configure(): void
    {
        $this
            ->setDescription('Diff DataStore definitions against the live database schema (report only)')
            ->addArgument('connection', InputArgument::OPTIONAL, 'Database connection key', 'app_master');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $connKey = $input->getArgument('connection');

        // Discover all DataStore classes in the app
        $datastores = $this->discoverDatastores();

        if (empty($datastores)) {
            $output->writeln('<comment>No DataStore classes with $dataDefinition found.</comment>');
            return Command::SUCCESS;
        }

        // Connect to the database
        try {
            $db = DatabaseConnection::load($connKey);
        } catch (\Throwable $e) {
            $output->writeln('<error>Cannot connect to "' . $connKey . '": ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $hasIssues = false;

        foreach ($datastores as $class => $info) {
            ['table' => $table, 'definition' => $def] = $info;

            if ($def === false || $def === null) {
                continue; // no definition declared — skip
            }

            // Fetch live columns
            try {
                $liveColumns = $this->fetchLiveColumns($db, $table);
            } catch (\Throwable $e) {
                $output->writeln("<comment>  $class ($table): table does not exist or cannot be read</comment>");
                $hasIssues = true;
                continue;
            }

            $defColumns = is_array($def) ? array_keys($def) : [];

            $inCodeNotDb = array_diff($defColumns, $liveColumns);
            $inDbNotCode = array_diff($liveColumns, $defColumns);

            if (empty($inCodeNotDb) && empty($inDbNotCode)) {
                $output->writeln("<info>✓  $class ($table) — in sync</info>");
                continue;
            }

            $hasIssues = true;
            $output->writeln("<comment>≠  $class ($table)</comment>");

            if (!empty($inCodeNotDb)) {
                $output->writeln('   <error>In code, missing from DB:</error> ' . implode(', ', $inCodeNotDb));
            }
            if (!empty($inDbNotCode)) {
                $output->writeln('   <comment>In DB, not in DataStore definition:</comment> ' . implode(', ', $inDbNotCode));
            }
        }

        if ($hasIssues) {
            $output->writeln('');
            $output->writeln('<comment>Tip: create a migration for any schema differences.</comment>');
            $output->writeln('  php taphra make:migration <description>');
        }

        return Command::SUCCESS;
    }

    /**
     * Find all DataStore subclasses that have $objectName and $dataDefinition set.
     */
    private function discoverDatastores(): array
    {
        $result = [];

        if (!defined('APP_PATH')) {
            return $result;
        }

        $dirs = [];
        foreach (['DataStores', 'Models'] as $sub) {
            $path = APP_PATH . DIRECTORY_SEPARATOR . $sub;
            if (is_dir($path)) {
                $dirs[] = $path;
            }
        }

        foreach ($dirs as $dir) {
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*.php') as $file) {
                require_once $file;
            }
        }

        foreach (get_declared_classes() as $class) {
            if (!is_subclass_of($class, \Taphra\DataStore::class)) {
                continue;
            }
            try {
                $ref = new \ReflectionClass($class);
                if ($ref->isAbstract()) {
                    continue;
                }
                $obj = $ref->newInstanceWithoutConstructor();
                $table = $obj->objectName ?? null;
                $def   = $obj->dataDefinition ?? false;

                if ($table) {
                    $result[$class] = ['table' => $table, 'definition' => $def];
                }
            } catch (\Throwable $e) {
                // skip classes that can't be reflected
            }
        }

        return $result;
    }

    private function fetchLiveColumns(mixed $db, string $table): array
    {
        $pdo = $db->getConnection();
        $stmt = $pdo->query("DESCRIBE `$table`");
        return array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'Field');
    }
}
