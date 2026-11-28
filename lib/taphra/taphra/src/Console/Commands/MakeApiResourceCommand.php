<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra make:api-resource <Name> [--prefix=/api/v1] [--connection=app_master]`
 *
 * Scaffolds a complete REST resource in one command:
 *   • app/Controllers/Api<Name>Controller.php    (extends AppRestController)
 *   • app/DataStores/<Name>DataStore.class.php
 *
 * Also prints the routes.yml snippet to add.
 *
 * Example:
 *   php taphra make:api-resource User --prefix=/api/v1
 *
 *   Creates:
 *     app/Controllers/ApiUserController.php
 *     app/DataStores/UserDataStore.class.php
 *
 *   Prints to console:
 *     # Add to app/Config/routes.yml → groups:
 *     api_v1:
 *       prefix: /api/v1
 *       routes:
 *         GET  /users:          ApiUserController/index
 *         GET  /users/{id:\d+}: ApiUserController/show
 *         POST /users:          ApiUserController/create
 *         ...
 */
#[AsCommand(name: 'make:api-resource')]
class MakeApiResourceCommand extends Command
{
    protected static $defaultName = 'make:api-resource';

    protected function configure(): void
    {
        $this
            ->setDescription('Scaffold a REST API resource (controller + DataStore)')
            ->addArgument('name',       InputArgument::REQUIRED, 'Resource name in StudlyCaps (e.g. User, BlogPost)')
            ->addOption('prefix',       'p', InputOption::VALUE_OPTIONAL, 'Route prefix (e.g. /api/v1)', '/api/v1')
            ->addOption('connection',   'c', InputOption::VALUE_OPTIONAL, 'Database connection key', 'app_master')
            ->addOption('no-datastore', null, InputOption::VALUE_NONE, 'Skip DataStore generation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH') || !defined('APP_CTRL_PATH')) {
            $output->writeln('<error>APP_PATH / APP_CTRL_PATH not defined. Run from the app root.</error>');
            return Command::FAILURE;
        }

        $name       = ucfirst($input->getArgument('name'));
        $prefix     = rtrim((string) $input->getOption('prefix'), '/');
        $conn       = (string) $input->getOption('connection');
        $skipDs     = (bool) $input->getOption('no-datastore');
        $tableName  = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $name)) . 's'; // StudlyCaps → snake_case plural
        $routeBase  = '/' . $tableName;

        // ── Controller ────────────────────────────────────────────────────────

        $ctrlFile = APP_CTRL_PATH . DIRECTORY_SEPARATOR . "Api{$name}Controller.php";

        if (file_exists($ctrlFile)) {
            $output->writeln("<error>Controller already exists: {$ctrlFile}</error>");
            return Command::FAILURE;
        }

        $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        file_put_contents($ctrlFile, $this->controllerStub($name, $tableName, $prefix, $ns));
        $output->writeln("<info>Controller created:</info> {$ctrlFile}");

        // ── DataStore ─────────────────────────────────────────────────────────

        if (!$skipDs) {
            $dsDir  = APP_PATH . DIRECTORY_SEPARATOR . 'DataStores';
            $dsFile = $dsDir . DIRECTORY_SEPARATOR . "{$name}DataStore.class.php";

            if (!is_dir($dsDir)) {
                mkdir($dsDir, 0755, true);
            }

            if (file_exists($dsFile)) {
                $output->writeln("<comment>DataStore already exists, skipping:</comment> {$dsFile}");
            } else {
                file_put_contents($dsFile, $this->datastoreStub($name, $tableName, $conn, $ns));
                $output->writeln("<info>DataStore created:</info> {$dsFile}");
            }
        }

        // ── Routes hint ───────────────────────────────────────────────────────

        $output->writeln('');
        $output->writeln('<comment>Add to app/Config/routes.yml (under groups:):</comment>');
        $output->writeln('');
        $output->writeln("  groups:");
        $output->writeln("    {$tableName}:");
        $output->writeln("      prefix: {$prefix}");
        $output->writeln("      routes:");
        $output->writeln("        GET {$routeBase}:           Api{$name}Controller/index");
        $output->writeln("        GET {$routeBase}/{{id:\\\\d+}}: Api{$name}Controller/show");
        $output->writeln("        POST {$routeBase}:          Api{$name}Controller/create");
        $output->writeln("        PUT {$routeBase}/{{id:\\\\d+}}:  Api{$name}Controller/update");
        $output->writeln("        DELETE {$routeBase}/{{id:\\\\d+}}: Api{$name}Controller/delete");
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
 * Routes (add to routes.yml → groups):
 *   GET    {$fullGet}           → index   (list)
 *   GET    {$fullGet}/{id}      → show    (single record)
 *   POST   {$fullGet}           → create
 *   PUT    {$fullGet}/{id}      → update
 *   DELETE {$fullGet}/{id}      → delete
 */
class Api{$name}Controller extends AppRestController {

  /** @var {$name}DataStore */
  private \${$lcName}Store;

  public function __construct() {
    \$this->{$lcName}Store = new {$name}DataStore();
  }

  // ---------------------------------------------------------------------------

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

    \$paginated = \$this->{$lcName}Store->query()
        ->orderBy('id', 'DESC')
        ->paginate(\$perPage, \$page);

    return \$this->json([
      'data'       => \$paginated->items(),
      'total'      => \$paginated->total(),
      'per_page'   => \$paginated->perPage(),
      'page'       => \$paginated->currentPage(),
      'last_page'  => \$paginated->lastPage(),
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
    \$record = \$this->{$lcName}Store->findOne(['id' => (int) \$id]);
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
    \$body = json_decode(file_get_contents('php://input'), true) ?? [];

    // TODO: validate \$body with Validator::make()
    // \$v = Validator::make(\$body, ['field' => 'required']);
    // if (\$v->validate()->fails()) {
    //   return \$this->apiError(422, 'Validation failed', ['errors' => \$v->errors()]);
    // }

    \$this->{$lcName}Store->create();
    \$this->{$lcName}Store->fill(\$body);
    \$id = \$this->{$lcName}Store->save();

    if (!\$id) {
      return \$this->apiError(500, 'Could not create {$lcName}.');
    }

    \$record = \$this->{$lcName}Store->findOne(['id' => \$id]);
    return \$this->created(\$record, '{$prefix}/{$table}/' . \$id);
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
    \$record = \$this->{$lcName}Store->findOne(['id' => (int) \$id]);
    if (!\$record) {
      return \$this->apiError(404, '{$name} not found.');
    }

    \$body = json_decode(file_get_contents('php://input'), true) ?? [];

    \$this->{$lcName}Store->read((int) \$id);
    \$this->{$lcName}Store->fill(\$body);
    \$this->{$lcName}Store->save();

    return \$this->json(\$this->{$lcName}Store->findOne(['id' => (int) \$id]));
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
    \$record = \$this->{$lcName}Store->findOne(['id' => (int) \$id]);
    if (!\$record) {
      return \$this->apiError(404, '{$name} not found.');
    }

    \$this->{$lcName}Store->delete(['id' => (int) \$id]);
    return \$this->noContent();
  }
}
PHP;
    }

    private function datastoreStub(string $name, string $table, string $conn, string $ns = ''): string
    {
        $nsDecl = $ns ? "namespace {$ns}\\DataStores;\n\n" : '';

        return <<<PHP
<?php
{$nsDecl}
class {$name}DataStore extends AppDataStore {

  var \$connection    = '{$conn}';
  var \$objectName   = '{$table}';
  var \$dataDefinition = false;

  protected \$fillable = [];  // add fillable column names, or leave empty to allow all
  protected \$casts    = [
    // 'is_active' => 'bool',
    // 'settings'  => 'json',
  ];
}
PHP;
    }
}
