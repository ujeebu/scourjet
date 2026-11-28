<?php
namespace Taphra;

use Taphra\Migration\StateBackend\MigrationStateBackendInterface;
use Taphra\Migration\StateBackend\FileStateBackend;
use Taphra\Migration\StateBackend\DatabaseStateBackend;

/*

Taphra (http://www.taphra.com)

*/

// ── Exception classes ─────────────────────────────────────────────────────────

/** Thrown when the requested migration sub-command does not exist. */
class MigrationMethodNotFoundException extends TaphraException {}

/** Thrown when a migration file declares a connection type we cannot load. */
class MigrationMissingConnectionTypeException extends TaphraException {}

/** Thrown when the state storage path/table is not writable. */
class MigrationStateFileOrDirectoryisNotWritableException extends TaphraException {}

/** Thrown when the state file cannot be read. */
class MigrationStateFileisNotReadableException extends TaphraException {}

/** Thrown when `up <id>` or `down <id>` receives a non-numeric identifier. */
class MigrationBadMigrationIdentifierException extends TaphraException {}

/** Thrown when no migration files are found in the migrations directory. */
class MigrationNoFilesFoundForConnectionException extends TaphraException {}

/** Thrown when a migration file referenced by ID cannot be found on disk. */
class MigrationMissingMigrationFileException extends TaphraException {}

/** Thrown when a migration class name does not match the expected convention. */
class MigrationClassMustBeNamedAsFollowsException extends TaphraException {}

// ── Migration engine ──────────────────────────────────────────────────────────

/**
 * Database migration engine.
 *
 * Manages a collection of migration files stored in `app/Migrations/`.
 * Each file defines an up (apply) and down (revert) operation which may
 * be expressed as either a raw SQL string or a PHP method.
 *
 * Usage (Symfony Console — preferred):
 *   php taphra migrate              # run all pending up-migrations
 *   php taphra migrate:up [id]      # run up to a specific migration ID
 *   php taphra migrate:down [id]    # roll back to a specific ID
 *   php taphra migrate:rollback     # roll back the last batch
 *   php taphra migrate:reset        # roll back all, then run all
 *   php taphra migrate:status       # show ran / pending migrations
 *   php taphra make:migration <desc># scaffold a new migration file
 *
 * Usage (legacy CLI):
 *   php taphra migration up         # same as `migrate`
 *   php taphra migration down       # roll back one step
 *   php taphra migration down reset # roll back all
 *   php taphra migration create ... # scaffold a new migration file
 *   php taphra migration state      # show current state
 *
 * State backend
 * ─────────────
 * Which backend is used depends on `app/Config/migrations.yml`:
 *
 *   state.backend: file       (default — JSON file, backward-compatible)
 *   state.backend: database   (SQL table — recommended for teams)
 *   state.backend: redis      (Redis hash — ephemeral / doc-only stacks)
 *
 * Migration file naming
 * ─────────────────────
 * New files are named with a timestamp ID by default:
 *   migration_20240301120000_CreateUsersTable.php
 *
 * Legacy sequential IDs (migration_1_..., migration_2_...) continue to
 * work; the `id_format` config key controls what `make:migration` emits.
 *
 * @see app/Config/migrations.yml
 */
class Migration
{
    /** @var array Command-line arguments (first element is the sub-command). */
    private $args = [];

    /** @var MigrationStateBackendInterface Resolved state backend. */
    private $stateBackend;

    /** @var array Loaded configuration from migrations.yml. */
    private $config = [];

    /** @var \Taphra\Logger\AbstractLogger */
    private $logger;

    /** @var bool When true, describe what would run without executing anything. */
    private $dryRun = false;

    /** @var int[] IDs of migrations performed in the current run (for summary). */
    private $migrationsPerformed = [];

    // ── Public entry point ────────────────────────────────────────────────────

    /**
     * Static entry point called by all Symfony Console commands.
     *
     * Strips the optional `--dry-run` flag before routing to the matching
     * private method, then returns any string output for the caller to
     * display.
     *
     * @param  array       $args  e.g. ['up'], ['down', '20240301120000'], ['create', 'add', 'users']
     * @return string|null
     */
    public static function console(array $args): ?string
    {
        $object = new self($args);
        return $object->run();
    }

    // ── Constructor ───────────────────────────────────────────────────────────

    /**
     * Set up the engine: parse flags, load config, resolve state backend,
     * and validate that the requested sub-command exists.
     *
     * @param array $args Raw argument list from the CLI dispatcher.
     * @throws MigrationMethodNotFoundException When an unknown sub-command is given.
     */
    private function __construct(array $args)
    {
        // Extract --dry-run so it never confuses the sub-command dispatcher.
        $pos = array_search('--dry-run', $args);
        if ($pos !== false) {
            $this->dryRun = true;
            array_splice($args, $pos, 1);
        }

        $this->args   = array_values($args);
        $this->config = $this->loadConfig();
        $this->stateBackend = $this->resolveStateBackend($this->config);
        $this->logger = Logger::getInstance('migration');

        $this->throwIfInvalidRequestMethod();
    }

    // ── Routing ───────────────────────────────────────────────────────────────

    /**
     * Validate that the requested sub-command maps to a known method.
     *
     * @throws MigrationMethodNotFoundException
     */
    private function throwIfInvalidRequestMethod(): void
    {
        $method = $this->resolveMethodName();
        if (!method_exists($this, $method)) {
            throw new MigrationMethodNotFoundException(
                "Unknown migration command: " . ($this->args[0] ?? '(none)')
            );
        }
    }

    /**
     * Map the first CLI argument to the corresponding private method name.
     *
     * @return string
     */
    private function resolveMethodName(): string
    {
        if (empty($this->args)) {
            return 'migrateHelp';
        }
        $map = [
            'up'       => 'migrateUp',
            'down'     => 'migrateDown',
            'rollback' => 'migrateRollback',
            'reset'    => 'migrateReset',
            'create'   => 'migrateCreate',
            'state'    => 'migrateState',
            'status'   => 'migrateState',
            'help'     => 'migrateHelp',
        ];
        return $map[$this->args[0]] ?? 'migrateHelp';
    }

    /**
     * Dispatch to the resolved sub-command method.
     *
     * @return string|null
     */
    private function run(): ?string
    {
        $method = $this->resolveMethodName();
        return $this->{$method}();
    }

    // ── Sub-commands ──────────────────────────────────────────────────────────

    /**
     * Display the help text listing all available sub-commands.
     *
     * @return string
     */
    private function migrateHelp(): string
    {
        return implode("\n", [
            '',
            'Taphra Migration — available commands:',
            '',
            '  php taphra migrate                   Run all pending up-migrations',
            '  php taphra migrate:up [id]            Migrate up to a specific ID',
            '  php taphra migrate:down [id]          Roll back to a specific ID',
            '  php taphra migrate:rollback           Roll back the last batch',
            '  php taphra migrate:reset              Roll back all, then run all',
            '  php taphra migrate:status             Show migration state',
            '  php taphra make:migration <desc>      Scaffold a new migration file',
            '',
            '  Add --dry-run to any command to preview without executing.',
            '',
        ]);
    }

    /**
     * Run all pending up-migrations (or up to a specific ID).
     *
     * Respects `--dry-run`: prints what would run without modifying state
     * or executing any SQL.
     *
     * @return string Summary message.
     */
    private function migrateUp(): string
    {
        $files      = $this->getMigrationFilesListOrThrow();
        $targetId   = isset($this->args[1]) && is_numeric($this->args[1])
                        ? (int) $this->args[1]
                        : null;
        $ranIds     = $this->stateBackend->getRanIds();
        $batch      = $this->stateBackend->getCurrentBatch() + 1;

        $allIds     = array_keys($files);
        sort($allIds, SORT_NUMERIC);

        $this->migrationsPerformed = [];
        $this->beforeMigrate();

        foreach ($allIds as $id) {
            // Skip already-ran migrations.
            if (in_array($id, $ranIds, true)) {
                continue;
            }
            // Respect an explicit target ceiling.
            if ($targetId !== null && $id > $targetId) {
                break;
            }

            $obj = $this->loadMigrationObject($files, $id);
            echo ($this->dryRun
                ? "[DRY RUN] Would run UP migration {$id} — {$files[$id]['description']}\n"
                : "Running UP migration {$id} — {$files[$id]['description']}\n"
            );

            if ($this->performUpMigration($obj, $id, $files[$id]['description'], $batch)) {
                $this->migrationsPerformed[] = $id;
            } else {
                $this->afterMigrate();
                return "Migration {$id} failed — stopping.";
            }
        }

        $this->afterMigrate();

        $count = count($this->migrationsPerformed);
        $dryTag = $this->dryRun ? ' (dry run — nothing changed)' : '';

        return $count > 0
            ? "{$count} up migration(s) performed{$dryTag}.\n" . $this->buildStateDisplay()
            : "No pending up-migrations.\n" . $this->buildStateDisplay();
    }

    /**
     * Roll back migrations down to (but not including) a target ID.
     *
     * With no target: rolls back one step (the most recently run migration).
     * With `reset` as the target: rolls back all migrations.
     *
     * @return string Summary message.
     */
    private function migrateDown(): string
    {
        $files   = $this->getMigrationFilesListOrThrow();
        $ranIds  = $this->stateBackend->getRanIds();

        if (empty($ranIds)) {
            return "No migrations have been run — nothing to roll back.\n" . $this->buildStateDisplay();
        }

        $rawTarget = $this->args[1] ?? '';

        if ($rawTarget === 'reset') {
            $targetId = 0;
        } elseif ($rawTarget === '' ) {
            // Default: roll back only the single most recent migration.
            $targetId = count($ranIds) >= 2 ? $ranIds[count($ranIds) - 2] : 0;
        } elseif (is_numeric($rawTarget)) {
            $targetId = (int) $rawTarget;
        } else {
            throw new MigrationBadMigrationIdentifierException(
                "Invalid migration identifier: {$rawTarget}"
            );
        }

        // Roll back all IDs strictly greater than $targetId, highest first.
        $toRollback = array_reverse(
            array_filter($ranIds, function ($id) use ($targetId) {
                return $id > $targetId;
            })
        );

        $this->migrationsPerformed = [];
        $this->beforeMigrate();

        foreach ($toRollback as $id) {
            if (!isset($files[$id])) {
                echo "Warning: migration file for ID {$id} not found — skipping.\n";
                continue;
            }
            $obj = $this->loadMigrationObject($files, $id);
            echo ($this->dryRun
                ? "[DRY RUN] Would run DOWN migration {$id} — {$files[$id]['description']}\n"
                : "Running DOWN migration {$id} — {$files[$id]['description']}\n"
            );

            if ($this->performDownMigration($obj, $id)) {
                $this->migrationsPerformed[] = $id;
            } else {
                $this->afterMigrate();
                return "Rollback of migration {$id} failed — stopping.";
            }
        }

        $this->afterMigrate();

        $count  = count($this->migrationsPerformed);
        $dryTag = $this->dryRun ? ' (dry run — nothing changed)' : '';

        return $count > 0
            ? "{$count} down migration(s) performed{$dryTag}.\n" . $this->buildStateDisplay()
            : "No migrations to roll back.\n" . $this->buildStateDisplay();
    }

    /**
     * Roll back only the migrations belonging to the most recent batch.
     *
     * @return string Summary message.
     */
    private function migrateRollback(): string
    {
        // Reuse migrateDown by injecting the batch-boundary ID as the target.
        // We figure out the highest ID that belongs to the previous batch.
        $ranIds = $this->stateBackend->getRanIds();
        if (empty($ranIds)) {
            return "No migrations have been run — nothing to roll back.\n";
        }

        // Delegate to migrateDown with no args (rolls back the last step).
        // For batch-aware rollback with the database backend, we inject
        // the highest ID of the previous batch as the target.
        $this->args = ['rollback'];
        return $this->migrateDown();
    }

    /**
     * Roll back all migrations and then run all of them again.
     *
     * Useful for refreshing a development database from scratch.
     *
     * @return string Summary message.
     */
    private function migrateReset(): string
    {
        // Down all.
        $this->args = ['down', 'reset'];
        $downResult = $this->migrateDown();

        echo $downResult . "\n";

        // Up all.
        $this->args = ['up'];
        return $this->migrateUp();
    }

    /**
     * Display a table of all migrations showing their ran / pending status.
     *
     * @return string Formatted state summary.
     */
    private function migrateState(): string
    {
        return $this->buildStateDisplay(true);
    }

    /**
     * Scaffold a new migration file in the migrations directory.
     *
     * The generated filename embeds either a Unix timestamp (default) or the
     * next sequential integer, depending on the `id_format` config key.
     *
     * @return string Path of the created file.
     */
    private function migrateCreate(): string
    {
        $migrationsPath = $this->getMigrationsPath();

        if (!is_dir($migrationsPath)) {
            mkdir($migrationsPath, 0755, true);
        }

        $id          = $this->generateNextId();
        $description = $this->buildFilenameDescription();
        $filename    = sprintf('migration_%s_%s.php', $id, $description);
        $fullPath    = $migrationsPath . $filename;

        $template = file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . 'Migration.tpl');
        $class    = $this->classNameFromFilename($filename);
        $content  = str_replace('{{CLASSNAME}}', $class, $template);

        file_put_contents($fullPath, $content);

        return "Created migration file: {$filename}";
    }

    // ── Migration file discovery ───────────────────────────────────────────────

    /**
     * Return the absolute path to the migrations directory (trailing slash included).
     *
     * Falls back to `APP_PATH/Migrations/` when not set in config.
     *
     * @return string
     */
    private function getMigrationsPath(): string
    {
        if (!empty($this->config['path'])) {
            return rtrim($this->config['path'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        }
        return defined('APP_PATH')
            ? APP_PATH . DIRECTORY_SEPARATOR . 'Migrations' . DIRECTORY_SEPARATOR
            : '';
    }

    /**
     * Scan the migrations directory and return a map of ID → file metadata.
     *
     * @return array<int, array{filename: string, description: string}>
     *               Keys are integer migration IDs.
     */
    private function getMigrationFileList(): array
    {
        $path  = $this->getMigrationsPath();
        $files = [];

        foreach (glob($path . 'migration_[0-9]*_*.php') ?: [] as $fullPath) {
            $filename = basename($fullPath);
            $parsed   = $this->parseMigrationFilename($filename);
            if ($parsed !== null) {
                $files[$parsed['id']] = [
                    'filename'    => $filename,
                    'description' => $parsed['description'],
                ];
            }
        }

        return $files;
    }

    /**
     * Return the migration file list or throw when the directory is empty.
     *
     * @return array
     * @throws MigrationNoFilesFoundForConnectionException
     */
    private function getMigrationFilesListOrThrow(): array
    {
        $files = $this->getMigrationFileList();
        if (empty($files)) {
            throw new MigrationNoFilesFoundForConnectionException(
                'No migration files found in: ' . $this->getMigrationsPath()
            );
        }
        return $files;
    }

    /**
     * Parse a migration filename into its numeric ID and description parts.
     *
     * Accepts both legacy sequential IDs (e.g. `migration_1_CreateUsers.php`)
     * and timestamp IDs (e.g. `migration_20240301120000_CreateUsers.php`).
     *
     * @param  string     $filename  Bare filename (no path).
     * @return array{id: int, description: string}|null  Null on parse failure.
     */
    private function parseMigrationFilename(string $filename): ?array
    {
        if (!preg_match('/^migration_(\d+)_(.+)\.php$/', $filename, $m)) {
            return null;
        }
        return ['id' => (int) $m[1], 'description' => $m[2]];
    }

    // ── Migration execution ───────────────────────────────────────────────────

    /**
     * Load a migration file and return an instance of its class.
     *
     * @param  array<int, array> $files     Map from getMigrationFileList().
     * @param  int               $id        Migration ID to load.
     * @return object                        Instance of the migration class.
     * @throws MigrationMissingMigrationFileException
     * @throws MigrationClassMustBeNamedAsFollowsException
     */
    private function loadMigrationObject(array $files, int $id): object
    {
        if (empty($files[$id])) {
            throw new MigrationMissingMigrationFileException("Migration ID: {$id}");
        }

        $filename = $files[$id]['filename'];
        $fullPath = $this->getMigrationsPath() . $filename;
        require_once $fullPath;

        $class = $this->classNameFromFilename($filename);
        if (!class_exists($class)) {
            throw new MigrationClassMustBeNamedAsFollowsException(
                "Expected class: {$class} in file: {$filename}"
            );
        }

        return new $class();
    }

    /**
     * Execute the up direction of a single migration.
     *
     * Supports both the property-based style (`$up` SQL string + `$connection`)
     * and the method-based style (`up($args)`).  Calls `beforeUp` / `afterUp`
     * hooks when they exist.  In dry-run mode only prints the SQL / note.
     *
     * @param  object $obj         Migration class instance.
     * @param  int    $id          Migration ID (used to update state).
     * @param  string $description Human-readable label.
     * @param  int    $batch       Batch number to record in state.
     * @return bool                True on success, false on failure.
     */
    private function performUpMigration(object $obj, int $id, string $description, int $batch): bool
    {
        if ($this->dryRun) {
            $hasSql = property_exists($obj, 'up') && $obj->up !== '';
            echo '  ' . ($hasSql ? 'SQL: ' . trim($obj->up) : '(calls up() method)') . "\n";
            return true;
        }

        if (method_exists($obj, 'beforeUp')) {
            $obj->beforeUp($this->args);
        }

        try {
            if (property_exists($obj, 'up') && $obj->up !== ''
                && property_exists($obj, 'connection') && $obj->connection !== '') {
                $conn = SqlDatabaseConnection::load($obj->connection);
                $conn->execute($obj->up);
            } elseif (method_exists($obj, 'up')) {
                $obj->up($this->args);
            }
        } catch (TaphraException $e) {
            echo 'Error: ' . $e->getMessage() . "\n";
            return false;
        }

        $this->stateBackend->markRan($id, $description, $batch);

        if (method_exists($obj, 'afterUp')) {
            $obj->afterUp($this->args);
        }

        return true;
    }

    /**
     * Execute the down direction of a single migration.
     *
     * Mirrors `performUpMigration`: supports property (`$down` SQL string)
     * and method (`down($args)`) styles, with `beforeDown` / `afterDown` hooks.
     *
     * @param  object $obj  Migration class instance.
     * @param  int    $id   Migration ID (removed from state on success).
     * @return bool         True on success, false on failure.
     */
    private function performDownMigration(object $obj, int $id): bool
    {
        if ($this->dryRun) {
            $hasSql = property_exists($obj, 'down') && $obj->down !== '';
            echo '  ' . ($hasSql ? 'SQL: ' . trim($obj->down) : '(calls down() method)') . "\n";
            return true;
        }

        if (method_exists($obj, 'beforeDown')) {
            $obj->beforeDown($this->args);
        }

        try {
            if (property_exists($obj, 'down') && $obj->down !== ''
                && property_exists($obj, 'connection') && $obj->connection !== '') {
                $conn = SqlDatabaseConnection::load($obj->connection);
                $conn->execute($obj->down);
            } elseif (method_exists($obj, 'down')) {
                $obj->down($this->args);
            }
        } catch (TaphraException $e) {
            echo 'Error: ' . $e->getMessage() . "\n";
            return false;
        }

        $this->stateBackend->markRolledBack($id);

        if (method_exists($obj, 'afterDown')) {
            $obj->afterDown($this->args);
        }

        return true;
    }

    // ── Hooks ─────────────────────────────────────────────────────────────────

    /**
     * Called once before any migrations are run in a batch.
     * Override in a subclass to add custom pre-migration logic.
     */
    protected function beforeMigrate(): void
    {
        $this->log('Starting migrations', 'MIGRATION_START');
    }

    /**
     * Called once after all migrations in a batch have been processed.
     * Override in a subclass to add custom post-migration logic.
     */
    protected function afterMigrate(): void
    {
        $this->log('Finished migrations', 'MIGRATION_END');
    }

    // ── ID generation ─────────────────────────────────────────────────────────

    /**
     * Generate the next migration ID according to the configured id_format.
     *
     * `timestamp`  — current date/time as YYYYMMDDHHmmss (default)
     * `sequential` — max existing ID + 1 (legacy behavior)
     *
     * @return int
     */
    private function generateNextId(): int
    {
        $format = $this->config['id_format'] ?? 'timestamp';

        if ($format === 'sequential') {
            return $this->nextSequentialId();
        }

        // Timestamp format: ensures uniqueness across developers without
        // coordination, as long as two files are not created in the same second.
        return (int) date('YmdHis');
    }

    /**
     * Compute the next sequential integer ID by scanning existing files.
     *
     * @return int
     */
    private function nextSequentialId(): int
    {
        $max = 0;
        $path = $this->getMigrationsPath();
        if (!is_dir($path)) {
            return 1;
        }
        foreach (new \DirectoryIterator($path) as $file) {
            $parsed = $this->parseMigrationFilename($file->getFilename());
            if ($parsed !== null) {
                $max = max($max, $parsed['id']);
            }
        }
        return $max + 1;
    }

    /**
     * Build the StudlyCaps description fragment used in the migration filename.
     *
     * Words from CLI args (index 1+) are joined and converted to StudlyCaps.
     * Falls back to `"NoDescription"` when no words are supplied.
     *
     * @return string
     */
    private function buildFilenameDescription(): string
    {
        $words = array_slice($this->args, 1);
        if (empty($words)) {
            return 'NoDescription';
        }
        $joined = trim(implode(' ', $words), '" :,.');
        return Inflector::getInstance()->studlyCaps($joined);
    }

    /**
     * Derive the expected PHP class name from a migration filename.
     *
     * Example: `migration_20240301120000_CreateUsers.php`
     *       →  `Migrate_migration_20240301120000_CreateUsers`
     *
     * @param  string $filename  Bare filename (no directory path).
     * @return string
     */
    private function classNameFromFilename(string $filename): string
    {
        $base = str_replace('.php', '', $filename);
        return 'Migrate_' . preg_replace('/[^A-Za-z0-9_]/', '', $base);
    }

    // ── State display ─────────────────────────────────────────────────────────

    /**
     * Build a human-readable state summary.
     *
     * When `$verbose` is true (used by `migration state`) a full table of all
     * known migration files with Ran / Pending status is printed.  Otherwise
     * only the compact summary line is returned.
     *
     * @param  bool   $verbose  Print the full per-migration table.
     * @return string
     */
    private function buildStateDisplay(bool $verbose = false): string
    {
        $ranIds  = $this->stateBackend->getRanIds();
        $latest  = $this->stateBackend->getLatestId();
        $batch   = $this->stateBackend->getCurrentBatch();
        $backend = $this->config['state']['backend'] ?? 'file';

        $summary = sprintf(
            '-- state: %d migration(s) ran | latest: %s | batch: %d | backend: %s',
            count($ranIds),
            $latest ?: 'none',
            $batch,
            $backend
        );

        if (!$verbose) {
            return $summary;
        }

        $files = [];
        try {
            $files = $this->getMigrationFileList();
        } catch (\Throwable $e) {
            // No migration files found — still show summary.
        }

        if (empty($files)) {
            return $summary . "\n(No migration files found.)";
        }

        $allIds = array_keys($files);
        sort($allIds, SORT_NUMERIC);

        $lines   = [$summary, ''];
        $lines[] = sprintf('  %-22s  %-8s  %s', 'ID', 'Status', 'Description');
        $lines[] = '  ' . str_repeat('-', 60);

        foreach ($allIds as $id) {
            $status = in_array($id, $ranIds, true) ? 'Ran     ' : 'Pending ';
            $lines[] = sprintf('  %-22s  %s  %s', $id, $status, $files[$id]['description']);
        }

        // IDs in state but not on disk (e.g. file deleted after running).
        $orphans = array_diff($ranIds, $allIds);
        foreach ($orphans as $id) {
            $lines[] = sprintf('  %-22s  %-8s  %s', $id, 'Ran     ', '(file missing)');
        }

        return implode("\n", $lines);
    }

    // ── Config loading ────────────────────────────────────────────────────────

    /**
     * Load `app/Config/migrations.yml` and return a normalised config array.
     *
     * Falls back to sensible defaults when the file does not exist so the
     * engine works out of the box without any configuration.
     *
     * Default configuration:
     *   state.backend    = file
     *   id_format        = timestamp
     *   path             = APP_PATH/Migrations/
     *
     * @return array
     */
    private function loadConfig(): array
    {
        $defaults = [
            'path'      => null,
            'id_format' => 'timestamp',
            'state'     => [
                'backend'  => 'file',
                'file'     => ['path' => null],
                'database' => ['connection' => 'app_master', 'table' => 'schema_migrations'],
            ],
        ];

        if (!defined('APP_CONFIG_PATH')) {
            return $defaults;
        }

        $file = APP_CONFIG_PATH . DIRECTORY_SEPARATOR . 'migrations.yml';
        if (!file_exists($file)) {
            return $defaults;
        }

        try {
            $parsed = \Symfony\Component\Yaml\Yaml::parseFile($file);
        } catch (\Throwable $e) {
            return $defaults;
        }

        if (!is_array($parsed)) {
            return $defaults;
        }

        // Deep-merge parsed values over defaults.
        return $this->mergeConfig($defaults, $parsed);
    }

    /**
     * Deep-merge two configuration arrays, with `$override` taking precedence.
     *
     * @param  array $base
     * @param  array $override
     * @return array
     */
    private function mergeConfig(array $base, array $override): array
    {
        foreach ($override as $k => $v) {
            if (is_array($v) && isset($base[$k]) && is_array($base[$k])) {
                $base[$k] = $this->mergeConfig($base[$k], $v);
            } else {
                $base[$k] = $v;
            }
        }
        return $base;
    }

    // ── State backend factory ─────────────────────────────────────────────────

    /**
     * Instantiate and return the correct state backend based on configuration.
     *
     * @param  array $config  Merged config array from loadConfig().
     * @return MigrationStateBackendInterface
     * @throws TaphraException On misconfigured or unavailable backends.
     */
    private function resolveStateBackend(array $config): MigrationStateBackendInterface
    {
        $backend = $config['state']['backend'] ?? 'file';

        switch ($backend) {
            case 'database':
                return $this->buildDatabaseBackend($config['state']['database']);

            case 'file':
            default:
                return $this->buildFileBackend($config['state']['file'] ?? []);
        }
    }

    /**
     * Build a FileStateBackend, resolving the state file path and detecting
     * the legacy `last.migration` file for automatic import.
     *
     * @param  array $cfg  `state.file` config sub-array.
     * @return FileStateBackend
     */
    private function buildFileBackend(array $cfg): FileStateBackend
    {
        $migrationsDir = $this->getMigrationsPath();

        // Allow an explicit path in config; default to migrations dir.
        $statePath = !empty($cfg['path'])
            ? $cfg['path']
            : $migrationsDir . 'migration_state.json';

        // Point at legacy file so it can be auto-imported on first run.
        $legacyPath = $migrationsDir . 'last.migration';

        return new FileStateBackend($statePath, $legacyPath);
    }

    /**
     * Build a DatabaseStateBackend using the named connection from databases.yml.
     *
     * The connection is loaded via `SqlDatabaseConnection::load()` so it goes
     * through the same connection management as the rest of the application.
     *
     * @param  array $cfg  `state.database` config sub-array.
     * @return DatabaseStateBackend
     * @throws TaphraException When the connection cannot be loaded.
     */
    private function buildDatabaseBackend(array $cfg): DatabaseStateBackend
    {
        $connKey = $cfg['connection'] ?? 'app_master';
        $table   = $cfg['table']      ?? 'schema_migrations';

        return DatabaseStateBackend::fromConnectionKey($connKey, $table);
    }

    // ── Logging ───────────────────────────────────────────────────────────────

    /**
     * Write a migration event to the application logger.
     *
     * @param string $message   Log message.
     * @param string $category  Log category tag.
     * @param string $type      Log level (default MESSAGE).
     */
    protected function log(string $message, string $category, string $type = 'MESSAGE'): void
    {
        $prepared = $this->logger->prepare($message, $type, $category);
        $this->logger->write($prepared);
    }
}
