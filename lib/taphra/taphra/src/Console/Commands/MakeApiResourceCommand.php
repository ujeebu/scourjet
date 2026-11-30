<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\AppBaseClass;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:api-resource <Name> [--prefix=/api/v1] [--connection=app_master]`
 *
 * Scaffolds a complete REST resource in one command:
 *   • app/Controllers/Api<Name>Controller.php    (extends AppRestController,
 *     which is written too when the app has none)
 *   • app/DataStores/<Name>DataStore.php
 *
 * Also prints the routes.yml snippet to add, one section per HTTP method:
 *
 *   GET:
 *     /api/v1/users:          apiUser/index
 *     /api/v1/users/{id:\d+}: apiUser/show
 *   POST:
 *     /api/v1/users:          apiUser/create
 *   ...
 */
#[AsCommand(name: 'make:api-resource')]
class MakeApiResourceCommand extends Command
{
    protected static $defaultName = 'make:api-resource';

    /**
     * Declare the name argument and the --prefix (default /api/v1), --connection
     * (default app_master) and --no-datastore options.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Scaffold a REST API resource (controller + DataStore)')
            ->addArgument('name',       InputArgument::REQUIRED, 'Resource name in StudlyCaps (e.g. User, BlogPost)')
            ->addOption('prefix',       'p', InputOption::VALUE_OPTIONAL, 'Route prefix (e.g. /api/v1)', '/api/v1')
            ->addOption('connection',   'c', InputOption::VALUE_OPTIONAL, 'Database connection key', 'app_master')
            ->addOption('no-datastore', null, InputOption::VALUE_NONE, 'Skip DataStore generation');
    }

    /**
     * Write Api<Name>Controller.php in APP_CTRL_PATH and, unless --no-datastore is
     * given, app/DataStores/<Name>DataStore.php (kept when it exists), then print
     * the routes to add. AppRestController is written first when the app lacks it.
     * The table is the snake_case name plus "s" (BlogPost gives blog_posts). Fails
     * when the controller exists; a bad name, prefix or connection returns INVALID.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH') || !defined('APP_CTRL_PATH')) {
            $output->writeln('<error>APP_PATH / APP_CTRL_PATH not defined. Run from the app root.</error>');
            return Command::FAILURE;
        }

        $name       = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
        $prefix     = rtrim((string) $input->getOption('prefix'), '/');
        $conn       = (string) $input->getOption('connection');
        $skipDs     = (bool) $input->getOption('no-datastore');
        if (!GeneratorInput::isRoutePrefix($prefix)) {
            $output->writeln(GeneratorInput::valueError('route prefix', $prefix, '--prefix=/api/v1'));
            return Command::INVALID;
        }
        if (!GeneratorInput::isConnection($conn)) {
            $output->writeln(GeneratorInput::valueError('connection name', $conn, '--connection=app_master'));
            return Command::INVALID;
        }
        $tableName  = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $name)) . 's'; // StudlyCaps → snake_case plural
        $routeBase  = '/' . $tableName;

        // ── Controller ────────────────────────────────────────────────────────

        $ctrlFile = APP_CTRL_PATH . DIRECTORY_SEPARATOR . "Api{$name}Controller.php";

        if (file_exists($ctrlFile)) {
            $output->writeln("<error>Controller already exists: {$ctrlFile}</error>");
            return Command::FAILURE;
        }

        if (AppBaseClass::restController($output) === false) {
            return Command::FAILURE;
        }

        $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        file_put_contents($ctrlFile, $this->controllerStub($name, $tableName, $prefix, $ns));
        $output->writeln("<info>Controller created:</info> {$ctrlFile}");

        // ── DataStore ─────────────────────────────────────────────────────────

        if (!$skipDs) {
            $dsDir  = APP_PATH . DIRECTORY_SEPARATOR . 'DataStores';
            $dsFile = $dsDir . DIRECTORY_SEPARATOR . "{$name}DataStore.php";

            if (!is_dir($dsDir)) {
                mkdir($dsDir, 0755, true);
            }

            if (file_exists($dsFile) || file_exists($dsDir . DIRECTORY_SEPARATOR . "{$name}DataStore.class.php")) {
                $output->writeln("<comment>DataStore already exists, skipping:</comment> {$dsFile}");
            } else {
                file_put_contents($dsFile, $this->datastoreStub($name, $tableName, $conn, $ns));
                $output->writeln("<info>DataStore created:</info> {$dsFile}");
            }
        }

        // ── Routes hint ───────────────────────────────────────────────────────

        $target = 'api' . $name;
        $list   = "{$prefix}{$routeBase}";
        $one    = "{$prefix}{$routeBase}/{id:\d+}";
        $width  = strlen($one) + 2;
        $line   = static fn(string $path, string $action): string => '    ' . str_pad($path . ':', $width) . "{$target}/{$action}";

        $output->writeln('');
        $output->writeln('<comment>Add to app/Config/routes.yml (merge into the method sections you already have):</comment>');
        $output->writeln('');
        foreach ([
            'GET'    => [[$list, 'index'], [$one, 'show']],
            'POST'   => [[$list, 'create']],
            'PUT'    => [[$one, 'update']],
            'DELETE' => [[$one, 'delete']],
        ] as $method => $routes) {
            $output->writeln("  {$method}:");
            foreach ($routes as [$path, $action]) {
                $output->writeln($line($path, $action));
            }
        }
        $output->writeln('');

        return Command::SUCCESS;
    }

    // -------------------------------------------------------------------------
    // Stubs
    // -------------------------------------------------------------------------

    private function controllerStub(string $name, string $table, string $prefix, string $ns = ''): string
    {
        $lcName  = lcfirst($name);
        $fullGet = $prefix . '/' . $table;
        $nsDecl  = $ns ? "namespace {$ns}\\Controllers;\n\nuse {$ns}\\DataStores\\{$name}DataStore;\n" : '';

        return <<<PHP
<?php
{$nsDecl}
/**
 * REST API resource: {$name}
 *
 * Routes (add to routes.yml, one section per HTTP method):
 *   GET    {$fullGet}           → index   (list)
 *   GET    {$fullGet}/{id}      → show    (single record)
 *   POST   {$fullGet}           → create
 *   PUT    {$fullGet}/{id}      → update
 *   DELETE {$fullGet}/{id}      → delete
 */
class Api{$name}Controller extends AppRestController {

  /**
   * @ApiTag("{$name}")
   * @ApiRoute(method="GET", path="{$fullGet}", summary="List {$table}")
   * @ApiParam(name="page", in="query", type="integer", description="Page number (default 1)")
   * @ApiParam(name="per_page", in="query", type="integer", description="Items per page (default 20)")
   * @ApiResponse(status=200, description="Paginated list")
   * @ApiSecurity("bearerAuth")
   */
  public function index() {
    \$page    = max(1, (int) (\$_GET['page']     ?? 1));
    \$perPage = min(100, max(1, (int) (\$_GET['per_page'] ?? 20)));

    \$result = (new {$name}DataStore())->query()
        ->orderBy('id', 'DESC')
        ->paginate(\$perPage, \$page);

    return \$this->json([
      'data'      => \$result->items,
      'total'     => \$result->total,
      'per_page'  => \$result->perPage,
      'page'      => \$result->currentPage,
      'last_page' => \$result->lastPage,
    ]);
  }

  // ---------------------------------------------------------------------------

  /**
   * @ApiTag("{$name}")
   * @ApiRoute(method="GET", path="{$fullGet}/{id}", summary="Get a single {$lcName}")
   * @ApiParam(name="id", in="path", type="integer", required="true")
   * @ApiResponse(status=200, description="Resource found")
   * @ApiResponse(status=404, description="Not found")
   * @ApiSecurity("bearerAuth")
   */
  public function show(\$id) {
    \$record = {$name}DataStore::findById((int) \$id);
    if (!\$record) {
      return \$this->apiError(404, '{$name} not found.');
    }
    return \$this->json(\$record);
  }

  // ---------------------------------------------------------------------------

  /**
   * @ApiTag("{$name}")
   * @ApiRoute(method="POST", path="{$fullGet}", summary="Create a {$lcName}")
   * @ApiBody(description="{$name} payload", required="true")
   * @ApiResponse(status=201, description="Created")
   * @ApiResponse(status=422, description="Validation error")
   * @ApiSecurity("bearerAuth")
   */
  public function create() {
    \$body = \$this->body();

    // Validate before saving, for example:
    // \$v = \\Taphra\\Validator::make(\$body, ['title' => 'required|max:200']);
    // if (\$v->validate()->fails()) {
    //   return \$this->apiError(422, 'Validation failed', ['errors' => \$v->errors()]);
    // }

    // Only mass-assignable columns are written (see {$name}DataStore::\$fillable).
    \$record = {$name}DataStore::create(\$body);

    return \$this->created(\$record, '{$fullGet}/' . \$record['id']);
  }

  // ---------------------------------------------------------------------------

  /**
   * @ApiTag("{$name}")
   * @ApiRoute(method="PUT", path="{$fullGet}/{id}", summary="Update a {$lcName}")
   * @ApiParam(name="id", in="path", type="integer", required="true")
   * @ApiBody(description="Fields to update")
   * @ApiResponse(status=200, description="Updated")
   * @ApiResponse(status=404, description="Not found")
   * @ApiSecurity("bearerAuth")
   */
  public function update(\$id) {
    \$id = (int) \$id;
    if (!{$name}DataStore::findById(\$id)) {
      return \$this->apiError(404, '{$name} not found.');
    }

    \$store = new {$name}DataStore();
    \$store->read(\$id);
    \$store->fill(\$this->body());
    \$store->save();

    return \$this->json({$name}DataStore::findById(\$id));
  }

  // ---------------------------------------------------------------------------

  /**
   * @ApiTag("{$name}")
   * @ApiRoute(method="DELETE", path="{$fullGet}/{id}", summary="Delete a {$lcName}")
   * @ApiParam(name="id", in="path", type="integer", required="true")
   * @ApiResponse(status=204, description="Deleted")
   * @ApiResponse(status=404, description="Not found")
   * @ApiSecurity("bearerAuth")
   */
  public function delete(\$id) {
    \$record = {$name}DataStore::findById((int) \$id);
    if (!\$record) {
      return \$this->apiError(404, '{$name} not found.');
    }

    \$record->delete();
    return \$this->noContent();
  }

  // ---------------------------------------------------------------------------

  /** The JSON request body as an array (empty when there is none). */
  private function body(): array {
    \$body = json_decode((string) file_get_contents('php://input'), true);
    return is_array(\$body) ? \$body : [];
  }
}

PHP;
    }

    /**
     * Source of <Name>DataStore: connection and table set, $fillable empty and
     * 'id' guarded, so a client can set every column but id until $fillable is
     * filled in.
     */
    private function datastoreStub(string $name, string $table, string $conn, string $ns = ''): string
    {
        $nsDecl = $ns ? "namespace {$ns}\\DataStores;\n\n" : '';

        return <<<PHP
<?php
{$nsDecl}class {$name}DataStore extends AppDataStore {

  var \$connection    = '{$conn}';
  var \$objectName   = '{$table}';
  var \$dataDefinition = false;

  // The columns a client may set through the API. While it is empty, every
  // column except those in \$guarded can be set.
  protected \$fillable = [];
  protected \$guarded  = ['id'];
  protected \$casts    = [
    // 'is_active' => 'bool',
    // 'settings'  => 'json',
  ];
}

PHP;
    }
}
