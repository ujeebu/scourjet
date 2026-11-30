<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;
use Taphra\Api\ApiAnnotation;

/**
 * `php taphra route:openapi [--output=docs/openapi.yaml] [--format=yaml|json]`
 *
 * Scans all controller files for @ApiRoute / @ApiParam / @ApiResponse /
 * @ApiTag / @ApiBody / @ApiSecurity docblock annotations and emits an
 * OpenAPI 3.0.3 spec.
 *
 * --- Annotating a controller ---
 *
 *   class ApiUserController extends AppRestController {
 *
 *     /**
 *      * @ApiTag("Users")
 *      * @ApiRoute(method="GET", path="/api/v1/users", summary="List all users")
 *      * @ApiParam(name="page", in="query", type="integer", description="Page number")
 *      * @ApiResponse(status=200, description="User list")
 *      * @ApiResponse(status=401, description="Unauthorized")
 *      * @ApiSecurity("bearerAuth")
 *      {@*}
 *     public function index() { ... }
 *
 *     /**
 *      * @ApiTag("Users")
 *      * @ApiRoute(method="POST", path="/api/v1/users", summary="Create a user")
 *      * @ApiBody(description="New user payload", required="true")
 *      * @ApiResponse(status=201, description="Created")
 *      * @ApiResponse(status=422, description="Validation error")
 *      * @ApiSecurity("bearerAuth")
 *      {@*}
 *     public function create() { ... }
 *   }
 */
#[AsCommand(name: 'route:openapi')]
class RouteOpenApiCommand extends Command
{
    protected static $defaultName = 'route:openapi';

    /**
     * Declare the --output, --format, --title and --api-version options.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate an OpenAPI 3.0 spec from @Api* controller annotations')
            ->addOption('output', 'o', InputOption::VALUE_OPTIONAL, 'Output file path', 'docs/openapi.yaml')
            ->addOption('format', 'f', InputOption::VALUE_OPTIONAL, 'Output format: yaml or json', 'yaml')
            ->addOption('title',  null, InputOption::VALUE_OPTIONAL, 'API title', 'Taphra API')
            // Not --version: the console application owns that option (-V).
            ->addOption('api-version', null, InputOption::VALUE_OPTIONAL, 'API version (info.version)', '1.0.0');
    }

    /**
     * Read the @Api* annotations of the controllers in APP_CTRL_PATH and write them
     * as an OpenAPI 3.0.3 spec, in YAML unless --format=json. The output path is
     * relative to the working directory and its folder is created when missing.
     * Finding no annotated route is a success and writes nothing.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_CTRL_PATH')) {
            $output->writeln('<error>APP_CTRL_PATH is not defined. Run from the app root.</error>');
            return Command::FAILURE;
        }

        $format     = strtolower((string) $input->getOption('format'));
        $outputPath = (string) $input->getOption('output');
        $title      = (string) $input->getOption('title');
        $version    = (string) $input->getOption('api-version');

        // ── 1. Collect annotated methods ──────────────────────────────────────

        $operations = $this->scanControllers(APP_CTRL_PATH, $output);

        if (empty($operations)) {
            $output->writeln('<comment>No @ApiRoute annotations found. Nothing to export.</comment>');
            return Command::SUCCESS;
        }

        $output->writeln('<info>Found ' . count($operations) . ' API operation(s).</info>');

        // ── 2. Build OpenAPI structure ────────────────────────────────────────

        $spec = $this->buildSpec($operations, $title, $version);

        // ── 3. Serialise ──────────────────────────────────────────────────────

        if ($format === 'json') {
            $serialised = json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } else {
            $serialised = Yaml::dump($spec, 8, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
        }

        // ── 4. Write output ───────────────────────────────────────────────────

        $dir = dirname($outputPath);
        if ($dir !== '.' && !is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents($outputPath, $serialised);
        $output->writeln('<info>OpenAPI spec written to:</info> ' . realpath($outputPath));

        return Command::SUCCESS;
    }

    // -------------------------------------------------------------------------
    // Scanner
    // -------------------------------------------------------------------------

    /**
     * Scan all PHP files under $ctrlPath, include them (classmap), then
     * reflect every class and look for @Api* annotations.
     *
     * @return array  List of ['annotation' => [...], 'class' => string, 'method' => string]
     */
    private function scanControllers(string $ctrlPath, OutputInterface $output): array
    {
        $operations = [];

        $files = $this->globRecursive($ctrlPath, '*.php');

        foreach ($files as $file) {
            $before = get_declared_classes();

            // Load the file so the class becomes available to reflection
            try {
                /** @noinspection PhpIncludeInspection */
                include_once $file;
            } catch (\Throwable $e) {
                $output->writeln('<comment>Skipping ' . basename($file) . ': ' . $e->getMessage() . '</comment>');
                continue;
            }

            $after    = get_declared_classes();
            $newClasses = array_diff($after, $before);

            foreach ($newClasses as $className) {
                try {
                    $rc = new \ReflectionClass($className);
                } catch (\Throwable $e) {
                    continue;
                }

                if ($rc->isAbstract() || $rc->isInterface()) {
                    continue;
                }

                foreach ($rc->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                    if ($method->getDeclaringClass()->getName() !== $className) {
                        continue; // skip inherited methods
                    }

                    $ann = ApiAnnotation::parseMethod($method);
                    if ($ann !== null) {
                        $operations[] = [
                            'annotation'   => $ann,
                            'class'        => $className,
                            'method'       => $method->getName(),
                            'formRequest'  => $this->detectFormRequest($method),
                        ];
                    }
                }
            }
        }

        return $operations;
    }

    // -------------------------------------------------------------------------
    // Spec builder
    // -------------------------------------------------------------------------

    private function buildSpec(array $operations, string $title, string $version): array
    {
        $paths = [];

        foreach ($operations as $op) {
            $ann    = $op['annotation'];
            $route  = $ann['route'];
            $path   = $route['path']        ?? '/unknown';
            $method = strtolower($route['method'] ?? 'get');

            $operation = [];

            // Summary / description
            if (!empty($route['summary']))     $operation['summary']     = $route['summary'];
            if (!empty($route['description'])) $operation['description'] = $route['description'];

            // operationId from class + method name
            $operation['operationId'] = lcfirst($op['class']) . '_' . $op['method'];

            // Tags
            if (!empty($ann['tags'])) {
                $operation['tags'] = $ann['tags'];
            }

            // Parameters
            if (!empty($ann['params'])) {
                $operation['parameters'] = array_map(function (array $p): array {
                    $param = [
                        'name'     => $p['name'],
                        'in'       => $p['in'] ?? 'query',
                        'required' => (bool) ($p['required'] ?? ($p['in'] === 'path')),
                    ];
                    if (!empty($p['description'])) $param['description'] = $p['description'];
                    $param['schema'] = ['type' => $p['type'] ?? 'string'];
                    return $param;
                }, $ann['params']);
            }

            // Request body — prefer @ApiBody annotation; fall back to FormRequest schema
            $formRequestClass = $op['formRequest'] ?? null;
            if ($ann['body'] !== null) {
                $body = $ann['body'];
                $schema = !empty($body['schema'])
                    ? ['$ref' => '#/components/schemas/' . $body['schema']]
                    : ($formRequestClass !== null
                        ? $this->schemaFromFormRequest($formRequestClass)
                        : ['type' => 'object']);
                $operation['requestBody'] = [
                    'required'    => (bool) ($body['required'] ?? true),
                    'description' => $body['description'] ?? '',
                    'content'     => ['application/json' => ['schema' => $schema]],
                ];
            } elseif ($formRequestClass !== null) {
                $operation['requestBody'] = [
                    'required' => true,
                    'content'  => [
                        'application/json' => [
                            'schema' => $this->schemaFromFormRequest($formRequestClass),
                        ],
                    ],
                ];
            }

            // Responses
            if (!empty($ann['responses'])) {
                $operation['responses'] = [];
                foreach ($ann['responses'] as $r) {
                    $status = (string) ($r['status'] ?? 200);
                    $operation['responses'][$status] = [
                        'description' => $r['description'] ?? '',
                    ];
                }
            } else {
                $operation['responses'] = ['200' => ['description' => 'Success']];
            }

            // Security
            if (!empty($ann['security'])) {
                $operation['security'] = array_map(
                    function (string $s): array { return [$s => []]; },
                    $ann['security']
                );
            }

            $paths[$path][$method] = $operation;
        }

        // Collect unique tags for the top-level tags section
        $tagNames = [];
        foreach ($operations as $op) {
            foreach ($op['annotation']['tags'] as $tag) {
                $tagNames[$tag] = true;
            }
        }

        $spec = [
            'openapi' => '3.0.3',
            'info'    => [
                'title'   => $title,
                'version' => $version,
            ],
            'paths'   => $paths,
        ];

        if (!empty($tagNames)) {
            $spec['tags'] = array_map(
                function (string $name): array { return ['name' => $name]; },
                array_keys($tagNames)
            );
        }

        // Default security schemes
        $spec['components'] = [
            'securitySchemes' => [
                'bearerAuth' => [
                    'type'         => 'http',
                    'scheme'       => 'bearer',
                    'bearerFormat' => 'JWT',
                ],
            ],
        ];

        return $spec;
    }

    // -------------------------------------------------------------------------
    // FormRequest helpers
    // -------------------------------------------------------------------------

    /**
     * Return the fully-qualified FormRequest class name if any parameter of
     * $method is type-hinted as a FormRequest subclass, or null otherwise.
     *
     * @param  \ReflectionMethod $method
     * @return string|null
     */
    private function detectFormRequest(\ReflectionMethod $method): ?string
    {
        foreach ($method->getParameters() as $param) {
            $type = $param->getType();
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $type->getName();
                if (is_subclass_of($typeName, \Taphra\FormRequest::class)) {
                    return $typeName;
                }
            }
        }
        return null;
    }

    /**
     * Build a JSON Schema `object` node from a FormRequest's rules() array.
     *
     * Supported rule → schema mappings:
     *   required                → field listed in `required`
     *   nullable                → adds null to type
     *   integer                 → type: integer
     *   numeric                 → type: number
     *   boolean                 → type: boolean
     *   email                   → type: string, format: email
     *   url                     → type: string, format: uri
     *   date                    → type: string, format: date
     *   min:N  (on integer)     → minimum: N
     *   min:N  (on string)      → minLength: N
     *   max:N  (on integer)     → maximum: N
     *   max:N  (on string)      → maxLength: N
     *   in:a,b,c                → enum: [a, b, c]
     *   regex:/pattern/         → pattern: pattern
     *
     * @param  string $class  Fully-qualified FormRequest subclass
     * @return array<string, mixed>  OpenAPI schema object
     */
    private function schemaFromFormRequest(string $class): array
    {
        try {
            $instance = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            // Call rules() on the instance to get the rules array
            $rules = (new \ReflectionMethod($class, 'rules'))->invoke($instance);
        } catch (\Throwable $e) {
            return ['type' => 'object'];
        }

        if (!is_array($rules) || empty($rules)) {
            return ['type' => 'object'];
        }

        $properties = [];
        $required   = [];

        foreach ($rules as $field => $ruleSet) {
            // normalise to array of rule strings
            if (is_string($ruleSet)) {
                $ruleSet = explode('|', $ruleSet);
            }

            $prop     = ['type' => 'string']; // default
            $nullable = false;
            $isNum    = false;

            foreach ($ruleSet as $rule) {
                $rule  = trim((string) $rule);
                $parts = explode(':', $rule, 2);
                $name  = strtolower($parts[0]);
                $arg   = $parts[1] ?? '';

                switch ($name) {
                    case 'required':
                        $required[] = $field;
                        break;
                    case 'nullable':
                        $nullable = true;
                        break;
                    case 'integer':
                        $prop['type'] = 'integer';
                        $isNum = true;
                        break;
                    case 'numeric':
                        $prop['type'] = 'number';
                        $isNum = true;
                        break;
                    case 'boolean':
                        $prop['type'] = 'boolean';
                        break;
                    case 'email':
                        $prop['type']   = 'string';
                        $prop['format'] = 'email';
                        break;
                    case 'url':
                        $prop['type']   = 'string';
                        $prop['format'] = 'uri';
                        break;
                    case 'date':
                        $prop['type']   = 'string';
                        $prop['format'] = 'date';
                        break;
                    case 'min':
                        if ($arg !== '') {
                            $prop[$isNum ? 'minimum' : 'minLength'] = (int) $arg;
                        }
                        break;
                    case 'max':
                        if ($arg !== '') {
                            $prop[$isNum ? 'maximum' : 'maxLength'] = (int) $arg;
                        }
                        break;
                    case 'in':
                        if ($arg !== '') {
                            $prop['enum'] = explode(',', $arg);
                        }
                        break;
                    case 'regex':
                        // strip surrounding delimiters, e.g. /^[a-z]+$/
                        $pattern = $arg;
                        if (strlen($pattern) >= 2 && $pattern[0] === '/') {
                            $last = strrpos($pattern, '/');
                            if ($last > 0) {
                                $pattern = substr($pattern, 1, $last - 1);
                            }
                        }
                        $prop['pattern'] = $pattern;
                        break;
                }
            }

            if ($nullable) {
                // OpenAPI 3.0 nullable flag
                $prop['nullable'] = true;
            }

            $properties[$field] = $prop;
        }

        $schema = [
            'type'       => 'object',
            'properties' => $properties,
        ];

        if (!empty($required)) {
            $schema['required'] = array_values(array_unique($required));
        }

        return $schema;
    }

    // -------------------------------------------------------------------------
    // Utility
    // -------------------------------------------------------------------------

    /** Recursive glob. */
    private function globRecursive(string $dir, string $pattern): array
    {
        $files = glob(rtrim($dir, '/') . '/' . $pattern) ?: [];
        foreach (glob(rtrim($dir, '/') . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
            $files = array_merge($files, $this->globRecursive($sub, $pattern));
        }
        return $files;
    }
}
