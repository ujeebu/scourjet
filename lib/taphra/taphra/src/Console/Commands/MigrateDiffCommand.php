<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\DatabaseConnection;
use Taphra\SqlDatabaseConnection;

/**
 * `php taphra migrate:diff [connection]`
 *
 * Compares DataStore $dataDefinition declarations against the live DB schema,
 * each DataStore on its own $connection (MySQL, MariaDB, PostgreSQL or SQLite).
 * Reports columns that exist in code but not in the DB, and vice versa.
 * Does NOT auto-migrate: report only.
 */
#[AsCommand(name: 'migrate:diff')]
class MigrateDiffCommand extends Command
{
    protected static $defaultName = 'migrate:diff';

    /**
     * Declare the optional connection argument: when given, only the DataStores
     * on that connection are checked.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Diff DataStore definitions against the live database schema (report only)')
            ->addArgument('connection', InputArgument::OPTIONAL, 'Only check the DataStores on this connection (default: every DataStore, each on its own connection)');
    }

    /**
     * Compare the $dataDefinition columns of each DataStore in app/DataStores and
     * app/Models with its live table, read on the DataStore's own connection, and
     * print what differs. Report only: nothing is changed, and differences still
     * return SUCCESS. Returns FAILURE when a connection cannot be opened.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $only = (string) $input->getArgument('connection');

        // Discover all DataStore classes in the app
        $datastores = $this->discoverDatastores();
        if ($only !== '') {
            $datastores = array_filter($datastores, static fn (array $info): bool => $info['connection'] === $only);
        }

        if (empty($datastores)) {
            $output->writeln('<comment>No DataStore classes with $dataDefinition found'
                . ($only !== '' ? " on connection \"$only\"" : '') . '.</comment>');
            return Command::SUCCESS;
        }

        $hasIssues   = false;
        $failed      = false;
        $connections = []; // connection key => connection, or null when it could not be opened

        foreach ($datastores as $class => $info) {
            ['table' => $table, 'definition' => $def, 'connection' => $connKey] = $info;

            if ($def === false || $def === null) {
                continue; // no definition declared: skip
            }
            if ($connKey === '') {
                $output->writeln("<comment>  $class ($table): no \$connection declared</comment>");
                $hasIssues = true;
                continue;
            }

            if (!array_key_exists($connKey, $connections)) {
                try {
                    $connections[$connKey] = $this->connect($connKey);
                } catch (\Throwable $e) {
                    $output->writeln('<error>Cannot connect to "' . $connKey . '": ' . $e->getMessage() . '</error>');
                    $connections[$connKey] = null;
                    $failed = true;
                }
            }
            $db = $connections[$connKey];
            if ($db === null) {
                continue;
            }

            // Fetch live columns
            try {
                $liveColumns = $this->fetchLiveColumns($db, $table);
            } catch (\Throwable $e) {
                $output->writeln("<comment>  $class ($table on $connKey): table does not exist or cannot be read: " . $e->getMessage() . '</comment>');
                $hasIssues = true;
                continue;
            }

            $defColumns = is_array($def) ? array_keys($def) : [];

            $inCodeNotDb = array_diff($defColumns, $liveColumns);
            $inDbNotCode = array_diff($liveColumns, $defColumns);

            if (empty($inCodeNotDb) && empty($inDbNotCode)) {
                $output->writeln("<info>✓  $class ($table) : in sync</info>");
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

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Find all DataStore subclasses that have $objectName set, with their table,
     * $dataDefinition and $connection ('' when none is declared).
     *
     * @return array<string, array{table: string, definition: mixed, connection: string}>
     */
    protected function discoverDatastores(): array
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
                    $result[$class] = ['table' => (string) $table, 'definition' => $def, 'connection' => (string) $obj->connection];
                }
            } catch (\Throwable $e) {
                // skip classes that can't be reflected
            }
        }

        return $result;
    }

    /**
     * Open the named connection from databases.yml. Tests replace it.
     */
    protected function connect(string $connKey): DatabaseConnection
    {
        return DatabaseConnection::load($connKey);
    }

    /**
     * Column names of $table, read with the connection's getSchema(): MySQL,
     * MariaDB, PostgreSQL and SQLite. Throws for a missing table, another
     * driver, or a connection that is not a SQL one; the caller reports the
     * table as unreadable.
     *
     * @return list<string>
     */
    private function fetchLiveColumns(mixed $db, string $table): array
    {
        if (!$db instanceof SqlDatabaseConnection) {
            throw new \RuntimeException('not a SQL connection');
        }
        $schema = $db->getSchema($table);
        if (!is_array($schema)) {
            throw new \RuntimeException('no columns found');
        }
        return array_map('strval', array_keys($schema));
    }
}
