<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Inflector;

/**
 * `php taphra make:crud <Name> [--table=name]`
 *
 * Generates all the boilerplate for a fully-wired CRUD resource:
 *   - app/DataStores/{Name}DataStore.php
 *   - app/Requests/{Name}FormRequest.php
 *   - app/Resources/{Name}Resource.php
 *   - app/Controllers/{Name}CrudController.php
 *
 * After running, copy the printed routes.yml snippet into your routes file.
 *
 * Example:
 *   php taphra make:crud User --table=users
 */
#[AsCommand(name: 'make:crud')]
class MakeCrudCommand extends Command
{
    protected static $defaultName = 'make:crud';

    protected function configure(): void
    {
        $this
            ->setDescription('Scaffold a complete CRUD resource (DataStore, FormRequest, ApiResource, Controller)')
            ->addArgument('name',  InputArgument::REQUIRED, 'Resource name in StudlyCaps (e.g. User, BlogPost)')
            ->addOption('table',  null, InputOption::VALUE_OPTIONAL, 'Database table name (default: snake_case plural of Name)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined — run this command from inside a Taphra app.</error>');
            return Command::FAILURE;
        }

        $name = ucfirst($input->getArgument('name'));
        $ns   = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $inflector = Inflector::getInstance();

        // Derive table name: BlogPost → blog_posts
        $snake = $inflector->tableize($name);            // blog_posts
        $table = $input->getOption('table') ?: $snake;
        $lower = strtolower($name);                      // used in route paths

        // Route prefix: BlogPost → /blog-posts
        $routePrefix = '/' . str_replace('_', '-', $snake);

        // Derive URL variable name: User → user_id, BlogPost → blog_post_id
        $idParam = $snake . '_id';    // overly verbose; use :id by convention
        // Actually just use :id — simpler and conventional
        $idParam = 'id';

        $files = [
            'DataStore'      => [
                'path' => APP_PATH . '/DataStores/' . $name . 'DataStore.php',
                'stub' => $this->datastoreStub($name, $table, $ns),
            ],
            'FormRequest'    => [
                'path' => APP_PATH . '/Requests/' . $name . 'FormRequest.php',
                'stub' => $this->formRequestStub($name, $ns),
            ],
            'ApiResource'    => [
                'path' => APP_PATH . '/Resources/' . $name . 'Resource.php',
                'stub' => $this->resourceStub($name, $ns),
            ],
            'CrudController' => [
                'path' => APP_PATH . '/Controllers/' . $name . 'CrudController.php',
                'stub' => $this->controllerStub($name, $ns),
            ],
        ];

        $created = 0;
        foreach ($files as $type => $info) {
            $path = $info['path'];
            $dir  = dirname($path);

            if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
                $output->writeln("<error>Cannot create directory: $dir</error>");
                continue;
            }

            if (file_exists($path)) {
                $output->writeln("<comment>Already exists — skipped: $path</comment>");
                continue;
            }

            file_put_contents($path, $info['stub']);
            $output->writeln("<info>Created {$type}:</info> $path");
            $created++;
        }

        // Print routes.yml snippet
        $output->writeln('');
        $output->writeln('<comment>Add these routes to app/Config/routes.yml:</comment>');
        $output->writeln('');
        $output->writeln(<<<ROUTES
  {$routePrefix}:            {$name}Crud/index
  {$routePrefix}/store:      {$name}Crud/store
  {$routePrefix}/:{$idParam}:       {$name}Crud/show
  {$routePrefix}/:{$idParam}/update:  {$name}Crud/update
  {$routePrefix}/:{$idParam}/destroy: {$name}Crud/destroy
ROUTES
        );

        $output->writeln('');
        $output->writeln('<info>Done.</info> ' . ($created > 0 ? "{$created} file(s) generated." : 'No new files created.'));

        return Command::SUCCESS;
    }

    // ── Stubs ─────────────────────────────────────────────────────────────────

    private function datastoreStub(string $name, string $table, string $ns = ''): string
    {
        $nsDecl = $ns ? "namespace {$ns}\\DataStores;\n\n" : '';

        return <<<PHP
<?php
{$nsDecl}class {$name}DataStore extends AppDataStore
{
    var \$objectName = '{$table}';

    // Declare \$fillable or \$guarded to control mass-assignment.
    // protected \$fillable = ['name', 'email'];

    // Declare casts for automatic type conversion.
    // protected \$casts = ['is_active' => 'bool', 'metadata' => 'json'];
}
PHP;
    }

    private function formRequestStub(string $name, string $ns = ''): string
    {
        $nsDecl = $ns ? "namespace {$ns}\\Requests;\n\n" : '';

        return <<<PHP
<?php
{$nsDecl}use Taphra\\FormRequest;

class {$name}FormRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // 'field' => 'required|max:255',
        ];
    }

    public function authorize(): bool
    {
        return true; // Replace with real auth check, e.g. Auth::check()
    }
}
PHP;
    }

    private function resourceStub(string $name, string $ns = ''): string
    {
        $nsDecl = $ns ? "namespace {$ns}\\Resources;\n\n" : '';

        return <<<PHP
<?php
{$nsDecl}use Taphra\\ApiResource;

class {$name}Resource extends ApiResource
{
    public function transform(array \$row): array
    {
        return [
            'id' => \$row['id'] ?? null,
            // Map additional fields here:
            // 'name' => \$row['name'],
        ];
    }
}
PHP;
    }

    private function controllerStub(string $name, string $ns = ''): string
    {
        $nsDecl  = $ns ? "namespace {$ns}\\Controllers;\n\n" : '';
        $useDecl = $ns
            ? "use {$ns}\\DataStores\\{$name}DataStore;\nuse {$ns}\\Requests\\{$name}FormRequest;\nuse {$ns}\\Resources\\{$name}Resource;\n"
            : '';

        return <<<PHP
<?php
{$nsDecl}{$useDecl}
class {$name}CrudController extends AppCrudController
{
    protected function datastoreClass(): string  { return {$name}DataStore::class; }
    protected function formRequestClass(): string { return {$name}FormRequest::class; }
    protected function resourceClass(): string   { return {$name}Resource::class; }

    // ── Optional overrides ────────────────────────────────────────────────

    // protected function perPage(): int { return 25; }

    // protected function searchable(): array { return ['name', 'email']; }

    // protected function sortable(): array { return ['id', 'created_at']; }

    // protected function defaultSort(): string    { return 'created_at'; }
    // protected function defaultSortDir(): string { return 'desc'; }

    // protected function indexConditions(): array { return ['active' => 1]; }

    // protected function afterStore(array \$row): void {
    //     // Event::emit('{$name}.created', \$row);
    // }
}
PHP;
    }
}
