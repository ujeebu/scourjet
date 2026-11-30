<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra make:mcp <Name> [--from-datastore=<DataStoreClass>]`
 *
 * Writes app/Controllers/{Name}McpController.php, plus AppMcpController.php
 * when the app has no MCP base class yet. The namespace follows the app's
 * existing controllers (App\Controllers in the skeleton); an app whose
 * controllers have no namespace gets global classes in .class.php files. The name must match ^[A-Z][A-Za-z0-9_]*$ after ucfirst.
 *
 * Without --from-datastore:
 *   Scaffolds a stub with placeholder tool, resource and prompt methods.
 *
 * With --from-datastore=PostDataStore:
 *   Introspects the DataStore class (no DB connection required) to discover the table
 *   name, primary key, column types ($casts, $dataDefinition, $fillable), and generates
 *   typed CRUD tools with an inputSchema for list/get/create/update/delete.
 *
 * `php taphra mcp:serve` discovers the generated controller automatically.
 */
#[AsCommand(name: 'make:mcp')]
class MakeMcpCommand extends Command
{
    protected static $defaultName = 'make:mcp';

    /** Accepted entity names (checked after ucfirst). Nothing else reaches generated code or file names. */
    private const NAME_PATTERN = '/^[A-Z][A-Za-z0-9_]*$/D';

    /** Accepted --from-datastore values: one or more segments like the name, separated by backslashes. */
    private const CLASS_PATTERN = '/^\\\\?[A-Z][A-Za-z0-9_]*(?:\\\\[A-Z][A-Za-z0-9_]*)*$/D';

    /** Columns managed automatically, excluded from create/update inputSchema. */
    private const AUTO_COLS = ['created_at', 'updated_at', 'deleted_at'];

    /**
     * Declare the name argument and the --from-datastore option.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate an MCP controller with tool/resource/prompt stubs')
            ->addArgument('name', InputArgument::REQUIRED,
                'Entity name without "McpController" (e.g. Post → PostMcpController)')
            ->addOption('from-datastore', 'd', InputOption::VALUE_REQUIRED,
                'DataStore class to introspect; generates typed CRUD tools (e.g. PostDataStore)');
    }

    /**
     * Generate the controller in APP_CTRL_PATH with generate(), looking for
     * DataStore classes in app/DataStores. Returns FAILURE when APP_CTRL_PATH is
     * not defined or nothing could be written.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_CTRL_PATH')) {
            $output->writeln('<error>APP_CTRL_PATH is not defined. Run from inside a Taphra app.</error>');
            return Command::FAILURE;
        }

        $dataStoresDir = defined('APP_PATH') ? APP_PATH . DIRECTORY_SEPARATOR . 'DataStores' : null;

        $written = $this->generate(
            (string) $input->getArgument('name'),
            $input->getOption('from-datastore') ?: null,
            APP_CTRL_PATH,
            $dataStoresDir,
            $output
        );

        return $written === null ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Write {Name}McpController.php (and AppMcpController.php when the app
     * has no MCP base class yet) into $controllersDir; .class.php for an app
     * whose controllers have no namespace.
     *
     * The namespace follows the app's existing controllers: if they declare
     * a namespace the new files use it, otherwise they are global classes
     * like the skeleton's.
     *
     * @return string[]|null  paths written, or null on failure
     */
    public function generate(
        string $name,
        ?string $dsClass,
        string $controllersDir,
        ?string $dataStoresDir = null,
        ?OutputInterface $output = null
    ): ?array {
        $output ??= new \Symfony\Component\Console\Output\NullOutput();

        $name = preg_replace('/McpController$/D', '', $name) ?? '';
        $name = ucfirst($name);
        if (!preg_match(self::NAME_PATTERN, $name)) {
            $output->writeln('<error>Invalid name. Use letters, digits and underscores, starting with a letter, for example Post.</error>');
            return null;
        }
        if ($dsClass !== null && !preg_match(self::CLASS_PATTERN, $dsClass)) {
            $output->writeln('<error>Invalid --from-datastore class. Use a class name such as PostDataStore or App\\DataStores\\PostDataStore.</error>');
            return null;
        }

        foreach (['.class.php', '.php'] as $ext) {
            $existing = $controllersDir . DIRECTORY_SEPARATOR . "{$name}McpController{$ext}";
            if (file_exists($existing)) {
                $output->writeln("<error>File already exists: $existing</error>");
                return null;
            }
        }

        $namespace = $this->detectNamespace($controllersDir);
        $dest      = $controllersDir . DIRECTORY_SEPARATOR . "{$name}McpController" . self::extension($namespace);

        $schema = null;
        if ($dsClass) {
            $schema = $this->introspectDataStore($dsClass, $output, $dataStoresDir);
        }

        $stub = $schema
            ? $this->buildFromSchema($name, $schema, $namespace)
            : $this->buildStub($name, $namespace);

        if (!is_dir($controllersDir) && !@mkdir($controllersDir, 0755, true) && !is_dir($controllersDir)) {
            $output->writeln("<error>Could not create: $controllersDir</error>");
            return null;
        }

        $written = [];

        $base = $this->ensureBaseController($controllersDir, $namespace, $output);
        if ($base === false) {
            return null;
        }
        if (is_string($base)) {
            $written[] = $base;
        }

        if (file_put_contents($dest, $stub) === false) {
            $output->writeln("<error>Could not write: $dest</error>");
            return null;
        }
        $written[] = $dest;

        $output->writeln("<info>Created: $dest</info>");

        if ($schema) {
            $snake = $this->snake($name);
            $output->writeln('');
            $output->writeln('<info>Generated tools:</info>');
            $output->writeln("  list_{$snake}s, get_{$snake}, create_{$snake}, update_{$snake}, delete_{$snake}");
            $output->writeln("<info>Generated resource:</info> {$snake}s://list");
        }

        $this->printNextSteps($name, $output);

        return $written;
    }

    /**
     * File extension for a generated class: <Class>.php in a namespaced app,
     * so Composer's PSR-4 rule loads it at once; <Class>.class.php for global
     * classes, which only a classmap finds (like the skeleton's own files).
     */
    private static function extension(string $namespace): string
    {
        return $namespace !== '' ? '.php' : '.class.php';
    }

    /**
     * Namespace used by the app's controllers ('' for global classes).
     * Looks at AppController first, then at any other controller file.
     */
    private function detectNamespace(string $controllersDir): string
    {
        if (!is_dir($controllersDir)) {
            return '';
        }
        $files = [];
        foreach (['AppController.class.php', 'AppController.php', 'AppMcpController.class.php', 'AppMcpController.php'] as $f) {
            if (is_file($controllersDir . DIRECTORY_SEPARATOR . $f)) {
                $files[] = $controllersDir . DIRECTORY_SEPARATOR . $f;
            }
        }
        if ($files === []) {
            $files = glob($controllersDir . DIRECTORY_SEPARATOR . '*.php') ?: [];
            sort($files);
        }
        foreach ($files as $file) {
            $src = (string) @file_get_contents($file);
            if (preg_match('/^\s*namespace\s+([A-Za-z_][A-Za-z0-9_\\\\]*)\s*;/m', $src, $m)) {
                return $m[1];
            }
            if (preg_match('/^\s*(?:abstract\s+|final\s+)?class\s+/m', $src)) {
                return '';
            }
        }
        return '';
    }

    /**
     * Create AppMcpController when the app has none.
     *
     * @return string|bool  path written, true when it already exists, false on failure
     */
    private function ensureBaseController(string $controllersDir, string $namespace, OutputInterface $output): string|bool
    {
        foreach (['AppMcpController.class.php', 'AppMcpController.php'] as $f) {
            if (is_file($controllersDir . DIRECTORY_SEPARATOR . $f)) {
                return true;
            }
        }
        $path = $controllersDir . DIRECTORY_SEPARATOR . 'AppMcpController' . self::extension($namespace);
        $lines = ['<?php'];
        if ($namespace !== '') {
            $lines[] = "namespace {$namespace};";
        }
        $lines[] = '';
        $lines[] = '/**';
        $lines[] = ' * Base class for this app\'s MCP controllers.';
        $lines[] = ' *';
        $lines[] = ' * Over HTTP every request is refused until you set TAPHRA_MCP_TOKEN (or';
        $lines[] = ' * mcp.token in app/Config/ai.yml) or override authorizeMcp(). The stdio';
        $lines[] = ' * server (php taphra mcp:serve) needs no token.';
        $lines[] = ' */';
        $lines[] = 'abstract class AppMcpController extends \\Taphra\\Ai\\Mcp\\McpController';
        $lines[] = '{';
        $lines[] = '}';
        $lines[] = '';

        if (file_put_contents($path, implode("\n", $lines)) === false) {
            $output->writeln("<error>Could not write: $path</error>");
            return false;
        }
        $output->writeln("<info>Created: $path</info>");
        return $path;
    }

    // ── DataStore introspection ──────────────────────────────────────────────

    private function introspectDataStore(string $dsClass, OutputInterface $output, ?string $dataStoresDir = null): ?array
    {
        try {
            $resolved = $this->loadClass(ltrim($dsClass, '\\'), $dataStoresDir);
        } catch (\Throwable $e) {
            $resolved = null;
        }
        if ($resolved === null) {
            $output->writeln("<comment>DataStore class '$dsClass' not found. Generating a bare stub instead.</comment>");
            return null;
        }
        $dsClass = $resolved;

        try {
            $ref      = new \ReflectionClass($dsClass);
            $defaults = $ref->getDefaultProperties();

            $objectName     = $defaults['objectName']     ?? '';
            $primaryKey     = $defaults['primaryKey']     ?? [];
            $casts          = $defaults['casts']          ?? [];
            $fillable       = $defaults['fillable']       ?? [];
            $guarded        = $defaults['guarded']        ?? ['*'];
            $dataDefinition = $defaults['dataDefinition'] ?? null;

            // Derive table name from class name when not explicitly declared
            if (empty($objectName)) {
                $short      = preg_replace('/DataStore$/i', '', $ref->getShortName());
                $objectName = class_exists(\Taphra\Inflector::class)
                    ? \Taphra\Inflector::getInstance()->tableize($short)
                    : strtolower(preg_replace('/([A-Z])/', '_$1', lcfirst($short)));
            }

            // PK: use first declared key, otherwise assume 'id'
            $pkColumn = !empty($primaryKey) ? (string) array_key_first($primaryKey) : 'id';

            // Build column map: merge all available sources
            $columns = [];

            // 1. From $dataDefinition if it's a pre-declared array (no DB needed)
            if (is_array($dataDefinition)) {
                foreach ($dataDefinition as $col => $dbType) {
                    $columns[$col] = $this->dbTypeToSchema($col, (string) $dbType);
                }
            }

            // 2. Layer $casts on top: more explicit type declarations
            foreach ($casts as $col => $castType) {
                $columns[$col] = $this->castTypeToSchema((string) $castType);
            }

            // 3. Ensure $fillable columns exist even if not in casts/$dataDefinition
            foreach ($fillable as $col) {
                if (!isset($columns[$col])) {
                    $columns[$col] = $this->inferFromName($col);
                }
            }

            // 4. Always ensure the PK exists
            if (!isset($columns[$pkColumn])) {
                $columns[$pkColumn] = ['type' => 'integer'];
            }

            if (count($columns) <= 1) {
                $output->writeln(
                    "<comment>No column info found in '$dsClass' (\$casts/\$dataDefinition/\$fillable).</comment>"
                );
                $output->writeln(
                    '<comment>Generating typed stubs with inferred types. Add $casts to the DataStore for richer output.</comment>'
                );
            }

            // Determine writable columns for create/update tools
            $writable = $this->writableColumns($columns, $pkColumn, $fillable, $guarded);

            return [
                'table'    => $objectName,
                'pkColumn' => $pkColumn,
                'pkSchema' => $columns[$pkColumn] ?? ['type' => 'integer'],
                'columns'  => $columns,
                'writable' => $writable,
                'dsClass'  => $ref->getName(),
            ];
        } catch (\Throwable $e) {
            $output->writeln("<comment>Introspection failed for '$dsClass': {$e->getMessage()}</comment>");
            $output->writeln('<comment>Generating a bare stub instead.</comment>');
            return null;
        }
    }

    /**
     * Resolve and load a DataStore class. Returns its fully qualified name,
     * or null when it cannot be found.
     */
    private function loadClass(string $className, ?string $dataStoresDir): ?string
    {
        if (class_exists($className)) {
            return $className;
        }

        // Namespaced app: App\DataStores\PostDataStore
        $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        if ($ns && !str_contains($className, '\\') && class_exists($ns . '\\DataStores\\' . $className)) {
            return $ns . '\\DataStores\\' . $className;
        }

        // Classes declared in app/DataStores (namespaced or global), loaded with
        // a temporary loader so parent classes in the same folder resolve too.
        if ($dataStoresDir !== null && is_dir($dataStoresDir)) {
            $map   = \Taphra\Ai\Mcp\McpClassFinder::classMap($dataStoresDir);
            $short = substr(strrchr('\\' . $className, '\\'), 1);
            $loader = static function (string $class) use ($map): void {
                if (isset($map[$class])) {
                    require_once $map[$class];
                }
            };
            spl_autoload_register($loader);
            try {
                foreach ($map as $fqn => $file) {
                    if ($fqn === $className || substr(strrchr('\\' . $fqn, '\\'), 1) === $short) {
                        if (class_exists($fqn)) {
                            return $fqn;
                        }
                    }
                }
            } finally {
                spl_autoload_unregister($loader);
            }
        }

        return null;
    }

    /**
     * Columns the create and update tools accept: the $fillable columns when the
     * DataStore lists some; otherwise every column except the primary key,
     * created_at, updated_at, deleted_at and the $guarded columns ($guarded = ['*']
     * removes nothing more here).
     */
    private function writableColumns(array $columns, string $pkColumn, array $fillable, array $guarded): array
    {
        // If $fillable is set, it is the explicit whitelist
        if (!empty($fillable)) {
            return array_intersect_key($columns, array_flip($fillable));
        }

        // Otherwise exclude PK, auto-managed timestamps, and anything in $guarded (when not ['*'])
        $blocked = array_merge([$pkColumn], self::AUTO_COLS);
        if ($guarded !== ['*']) {
            $blocked = array_merge($blocked, $guarded);
        }

        return array_diff_key($columns, array_flip($blocked));
    }

    // ── Type mapping ─────────────────────────────────────────────────────────

    private function dbTypeToSchema(string $col, string $dbType): array
    {
        $t = strtolower($dbType);
        if (str_contains($t, 'int'))                                                              return ['type' => 'integer'];
        if (str_contains($t, 'float') || str_contains($t, 'double') ||
            str_contains($t, 'decimal') || str_contains($t, 'numeric'))                          return ['type' => 'number'];
        if (str_contains($t, 'bool'))                                                             return ['type' => 'boolean'];
        if (str_contains($t, 'json'))                                                             return ['type' => 'object'];
        if (str_contains($t, 'date') || str_contains($t, 'time') || str_contains($t, 'timestamp')) return ['type' => 'string', 'format' => 'date-time'];
        return $this->inferFromName($col);
    }

    /**
     * JSON schema for a $casts type (int, bool, json, datetime and the like); an
     * unknown cast gives a string.
     */
    private function castTypeToSchema(string $castType): array
    {
        $map = [
            'int'      => ['type' => 'integer'],
            'integer'  => ['type' => 'integer'],
            'float'    => ['type' => 'number'],
            'double'   => ['type' => 'number'],
            'bool'     => ['type' => 'boolean'],
            'boolean'  => ['type' => 'boolean'],
            'json'     => ['type' => 'object'],
            'array'    => ['type' => 'object'],
            'object'   => ['type' => 'object'],
            'datetime' => ['type' => 'string', 'format' => 'date-time'],
        ];
        return $map[$castType] ?? ['type' => 'string'];
    }

    /**
     * Guess a JSON schema type from a column name: ids, counts and amounts are
     * integers, is_/has_ style flags booleans, *_at, *_date and *_time date-times,
     * and anything else a string.
     */
    private function inferFromName(string $col): array
    {
        if (preg_match('/^(id|.+_id|.+_count|.+_num|.+_number|amount|price|score|age|year|month|day|.+_qty|.+_quantity)$/', $col)) {
            return ['type' => 'integer'];
        }
        if (preg_match('/^(is_|has_|can_|show_|active|enabled|published|visible|confirmed|verified)/', $col)) {
            return ['type' => 'boolean'];
        }
        if (str_ends_with($col, '_at') || str_ends_with($col, '_date') || str_ends_with($col, '_time')) {
            return ['type' => 'string', 'format' => 'date-time'];
        }
        return ['type' => 'string'];
    }

    // ── Code generation ──────────────────────────────────────────────────────

    /**
     * File header: namespace (when the app uses one) and imports.
     *
     * @param string[] $extraUses fully qualified classes to import
     */
    private function header(string $namespace, array $extraUses = []): array
    {
        $lines = ['<?php'];
        if ($namespace !== '') {
            $lines[] = "namespace {$namespace};";
        }
        $lines[] = '';
        $uses = array_merge(['Taphra\\Ai\\Mcp\\McpTool', 'Taphra\\Ai\\Mcp\\McpResource', 'Taphra\\Ai\\Mcp\\McpPrompt'], $extraUses);
        foreach (array_unique($uses) as $use) {
            $lines[] = "use {$use};";
        }
        $lines[] = '';
        return $lines;
    }

    /**
     * How generated code refers to the DataStore class, plus the import it needs.
     *
     * @return array{0:string, 1:string[]}
     */
    private function dataStoreReference(string $dsClass, string $namespace): array
    {
        $dsClass = ltrim($dsClass, '\\');
        $pos     = strrpos($dsClass, '\\');
        if ($pos !== false) {
            $dsNamespace = substr($dsClass, 0, $pos);
            $short       = substr($dsClass, $pos + 1);
            return $dsNamespace === $namespace ? [$short, []] : [$short, [$dsClass]];
        }
        // Global DataStore class.
        return [$namespace !== '' ? '\\' . $dsClass : $dsClass, []];
    }

    /**
     * Source of a controller with working CRUD tools for the introspected
     * DataStore: list, get, create, update and delete tools with typed
     * inputSchemas, and a resource with the 10 latest rows.
     *
     * @param array $schema  What introspectDataStore() returned: table, pkColumn, pkSchema, columns, writable and dsClass.
     */
    private function buildFromSchema(string $name, array $schema, string $namespace = ''): string
    {
        $snake    = $this->snake($name);
        $snakePl  = $snake . 's';
        $table    = $schema['table'];
        $pkCol    = $schema['pkColumn'];
        $writable = $schema['writable'];
        $pk       = $this->q($pkCol);
        $label    = ucfirst(str_replace('_', ' ', $snake));

        [$ds, $uses] = $this->dataStoreReference($schema['dsClass'], $namespace);

        $listSchema    = $this->renderSchema([
            'limit'  => ['type' => 'integer', 'description' => 'Max results (default 20)'],
            'offset' => ['type' => 'integer', 'description' => 'Pagination offset (default 0)'],
        ]);
        $pkSchema      = $this->renderSchema([
            $pkCol => array_merge($schema['pkSchema'], ['description' => $label . ' ' . $pkCol]),
        ], [$pkCol]);
        $createSchema  = $this->renderWritableSchema($writable, []);
        $updateSchema  = $this->renderWritableSchema($writable, [$pkCol], $pkCol, $schema['pkSchema']);
        $deleteSchema  = $this->renderSchema([
            $pkCol => array_merge($schema['pkSchema'], ['description' => $label . ' ' . $pkCol . ' to delete']),
        ], [$pkCol]);

        $ucSnakePl = str_replace('_', ' ', ucwords($snakePl, '_'));

        $lines   = $this->header($namespace, $uses);
        $lines[] = "class {$name}McpController extends AppMcpController";
        $lines[] = '{';

        // list tool
        $lines[] = "    #[McpTool(";
        $lines[] = "        name: " . $this->q("list_{$snakePl}") . ",";
        $lines[] = "        description: " . $this->q("Return a paginated list of {$snakePl} from the {$table} table.") . ",";
        $lines[] = "        inputSchema: {$listSchema}";
        $lines[] = "    )]";
        $lines[] = "    public function list" . ucfirst($this->camel($snakePl)) . "(array \$params): array";
        $lines[] = "    {";
        $lines[] = "        \$limit  = max(1, min(100, (int) (\$params['limit'] ?? 20)));";
        $lines[] = "        \$offset = max(0, (int) (\$params['offset'] ?? 0));";
        $lines[] = "        return (new {$ds}())->find([], \$limit, \$offset, {$pk}, 'DESC')->toArray();";
        $lines[] = "    }";
        $lines[] = '';

        // get tool
        $lines[] = "    #[McpTool(";
        $lines[] = "        name: " . $this->q("get_{$snake}") . ",";
        $lines[] = "        description: " . $this->q("Fetch a single {$snake} by {$pkCol}.") . ",";
        $lines[] = "        inputSchema: {$pkSchema}";
        $lines[] = "    )]";
        $lines[] = "    public function get" . ucfirst($this->camel($snake)) . "(array \$params): array";
        $lines[] = "    {";
        $lines[] = "        \$row = (new {$ds}())->read(\$params[{$pk}] ?? null);";
        $lines[] = "        if (!\$row) {";
        $lines[] = "            throw new \\RuntimeException(" . $this->q("{$label} not found: ") . " . (\$params[{$pk}] ?? ''));";
        $lines[] = "        }";
        $lines[] = "        return \$row;";
        $lines[] = "    }";
        $lines[] = '';

        // create tool
        $lines[] = "    #[McpTool(";
        $lines[] = "        name: " . $this->q("create_{$snake}") . ",";
        $lines[] = "        description: " . $this->q("Create a new {$snake} in the {$table} table.") . ",";
        $lines[] = "        inputSchema: {$createSchema}";
        $lines[] = "    )]";
        $lines[] = "    public function create" . ucfirst($this->camel($snake)) . "(array \$params): array";
        $lines[] = "    {";
        $lines[] = "        \$id = (new {$ds}())->save(\$params);";
        $lines[] = "        return [{$pk} => \$id, 'created' => true];";
        $lines[] = "    }";
        $lines[] = '';

        // update tool
        $lines[] = "    #[McpTool(";
        $lines[] = "        name: " . $this->q("update_{$snake}") . ",";
        $lines[] = "        description: " . $this->q("Update an existing {$snake} by {$pkCol}.") . ",";
        $lines[] = "        inputSchema: {$updateSchema}";
        $lines[] = "    )]";
        $lines[] = "    public function update" . ucfirst($this->camel($snake)) . "(array \$params): array";
        $lines[] = "    {";
        $lines[] = "        \$pk    = \$params[{$pk}] ?? null;";
        $lines[] = "        \$store = new {$ds}();";
        $lines[] = "        if (!\$store->read(\$pk)) {";
        $lines[] = "            throw new \\RuntimeException(" . $this->q("{$label} not found: ") . " . \$pk);";
        $lines[] = "        }";
        $lines[] = "        \$store->save(\$params);";
        $lines[] = "        return [{$pk} => \$pk, 'updated' => true];";
        $lines[] = "    }";
        $lines[] = '';

        // delete tool
        $lines[] = "    #[McpTool(";
        $lines[] = "        name: " . $this->q("delete_{$snake}") . ",";
        $lines[] = "        description: " . $this->q("Delete a {$snake} by {$pkCol}.") . ",";
        $lines[] = "        inputSchema: {$deleteSchema},";
        $lines[] = "        annotations: ['destructiveHint' => true]";
        $lines[] = "    )]";
        $lines[] = "    public function delete" . ucfirst($this->camel($snake)) . "(array \$params): array";
        $lines[] = "    {";
        $lines[] = "        (new {$ds}())->delete(new \\Taphra\\Criteria({$pk}, '=', \$params[{$pk}] ?? null));";
        $lines[] = "        return ['deleted' => true];";
        $lines[] = "    }";
        $lines[] = '';

        // resource
        $lines[] = "    #[McpResource(";
        $lines[] = "        uri: " . $this->q("{$snakePl}://list") . ",";
        $lines[] = "        name: " . $this->q("{$ucSnakePl} List") . ",";
        $lines[] = "        description: " . $this->q("The 10 most recent {$snakePl} as a JSON array.") . ",";
        $lines[] = "        mimeType: 'application/json'";
        $lines[] = "    )]";
        $lines[] = "    public function {$this->camel($snake)}ListResource(array \$params): array";
        $lines[] = "    {";
        $lines[] = "        return (new {$ds}())->find([], 10, 0, {$pk}, 'DESC')->toArray();";
        $lines[] = "    }";

        $lines[] = '}';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * Source of a placeholder controller: list and get tools, a list resource and
     * a describe prompt, with bodies to fill in.
     */
    private function buildStub(string $name, string $namespace = ''): string
    {
        $snake     = $this->snake($name);
        $snakePl   = $snake . 's';
        $label     = ucfirst(str_replace('_', ' ', $snake));
        $ucSnakePl = str_replace('_', ' ', ucwords($snakePl, '_'));

        return implode("\n", array_merge($this->header($namespace), [
            "class {$name}McpController extends AppMcpController",
            '{',
            "    #[McpTool(",
            "        name: " . $this->q("list_{$snakePl}") . ",",
            "        description: " . $this->q("Return a list of {$snakePl}.") . ",",
            "        inputSchema: [",
            "            'type'       => 'object',",
            "            'properties' => [",
            "                'limit'  => ['type' => 'integer', 'description' => 'Max results (default 20)'],",
            "                'offset' => ['type' => 'integer', 'description' => 'Pagination offset'],",
            "            ],",
            "        ]",
            "    )]",
            "    public function list" . ucfirst($this->camel($snakePl)) . "(array \$params): array",
            '    {',
            "        // TODO: implement",
            "        return [];",
            '    }',
            '',
            "    #[McpTool(",
            "        name: " . $this->q("get_{$snake}") . ",",
            "        description: " . $this->q("Fetch a single {$snake} by id.") . ",",
            "        inputSchema: [",
            "            'type'       => 'object',",
            "            'properties' => [",
            "                'id' => ['type' => 'integer', 'description' => " . $this->q("{$label} ID") . "],",
            "            ],",
            "            'required' => ['id'],",
            "        ]",
            "    )]",
            "    public function get" . ucfirst($this->camel($snake)) . "(array \$params): array",
            '    {',
            "        // TODO: implement",
            "        return ['id' => (int) (\$params['id'] ?? 0)];",
            '    }',
            '',
            "    #[McpResource(",
            "        uri: " . $this->q("{$snakePl}://list") . ",",
            "        name: " . $this->q("{$ucSnakePl} List") . ",",
            "        description: " . $this->q("Recent {$snakePl} as JSON.") . ",",
            "        mimeType: 'application/json'",
            "    )]",
            "    public function {$this->camel($snake)}ListResource(array \$params): array",
            '    {',
            "        // TODO: implement",
            "        return [];",
            '    }',
            '',
            "    #[McpPrompt(",
            "        name: " . $this->q("describe_{$snake}") . ",",
            "        description: " . $this->q("Generate a prompt asking the model to describe a {$snake}.") . ",",
            "        arguments: [['name' => 'id', 'description' => " . $this->q("{$label} ID") . ", 'required' => true]]",
            "    )]",
            "    public function describe" . ucfirst($this->camel($snake)) . "Prompt(array \$params): string",
            '    {',
            "        return " . $this->q("Describe {$snake} #") . " . (\$params['id'] ?? '') . '.';",
            '    }',
            '}',
            '',
        ]));
    }

    // ── inputSchema rendering helpers ────────────────────────────────────────

    /** A PHP single-quoted string literal. */
    private function q(string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }

    /**
     * Render an inputSchema array literal with inline property definitions.
     * Only literals are emitted: attribute arguments must be constant expressions.
     *
     * @param array<string,array> $properties  column → schema definition
     * @param string[]            $required
     */
    private function renderSchema(array $properties, array $required = []): string
    {
        $lines   = [];
        $lines[] = '[';
        $lines[] = "            'type'       => 'object',";
        $lines[] = "            'properties' => [";
        foreach ($properties as $col => $def) {
            $desc   = $def['description'] ?? ucwords(str_replace('_', ' ', (string) $col));
            $type   = $def['type'];
            $extras = isset($def['format']) ? ", 'format' => " . $this->q((string) $def['format']) : '';
            $lines[] = "                " . $this->q((string) $col) . " => ['type' => " . $this->q((string) $type) . "{$extras}, 'description' => " . $this->q((string) $desc) . "],";
        }
        $lines[] = "            ],";
        if (!empty($required)) {
            $lines[] = "            'required' => [" . implode(', ', array_map(fn($r) => $this->q((string) $r), $required)) . "],";
        }
        $lines[] = "        ]";
        return implode("\n        ", $lines);
    }

    /**
     * Render inputSchema for create/update: writable columns, with optional
     * prepended PK field (for update).
     */
    private function renderWritableSchema(array $writable, array $required, string $pkCol = '', array $pkDef = []): string
    {
        $properties = [];
        if ($pkCol && !empty($pkDef)) {
            $properties[$pkCol] = array_merge($pkDef, ['description' => ucfirst(str_replace('_', ' ', $pkCol)) . ' to update']);
        }
        foreach ($writable as $col => $def) {
            $properties[$col] = array_merge($def, ['description' => ucwords(str_replace('_', ' ', $col))]);
        }
        if (empty($properties)) {
            $properties['data'] = ['type' => 'object', 'description' => 'Fields to write'];
        }
        return $this->renderSchema($properties, $required);
    }

    // ── String utilities ─────────────────────────────────────────────────────

    private function snake(string $name): string
    {
        return strtolower(preg_replace('/([A-Z])/', '_$1', lcfirst($name)));
    }

    /**
     * snake_case to camelCase: blog_post gives blogPost.
     */
    private function camel(string $snake): string
    {
        return lcfirst(str_replace('_', '', ucwords($snake, '_')));
    }

    // ── Next steps output ────────────────────────────────────────────────────

    private function printNextSteps(string $name, OutputInterface $output): void
    {
        $output->writeln('');
        $output->writeln('Next steps:');
        $output->writeln('  1. Fill in the methods, then check what will be served:');
        $output->writeln('       <comment>php taphra mcp:serve --list</comment>');
        $output->writeln('     mcp:serve finds every MCP controller in app/Controllers automatically.');
        $output->writeln('  2. Connect a client that launches <comment>php /absolute/path/to/your/project/taphra mcp:serve</comment>.');
        $output->writeln('  3. For HTTP clients, route POST, GET and DELETE on one path to <comment>' . lcfirst($name) . 'Mcp/handle</comment>');
        $output->writeln('     and set TAPHRA_MCP_TOKEN to 32 bytes or more (HTTP requests are refused without one).');
        $output->writeln('     An app without namespaces (classmap only) needs <comment>composer dump-autoload</comment> first.');
    }
}
