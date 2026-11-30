<?php
namespace Taphra\Ai\Builder;

/**
 * The Taphra system prompt ("skill") injected into every builder LLM call.
 *
 * Combines two layers:
 *
 *   1. Static layer:  conventions, naming rules, real code patterns derived
 *                      directly from the framework and template apps.
 *
 *   2. Dynamic layer: scans the live project and injects current state:
 *                      next migration ID, existing tables, DataStores,
 *                      controllers, routes, DB driver, installed packages.
 *                      The agent never has to explore to discover these.
 */
class TaphraSkill
{
    /**
     * The system prompt for building: the Taphra conventions plus the live state of the project
     * at $projectRoot (next migration id, tables, DataStores, controllers, routes ...).
     */
    public static function prompt(string $projectRoot): string
    {
        return self::staticPrompt($projectRoot) . self::dynamicContext($projectRoot);
    }

    /**
     * System prompt for fix mode: same conventions + project state, but
     * instructs the agent to diagnose and repair rather than create.
     */
    public static function fixPrompt(string $projectRoot): string
    {
        return self::staticPrompt($projectRoot)
            . self::dynamicContext($projectRoot)
            . "\n\n## Your task: fix mode\n"
            . "You are diagnosing and fixing an error, NOT adding features or refactoring. "
            . "Make the **minimal change** required to resolve the error. "
            . "Use read_file to inspect any files you need to understand the problem, "
            . "then use update_file for a targeted change (or create_file to rewrite a whole file). "
            . "The user approves every change, so keep each one small and explain it. "
            . "After fixing, explain what was wrong and exactly what you changed.";
    }

    // ── Dynamic context ───────────────────────────────────────────────────────

    private static function dynamicContext(string $projectRoot): string
    {
        $parts = [];

        // ── Next migration ID ─────────────────────────────────────────────────
        $nextId = self::nextMigrationId($projectRoot);
        if ($nextId !== null) {
            $parts[] = "Next migration ID: **{$nextId}**; use this exact value as the numeric ID in the filename `migration_{$nextId}_Description.php` and class `Migrate_migration_{$nextId}_Description`.";
        }

        // ── Existing tables ───────────────────────────────────────────────────
        $tables = self::existingTables($projectRoot);
        if ($tables) {
            $parts[] = "Tables already created; do NOT create migrations for these:\n"
                      . implode(', ', $tables);
        }

        // ── Namespace and base classes ────────────────────────────────────────
        $ns = self::appNamespace($projectRoot);
        $parts[] = $ns !== null
            ? "App namespace: **{$ns}** (controllers in `{$ns}\\Controllers`, DataStores in `{$ns}\\DataStores`)."
            : 'App namespace: none (global classes loaded by a classmap).';
        $bases = self::baseClasses($projectRoot);
        $parts[] = $bases
            ? "Base classes in this project (extend these):\n" . implode("\n", array_map(fn($b) => "  - $b", $bases))
            : 'This project has no App* base classes: extend Taphra\\Controller, Taphra\\RestController and Taphra\\DataStore directly.';

        // ── Existing DataStores ───────────────────────────────────────────────
        $datastores = self::listDataStores($projectRoot);
        if ($datastores) {
            $lines = array_map(fn($d) => "  - $d", $datastores);
            $parts[] = "Existing DataStores (reference these directly; do not recreate them):\n"
                      . implode("\n", $lines);
        }

        // ── Existing controllers ──────────────────────────────────────────────
        $controllers = self::listControllers($projectRoot);
        if ($controllers) {
            $parts[] = "Existing controllers: " . implode(', ', $controllers);
        }

        // ── Current routes ────────────────────────────────────────────────────
        $routes = self::readRoutes($projectRoot);
        if ($routes !== null) {
            $parts[] = "Current routes.yml (add new routes to the method sections such as `GET:`; do not replace existing ones):\n"
                      . "```yaml\n{$routes}\n```";
        }

        // ── Database driver ───────────────────────────────────────────────────
        $driver = self::detectDbDriver($projectRoot);
        if ($driver) {
            $parts[] = "Database driver: **{$driver}**; use appropriate SQL syntax for this driver.";
        }

        // ── Installed packages ────────────────────────────────────────────────
        $packages = self::installedPackages($projectRoot);
        if ($packages) {
            $parts[] = "Installed packages: " . implode(', ', $packages);
        }

        return "\n\n## Current project state\n\n" . implode("\n\n", $parts);
    }

    // ── Scanners ──────────────────────────────────────────────────────────────

    /**
     * Returns the next migration ID to use.
     * Migration filenames: migration_{ID}_{Description}.php
     * ID is either a sequential integer or a 14-digit timestamp (YYYYMMDDHHmmss).
     *
     * For sequential IDs: returns max + 1.
     * For timestamp IDs: returns current timestamp.
     * When no migrations exist: returns null (no guidance needed).
     */
    private static function nextMigrationId(string $projectRoot): ?string
    {
        $dir = $projectRoot . '/app/Migrations';
        if (!is_dir($dir)) {
            return null;
        }

        $ids = [];
        foreach (glob($dir . '/migration_[0-9]*_*.php') ?: [] as $file) {
            if (preg_match('/migration_(\d+)_/', basename($file), $m)) {
                $ids[] = (int) $m[1];
            }
        }

        if (empty($ids)) {
            return null;
        }

        $max = max($ids);

        // Timestamp IDs are 14 digits (YYYYMMDDHHmmss)
        if ($max > 99999999) {
            return date('YmdHis');
        }

        // Sequential IDs
        return (string) ($max + 1);
    }

    /**
     * Extracts table names from migration files.
     * Looks for both:
     *   - CREATE TABLE [IF NOT EXISTS] tablename
     *   - SchemaBuilder ->create('tablename', ...)
     */
    private static function existingTables(string $projectRoot): array
    {
        $dir = $projectRoot . '/app/Migrations';
        if (!is_dir($dir)) {
            return [];
        }

        $tables = [];
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $src = file_get_contents($file);
            // CREATE TABLE IF NOT EXISTS tablename or CREATE TABLE tablename
            if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"]?([a-z_][a-z0-9_]*)[`"]?/i', $src, $m)) {
                foreach ($m[1] as $t) {
                    $tables[$t] = true;
                }
            }
            // SchemaBuilder: ->create('tablename', ...)
            if (preg_match_all('/->create\(\s*[\'"]([a-z_][a-z0-9_]*)[\'"]/', $src, $m)) {
                foreach ($m[1] as $t) {
                    $tables[$t] = true;
                }
            }
        }

        ksort($tables);
        return array_keys($tables);
    }

    /**
     * Returns DataStore class names with their table names (from $objectName).
     * Format: "PostDataStore (table: posts)"
     */
    private static function listDataStores(string $projectRoot): array
    {
        $dir = $projectRoot . '/app/DataStores';
        if (!is_dir($dir)) {
            return [];
        }

        $skip   = ['AppDataStore'];
        $result = [];

        foreach (self::classFiles($dir) as $class => $file) {
            if (in_array($class, $skip, true)) {
                continue;
            }
            $src = file_get_contents($file);
            // public $objectName = 'posts';
            if (preg_match('/\$objectName\s*=\s*[\'"]([a-z_][a-z0-9_]*)[\'"]/i', $src, $m)) {
                $result[] = "{$class} (table: {$m[1]})";
            } else {
                $result[] = $class;
            }
        }

        sort($result);
        return $result;
    }

    /**
     * Returns non-base controller class names.
     */
    private static function listControllers(string $projectRoot): array
    {
        $dir = $projectRoot . '/app/Controllers';
        if (!is_dir($dir)) {
            return [];
        }

        $skip   = ['AppController', 'AppRestController', 'AppCrudController', 'AppErrorController', 'AppMcpController', 'ApiController'];
        $result = [];

        foreach (self::classFiles($dir) as $class => $file) {
            if (in_array($class, $skip, true)) {
                continue;
            }
            $result[] = $class;
        }

        sort($result);
        return $result;
    }

    /**
     * Class files of a folder, both PSR-4 (Foo.php) and classmap (Foo.class.php) names.
     *
     * @return array<string, string> class name => file
     */
    private static function classFiles(string $dir): array
    {
        $out = [];
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $class = preg_replace('/(\.class)?\.php$/', '', basename($file));
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $class)) {
                $out[$class] = $file;
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Returns current routes.yml content (trimmed), or null if absent/empty.
     */
    private static function readRoutes(string $projectRoot): ?string
    {
        $file = $projectRoot . '/app/Config/routes.yml';
        if (!file_exists($file)) {
            return null;
        }
        $content = trim(file_get_contents($file));
        return $content !== '' ? $content : null;
    }

    /**
     * Detects database driver from app/Config/app.yml or app/Config/databases.yml.
     */
    private static function detectDbDriver(string $projectRoot): ?string
    {
        foreach (['app/Config/databases.yml', 'app/Config/app.yml'] as $rel) {
            $file = $projectRoot . '/' . $rel;
            if (!file_exists($file)) {
                continue;
            }
            $yaml = file_get_contents($file);
            if (preg_match('/\bdriver\s*:\s*(mysql|mariadb|sqlite|pgsql|mssql)\b/i', $yaml, $m)) {
                return strtolower($m[1]);
            }
        }
        return null;
    }

    /**
     * Returns relevant installed packages from composer.json.
     */
    private static function installedPackages(string $projectRoot): array
    {
        $file = $projectRoot . '/composer.json';
        if (!file_exists($file)) {
            return [];
        }

        $json = json_decode(file_get_contents($file), true);
        if (!isset($json['require']) || !is_array($json['require'])) {
            return [];
        }

        $interesting = [
            'taphra/',
            'firebase/php-jwt',
            'predis/predis',
            'phpmailer/phpmailer',
            'league/flysystem',
            'intervention/image',
        ];

        $result = [];
        foreach (array_keys($json['require']) as $pkg) {
            foreach ($interesting as $prefix) {
                if (str_starts_with($pkg, $prefix)) {
                    $result[] = $pkg;
                    break;
                }
            }
        }

        sort($result);
        return $result;
    }

    // ── Conventions of this project ───────────────────────────────────────────

    /**
     * Namespace root of the app's classes ("App" in the 1.0 skeleton), read
     * from the app's own controllers or composer.json; null when the app's
     * classes live in the global namespace (classmap apps).
     */
    public static function appNamespace(string $projectRoot): ?string
    {
        $dir = $projectRoot . '/app/Controllers';
        $files = array_merge(
            glob($dir . '/AppController.class.php') ?: [],
            glob($dir . '/AppController.php') ?: [],
            glob($dir . '/*.php') ?: []
        );
        foreach (array_unique($files) as $file) {
            $head = (string) @file_get_contents($file, false, null, 0, 4096);
            if (preg_match('/^\s*namespace\s+([A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*)\\\\Controllers\s*;/m', $head, $m)) {
                return $m[1];
            }
            if (preg_match('/^\s*class\s+\w+/m', $head)) {
                return null;   // a controller without a namespace: global classes
            }
        }

        $composer = json_decode((string) @file_get_contents($projectRoot . '/composer.json'), true);
        foreach ((array) ($composer['autoload']['psr-4'] ?? []) as $prefix => $path) {
            if (rtrim((string) (is_array($path) ? ($path[0] ?? '') : $path), '/') === 'app') {
                return rtrim((string) $prefix, '\\');
            }
        }
        return null;
    }

    /**
     * Base classes the project ships, as "AppController (app/Controllers/AppController.class.php)".
     *
     * @return string[]
     */
    private static function baseClasses(string $projectRoot): array
    {
        $found = [];
        foreach (['Controllers' => ['AppController', 'AppRestController', 'AppCrudController', 'AppMcpController'],
                  'DataStores'  => ['AppDataStore'],
                  'Models'      => ['AppModel']] as $dir => $classes) {
            foreach ($classes as $class) {
                foreach (['.class.php', '.php'] as $ext) {
                    if (is_file("{$projectRoot}/app/{$dir}/{$class}{$ext}")) {
                        $found[] = "{$class} (app/{$dir}/{$class}{$ext})";
                        break;
                    }
                }
            }
        }
        return $found;
    }

    // ── Static prompt ─────────────────────────────────────────────────────────

    private static function staticPrompt(string $projectRoot): string
    {
        $ns = self::appNamespace($projectRoot);

        // Namespace and import lines for the examples, or nothing for global classes.
        $head = static function (string $folder, array $uses) use ($ns): string {
            if ($ns === null) {
                $uses = array_filter($uses, static fn(string $u): bool => !str_starts_with($u, 'App\\'));
                $lines = array_map(static fn(string $u): string => "use {$u};", $uses);
                return "<?php\n" . ($lines ? "\n" . implode("\n", $lines) . "\n" : '');
            }
            $uses  = array_map(static fn(string $u): string => 'use ' . preg_replace('/^App\\\\/', $ns . '\\', $u) . ';', $uses);
            return "<?php\nnamespace {$ns}\\{$folder};\n" . ($uses ? "\n" . implode("\n", $uses) . "\n" : '');
        };

        if ($ns !== null) {
            $layout = <<<TXT
## Files and namespaces
Application classes use the `{$ns}` namespace with PSR-4 autoloading (`{$ns}\\` is `app/`). Every new class file starts with a namespace that matches its folder, and its file name is the class name plus `.php`, so it loads without any extra step:
- Controllers:  app/Controllers/PostController.php     `namespace {$ns}\\Controllers;`  class PostController
- DataStores:   app/DataStores/PostDataStore.php       `namespace {$ns}\\DataStores;`   class PostDataStore
- Requests:     app/Requests/CreatePostRequest.php     `namespace {$ns}\\Requests;`
- AI tools:     app/AiTools/WeatherTool.php            `namespace {$ns}\\AiTools;`
Files that are not autoloaded classes have no namespace:
- Migrations:   app/Migrations/migration_{ID}_{Desc}.php   class Migrate_migration_{ID}_{Desc}
- Views:        app/Views/{controller}/{action}.tpl.php    ({controller} = class name without "Controller", lower case: ApiPostsController uses app/Views/apiposts/)
- Layouts:      app/Layouts/default.lyt.php
- Routes:       app/Config/routes.yml
Classes in other namespaces need a `use` line: `use {$ns}\\DataStores\\PostDataStore;` in a controller, `use Taphra\\RestController;`, `use Taphra\\Criteria;`, `use Taphra\\Validator;`. Existing files that end in `.class.php` stay as they are.
TXT;
        } else {
            $layout = <<<'TXT'
## Files and classes
This app keeps its classes in the global namespace (no `namespace` line) and loads them with a classmap:
- Controllers:  app/Controllers/PostController.class.php   class PostController
- DataStores:   app/DataStores/PostDataStore.class.php     class PostDataStore
- Migrations:   app/Migrations/migration_{ID}_{Desc}.php   class Migrate_migration_{ID}_{Desc}
- Views:        app/Views/{controller}/{action}.tpl.php    ({controller} = class name without "Controller", lower case)
- Layouts:      app/Layouts/default.lyt.php
- Routes:       app/Config/routes.yml
Framework classes are written fully qualified (`\Taphra\Criteria`) or imported with `use`.
TXT;
        }

        $migration = <<<'PHP'
<?php

class Migrate_migration_20240301120000_CreatePostsTable
{
    // Property style: $up/$down hold raw SQL, $connection the connection key from databases.yml
    public $up = "
        CREATE TABLE IF NOT EXISTS posts (
            id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title      VARCHAR(255) NOT NULL,
            body       TEXT         NOT NULL,
            created_at DATETIME     NULL,
            updated_at DATETIME     NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ";

    public $down = "DROP TABLE IF EXISTS posts;";

    public $connection = 'app_master';
}
PHP;

        $datastore = $head('DataStores', []) . <<<'PHP'

class PostDataStore extends AppDataStore
{
    use \Taphra\Traits\Timestamps;          // fills created_at / updated_at

    public $objectName = 'posts';          // the table name ($objectName, not $tableName)

    protected $fillable = ['title', 'body'];  // the only fields save() accepts from input
}

// Usage:
$ds  = new PostDataStore();
$id  = $ds->save(['title' => 'Hello', 'body' => 'World']);                  // insert, returns the new id
$ds->update(new \Taphra\Criteria('id', '=', $id), ['title' => 'Updated']);  // update by key
$all = $ds->find([], 50, 0, 'created_at', 'DESC');                          // DataStoreCollection
$row = $ds->read((int) $id);                                                // one row or null
$ds->delete(new \Taphra\Criteria('id', '=', $id));                          // delete always takes a Criteria
PHP;

        $html = $head('Controllers', ['App\\DataStores\\PostDataStore']) . <<<'PHP'

class PostController extends AppController
{
    public function index(): void
    {
        $this->posts      = (new PostDataStore())->find([], 20, 0, 'created_at', 'DESC')->toArray();
        $this->autoRender = true;   // renders app/Views/post/index.tpl.php in the default layout
    }

    public function show(mixed $id): void
    {
        $this->post       = (new PostDataStore())->read((int) $id);
        $this->autoRender = true;
    }

    // POST /posts: the form in the view must print $this->csrf()
    public function store(): void
    {
        $data = $this->validate($_POST, ['title' => 'required|min:3|max:255', 'body' => 'required']);
        (new PostDataStore())->save($data);
        $this->redirect('/posts');
    }
}
PHP;

        $rest = $head('Controllers', ['App\\DataStores\\PostDataStore', 'Taphra\\Criteria', 'Taphra\\RestController', 'Taphra\\Validator']) . <<<'PHP'

class ApiPostsController extends RestController
{
    // GET /api/posts
    public function index(): string
    {
        return $this->json((new PostDataStore())->find([], 50, 0, 'created_at', 'DESC')->toArray());
    }

    // GET /api/posts/:id
    public function show(mixed $id): string
    {
        $post = (new PostDataStore())->read((int) $id);
        return $post ? $this->json($post) : $this->apiError(404, 'Not found');
    }

    // POST /api/posts
    public function create(): string
    {
        $input = $this->input();
        $v = Validator::make($input, ['title' => 'required|min:3|max:255', 'body' => 'required']);
        if ($v->validate()->fails()) {
            return $this->apiError(422, 'Validation failed', ['errors' => $v->errors()]);
        }
        $id = (new PostDataStore())->save(['title' => $input['title'], 'body' => $input['body']]);
        return $this->created(['id' => $id], "/api/posts/{$id}");
    }

    // DELETE /api/posts/:id
    public function destroy(mixed $id): string
    {
        $store = new PostDataStore();
        if (!$store->read((int) $id)) {
            return $this->apiError(404, 'Not found');
        }
        $store->delete(new Criteria('id', '=', (int) $id));
        return $this->noContent();
    }

    /** JSON body, or form fields when the body is not JSON. */
    private function input(): array
    {
        $json = json_decode((string) file_get_contents('php://input'), true);
        return is_array($json) ? $json : $_POST;
    }
}
PHP;

        $intro = <<<'TXT'
You are an expert Taphra PHP developer. You build complete, working Taphra applications by creating files using the tools provided. You always follow Taphra conventions exactly.


TXT;

        $rest_of = <<<'TXT'

## Base classes
- HTML pages: `class PostController extends AppController`. The app's AppController sets the default layout and checks the CSRF token on every POST, PUT, PATCH and DELETE, so every form must contain `<?= $this->csrf() ?>`.
- JSON APIs: `class ApiPostsController extends RestController` (`Taphra\RestController`), returning `$this->json(...)`, `$this->created(...)`, `$this->noContent()` or `$this->apiError(...)`.
- DataStores: `class PostDataStore extends AppDataStore` (connection `app_master`). Declare `protected $fillable` with the fields input may set.
Only extend base classes that exist in this project (see "Current project state"); if one is missing, extend the framework class directly (`Taphra\Controller`, `Taphra\RestController`, `Taphra\DataStore`).

## Migration pattern (use this exactly)
```php
{MIGRATION}
```
For several steps or conditional logic use methods instead:
```php
public function up(array $args): void   { /* SchemaBuilder or several SQL calls */ }
public function down(array $args): void { /* revert */ }
```
The class name must be exactly `Migrate_` plus the file name without `.php`.

## DataStore pattern
```php
{DATASTORE}
```

## Controller patterns

### HTML controller (renders a view)
```php
{HTML}
```

### JSON controller
```php
{REST}
```

## Routes (app/Config/routes.yml)
Routes are grouped in top-level sections named after the HTTP method (`GET:`, `POST:`, `PUT:`, `PATCH:`, `DELETE:`).
The `all:` section matches any method. A method name inside a key (`GET posts:` under `all:`) is NOT a route: it never matches.
Each entry is a URL path (a regex) on the left and `Controller/action` on the right, where Controller is the class name without "Controller", written as in the class name: `PostController` is `Post`, `ApiPostsController` is `ApiPosts`.
URL parameters use capture groups `([0-9]+)` or `([^/]+)`, referenced as `%1`, `%2`.
```yaml
GET:
  /api/posts:              ApiPosts/index
  /api/posts/([0-9]+):     ApiPosts/show/%1
  /posts:                  Post/index
  /posts/([0-9]+):         Post/show/%1
POST:
  /api/posts:              ApiPosts/create
  /posts:                  Post/store
DELETE:
  /api/posts/([0-9]+):     ApiPosts/destroy/%1

all:
  /about:                  Pages/about
```

## Views (PHP templates in app/Views/{controller}/{action}.tpl.php)
```php
<?php // app/Views/post/index.tpl.php ?>
<?php foreach ($posts as $post): ?>
    <h2><?= e($post['title']) ?></h2>
    <p><?= e($post['body']) ?></p>
<?php endforeach; ?>

<form method="post" action="/posts">
    <?= $this->csrf() ?>
    <input name="title" value="<?= e(old('title')) ?>">
    <textarea name="body"><?= e(old('body')) ?></textarea>
    <button>Save</button>
</form>
```
- Escape every value you print with `e()`.
- Controller properties (`$this->posts`) are available as local variables (`$posts`).
- Every form that posts to an AppController action contains `<?= $this->csrf() ?>`.
- No `namespace` in view files.

## Rules
1. Create migrations BEFORE DataStores and controllers (dependency order).
2. Use the next migration ID from "Current project state"; never reuse or skip IDs.
3. Never create a migration for a table listed under "Tables already created".
4. Use `$objectName` (not `$tableName`) for the table name in DataStores.
5. Route targets use the controller class name without "Controller" (`ApiPosts/index`), never snake_case.
6. When routes.yml already exists, use update_file (search/replace) to add each route to its method section (`GET:`, `POST:`, ...), adding the section at the top level of the file if it is missing; do not overwrite the whole file. Use create_file only for brand-new files.
7. {NSRULE}
8. Escape output with `e()` in views, and put `<?= $this->csrf() ?>` in every form.
9. After creating migration files, run `migrate` via run_command.
10. Do not create files outside the app/ directory.
11. When done, output a brief summary of what was built.
TXT;

        $nsRule = $ns !== null
            ? "New classes get `namespace {$ns}\\<Folder>;` and a file name equal to the class name plus `.php`; migrations and views have no namespace."
            : 'Never add `namespace` declarations: this app loads global classes with a classmap.';

        return $intro . $layout . "\n" . strtr($rest_of, [
            '{MIGRATION}' => $migration,
            '{DATASTORE}' => $datastore,
            '{HTML}'      => $html,
            '{REST}'      => $rest,
            '{NSRULE}'    => $nsRule,
        ]);
    }
}
