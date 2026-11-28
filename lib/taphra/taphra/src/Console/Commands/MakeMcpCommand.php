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
 * Without --from-datastore:
 *   Scaffolds a bare MCP controller stub with placeholder tool/resource/prompt methods.
 *
 * With --from-datastore=PostDataStore:
 *   Introspects the DataStore class (no DB connection required) to discover the table
 *   name, primary key, column types ($casts, $dataDefinition, $fillable), and generates
 *   fully-typed CRUD tools with proper inputSchema for list/get/create/update/delete.
 */
#[AsCommand(name: 'make:mcp')]
class MakeMcpCommand extends Command
{
    protected static $defaultName = 'make:mcp';

    /** Columns managed automatically — excluded from create/update inputSchema. */
    private const AUTO_COLS = ['created_at', 'updated_at', 'deleted_at'];

    protected function configure(): void
    {
        $this
            ->setDescription('Generate an MCP controller with tool/resource/prompt stubs')
            ->addArgument('name', InputArgument::REQUIRED,
                'Entity name without "McpController" (e.g. Post → PostMcpController)')
            ->addOption('from-datastore', 'd', InputOption::VALUE_REQUIRED,
                'DataStore class to introspect — generates typed CRUD tools (e.g. PostDataStore)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_CTRL_PATH')) {
            $output->writeln('<error>APP_CTRL_PATH is not defined. Run from inside a Taphra app.</error>');
            return Command::FAILURE;
        }

        $name    = ucfirst($input->getArgument('name'));
        $dsClass = $input->getOption('from-datastore');
        $dest    = APP_CTRL_PATH . DIRECTORY_SEPARATOR . "{$name}McpController.php";

        if (file_exists($dest)) {
            $output->writeln("<error>File already exists: $dest</error>");
            return Command::FAILURE;
        }

        $schema = null;
        if ($dsClass) {
            $schema = $this->introspectDataStore($dsClass, $output);
        }

        $stub = $schema
            ? $this->buildFromSchema($name, $dsClass, $schema)
            : $this->buildStub($name);

        if (file_put_contents($dest, $stub) === false) {
            $output->writeln("<error>Could not write: $dest</error>");
            return Command::FAILURE;
        }

        $output->writeln("<info>Created: $dest</info>");

        if ($schema) {
            $snake = $this->snake($name);
            $output->writeln('');
            $output->writeln('<info>Generated tools:</info>');
            $output->writeln("  list_{$snake}s, get_{$snake}, create_{$snake}, update_{$snake}, delete_{$snake}");
            $output->writeln("<info>Generated resource:</info> {$snake}s://list");
        }

        $this->printNextSteps($name, $output);

        return Command::SUCCESS;
    }

    // ── DataStore introspection ──────────────────────────────────────────────

    private function introspectDataStore(string $dsClass, OutputInterface $output): ?array
    {
        if (!$this->loadClass($dsClass)) {
            $output->writeln("<comment>DataStore class '$dsClass' not found — generating bare stub instead.</comment>");
            return null;
        }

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

            // 2. Layer $casts on top — more explicit type declarations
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
                'dsClass'  => $dsClass,
            ];
        } catch (\Throwable $e) {
            $output->writeln("<comment>Introspection failed for '$dsClass': {$e->getMessage()}</comment>");
            $output->writeln('<comment>Generating bare stub instead.</comment>');
            return null;
        }
    }

    private function loadClass(string $className): bool
    {
        if (class_exists($className)) {
            return true;
        }

        // Try PSR-4 namespaced resolution (autoloader handles it if composer maps App\)
        $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        if ($ns) {
            $fqn = $ns . '\\DataStores\\' . $className;
            if (class_exists($fqn)) {
                return true;
            }
        }

        // Fall back to require_once from app/DataStores/
        if (defined('APP_PATH')) {
            $dsDir = APP_PATH . DIRECTORY_SEPARATOR . 'DataStores';
            foreach (['.php', '.class.php'] as $ext) {
                $file = $dsDir . DIRECTORY_SEPARATOR . $className . $ext;
                if (file_exists($file)) {
                    require_once $file;
                    if (class_exists($className)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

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

    private function buildFromSchema(string $name, string $dsClass, array $schema): string
    {
        $snake   = $this->snake($name);
        $snakePl = $snake . 's';
        $table   = $schema['table'];
        $pkCol   = $schema['pkColumn'];
        $writable = $schema['writable'];

        $ns     = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl = $ns ? "namespace {$ns}\\Controllers;\n\nuse Taphra\\Ai\\Mcp\\McpTool;\nuse Taphra\\Ai\\Mcp\\McpResource;\nuse Taphra\\Ai\\Mcp\\McpPrompt;" : "use Taphra\\Ai\\Mcp\\McpTool;\nuse Taphra\\Ai\\Mcp\\McpResource;\nuse Taphra\\Ai\\Mcp\\McpPrompt;";

        $listSchema    = $this->renderSchema([
            'limit'  => ['type' => 'integer', 'description' => 'Max results (default 20)'],
            'offset' => ['type' => 'integer', 'description' => 'Pagination offset (default 0)'],
        ]);
        $pkSchema      = $this->renderSchema([
            $pkCol => array_merge($schema['pkSchema'], ['description' => ucfirst($snake) . ' ' . $pkCol]),
        ], [$pkCol]);
        $createSchema  = $this->renderWritableSchema($writable, []);
        $updateSchema  = $this->renderWritableSchema($writable, [$pkCol], $pkCol, $schema['pkSchema']);
        $deleteSchema  = $this->renderSchema([
            $pkCol => array_merge($schema['pkSchema'], ['description' => ucfirst($snake) . ' ' . $pkCol . ' to delete']),
        ], [$pkCol]);

        $ucSnake  = str_replace('_', ' ', ucwords($snake, '_'));
        $ucSnakePl = str_replace('_', ' ', ucwords($snakePl, '_'));

        $lines   = [];
        $lines[] = '<?php';
        $lines[] = $nsDecl;
        $lines[] = '';
        $lines[] = "class {$name}McpController extends AppMcpController";
        $lines[] = '{';

        // list tool
        $lines[] = "    #[McpTool(";
        $lines[] = "        name: 'list_{$snakePl}',";
        $lines[] = "        description: 'Return a paginated list of {$snakePl} from the {$table} table.',";
        $lines[] = "        inputSchema: {$listSchema}";
        $lines[] = "    )]";
        $lines[] = "    public function list" . ucfirst($this->camel($snakePl)) . "(array \$params): array";
        $lines[] = "    {";
        $lines[] = "        \$limit  = (int) (\$params['limit']  ?? 20);";
        $lines[] = "        \$offset = (int) (\$params['offset'] ?? 0);";
        $lines[] = "        return (new {$dsClass}())->find([], \$limit, \$offset, '{$pkCol}', 'DESC');";
        $lines[] = "    }";
        $lines[] = '';

        // get tool
        $lines[] = "    #[McpTool(";
        $lines[] = "        name: 'get_{$snake}',";
        $lines[] = "        description: 'Fetch a single {$snake} by {$pkCol}.',";
        $lines[] = "        inputSchema: {$pkSchema}";
        $lines[] = "    )]";
        $lines[] = "    public function get" . ucfirst($this->camel($snake)) . "(array \$params): array";
        $lines[] = "    {";
        $lines[] = "        \$row = (new {$dsClass}())->read(\$params['{$pkCol}']);";
        $lines[] = "        if (!\$row) throw new \\RuntimeException('" . ucfirst($snake) . " not found: ' . \$params['{$pkCol}']);";
        $lines[] = "        return \$row;";
        $lines[] = "    }";
        $lines[] = '';

        // create tool
        $lines[] = "    #[McpTool(";
        $lines[] = "        name: 'create_{$snake}',";
        $lines[] = "        description: 'Create a new {$snake} in the {$table} table.',";
        $lines[] = "        inputSchema: {$createSchema}";
        $lines[] = "    )]";
        $lines[] = "    public function create" . ucfirst($this->camel($snake)) . "(array \$params): array";
        $lines[] = "    {";
        $lines[] = "        \$id = (new {$dsClass}())->save(\$params);";
        $lines[] = "        return ['{$pkCol}' => \$id, 'created' => true];";
        $lines[] = "    }";
        $lines[] = '';

        // update tool
        $lines[] = "    #[McpTool(";
        $lines[] = "        name: 'update_{$snake}',";
        $lines[] = "        description: 'Update an existing {$snake} by {$pkCol}.',";
        $lines[] = "        inputSchema: {$updateSchema}";
        $lines[] = "    )]";
        $lines[] = "    public function update" . ucfirst($this->camel($snake)) . "(array \$params): array";
        $lines[] = "    {";
        $lines[] = "        \$pk  = \$params['{$pkCol}'];";
        $lines[] = "        \$row = (new {$dsClass}())->read(\$pk);";
        $lines[] = "        if (!\$row) throw new \\RuntimeException('" . ucfirst($snake) . " not found: ' . \$pk);";
        $lines[] = "        (new {$dsClass}())->save(\$params);";
        $lines[] = "        return ['{$pkCol}' => \$pk, 'updated' => true];";
        $lines[] = "    }";
        $lines[] = '';

        // delete tool
        $lines[] = "    #[McpTool(";
        $lines[] = "        name: 'delete_{$snake}',";
        $lines[] = "        description: 'Delete a {$snake} by {$pkCol}.',";
        $lines[] = "        inputSchema: {$deleteSchema}";
        $lines[] = "    )]";
        $lines[] = "    public function delete" . ucfirst($this->camel($snake)) . "(array \$params): array";
        $lines[] = "    {";
        $lines[] = "        (new {$dsClass}())->delete(['{$pkCol}' => \$params['{$pkCol}']]);";
        $lines[] = "        return ['deleted' => true];";
        $lines[] = "    }";
        $lines[] = '';

        // resource
        $lines[] = "    #[McpResource(";
        $lines[] = "        uri: '{$snakePl}://list',";
        $lines[] = "        name: '{$ucSnakePl} List',";
        $lines[] = "        description: 'The 10 most recent {$snakePl} as a JSON array.'";
        $lines[] = "    )]";
        $lines[] = "    public function {$this->camel($snake)}ListResource(array \$params): array";
        $lines[] = "    {";
        $lines[] = "        \$rows = (new {$dsClass}())->find([], 10, 0, '{$pkCol}', 'DESC');";
        $lines[] = "        return ['contents' => [['type' => 'text', 'text' => json_encode(\$rows, JSON_PRETTY_PRINT)]]];";
        $lines[] = "    }";

        $lines[] = '}';
        $lines[] = '';

        return implode("\n", $lines);
    }

    private function buildStub(string $name): string
    {
        $snake   = $this->snake($name);
        $snakePl = $snake . 's';

        $ns     = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl = $ns ? "namespace {$ns}\\Controllers;\n\nuse Taphra\\Ai\\Mcp\\McpTool;\nuse Taphra\\Ai\\Mcp\\McpResource;\nuse Taphra\\Ai\\Mcp\\McpPrompt;" : "use Taphra\\Ai\\Mcp\\McpTool;\nuse Taphra\\Ai\\Mcp\\McpResource;\nuse Taphra\\Ai\\Mcp\\McpPrompt;";

        $ucSnakePl = str_replace('_', ' ', ucwords($snakePl, '_'));

        return implode("\n", [
            '<?php',
            $nsDecl,
            '',
            "class {$name}McpController extends AppMcpController",
            '{',
            "    #[McpTool(",
            "        name: 'list_{$snakePl}',",
            "        description: 'Return a list of {$snakePl}.',",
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
            "        name: 'get_{$snake}',",
            "        description: 'Fetch a single {$snake} by id.',",
            "        inputSchema: [",
            "            'type'       => 'object',",
            "            'properties' => [",
            "                'id' => ['type' => 'integer', 'description' => ucfirst('{$snake}') . ' ID'],",
            "            ],",
            "            'required' => ['id'],",
            "        ]",
            "    )]",
            "    public function get" . ucfirst($this->camel($snake)) . "(array \$params): array",
            '    {',
            "        // TODO: implement",
            "        return [];",
            '    }',
            '',
            "    #[McpResource(",
            "        uri: '{$snakePl}://list',",
            "        name: '{$ucSnakePl} List',",
            "        description: 'Recent {$snakePl} as JSON.'",
            "    )]",
            "    public function {$this->camel($snake)}ListResource(array \$params): array",
            '    {',
            "        return ['contents' => [['type' => 'text', 'text' => '[]']]];",
            '    }',
            '',
            "    #[McpPrompt(",
            "        name: 'describe_{$snake}',",
            "        description: 'Generate a prompt asking the model to describe a {$snake}.'",
            "    )]",
            "    public function describe" . ucfirst($this->camel($snake)) . "Prompt(array \$params): array",
            '    {',
            "        return ['messages' => [['role' => 'user', 'content' => [",
            "            ['type' => 'text', 'text' => 'Describe this {$snake}: ' . json_encode(\$params)],",
            "        ]]]];",
            '    }',
            '}',
            '',
        ]);
    }

    // ── inputSchema rendering helpers ────────────────────────────────────────

    /**
     * Render an inputSchema array literal with inline property definitions.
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
            $desc   = $def['description'] ?? ucwords(str_replace('_', ' ', $col));
            $type   = $def['type'];
            $extras = isset($def['format']) ? ", 'format' => '{$def['format']}'" : '';
            $lines[] = "                '{$col}' => ['type' => '{$type}'{$extras}, 'description' => '{$desc}'],";
        }
        $lines[] = "            ],";
        if (!empty($required)) {
            $reqStr  = implode("', '", $required);
            $lines[] = "            'required' => ['{$reqStr}'],";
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

    private function camel(string $snake): string
    {
        return lcfirst(str_replace('_', '', ucwords($snake, '_')));
    }

    // ── Next steps output ────────────────────────────────────────────────────

    private function printNextSteps(string $name, OutputInterface $output): void
    {
        $output->writeln('');
        $output->writeln('Next steps:');
        $output->writeln('  1. Register in <comment>app/Controllers/McpController.php</comment>:');
        $output->writeln("       \$this->discovery->discover(new {$name}McpController());");
        $output->writeln('  2. Start the server:');
        $output->writeln('       <comment>php taphra mcp:serve</comment>');
    }
}
