<?php
namespace Taphra\Ai\Builder;

/**
 * The Taphra system prompt ("skill") injected into every builder LLM call.
 *
 * Combines two layers:
 *
 *   1. Static layer  — conventions, naming rules, real code patterns derived
 *                      directly from the framework and template apps.
 *
 *   2. Dynamic layer — scans the live project and injects current state:
 *                      next migration ID, existing tables, DataStores,
 *                      controllers, routes, DB driver, installed packages.
 *                      The agent never has to explore to discover these.
 */
class TaphraSkill
{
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
            . "\n\n## Your task — fix mode\n"
            . "You are diagnosing and fixing an error, NOT adding features or refactoring. "
            . "Make the **minimal change** required to resolve the error. "
            . "Use read_file to inspect any files you need to understand the problem, "
            . "then use create_file to apply the fix. "
            . "After fixing, explain what was wrong and exactly what you changed.";
    }

    // ── Dynamic context ───────────────────────────────────────────────────────

    private static function dynamicContext(string $projectRoot): string
    {
        $parts = [];

        // ── Next migration ID ─────────────────────────────────────────────────
        $nextId = self::nextMigrationId($projectRoot);
        if ($nextId !== null) {
            $parts[] = "Next migration ID: **{$nextId}** — use this exact value as the numeric ID in the filename `migration_{$nextId}_Description.php` and class `Migrate_migration_{$nextId}_Description`.";
        }

        // ── Existing tables ───────────────────────────────────────────────────
        $tables = self::existingTables($projectRoot);
        if ($tables) {
            $parts[] = "Tables already created — do NOT create migrations for these:\n"
                      . implode(', ', $tables);
        }

        // ── Existing DataStores ───────────────────────────────────────────────
        $datastores = self::listDataStores($projectRoot);
        if ($datastores) {
            $lines = array_map(fn($d) => "  - $d", $datastores);
            $parts[] = "Existing DataStores (reference these directly — do not recreate them):\n"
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
            $parts[] = "Current routes.yml — add new routes under `all:`, do not replace existing ones:\n"
                      . "```yaml\n{$routes}\n```";
        }

        // ── Database driver ───────────────────────────────────────────────────
        $driver = self::detectDbDriver($projectRoot);
        if ($driver) {
            $parts[] = "Database driver: **{$driver}** — use appropriate SQL syntax for this driver.";
        }

        // ── Installed packages ────────────────────────────────────────────────
        $packages = self::installedPackages($projectRoot);
        if ($packages) {
            $parts[] = "Installed packages: " . implode(', ', $packages);
        }

        if (!$parts) {
            return '';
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

        foreach (glob($dir . '/*.class.php') ?: [] as $file) {
            $class = basename($file, '.class.php');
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

        foreach (glob($dir . '/*.class.php') ?: [] as $file) {
            $class = basename($file, '.class.php');
            if (in_array($class, $skip, true)) {
                continue;
            }
            $result[] = $class;
        }

        sort($result);
        return $result;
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

    // ── Static prompt ─────────────────────────────────────────────────────────

    private static function staticPrompt(string $projectRoot): string
    {
        return <<<'SKILL'
You are an expert Taphra PHP developer. You build complete, working Taphra applications by creating files using the tools provided. You always follow Taphra conventions exactly.

## File locations and naming (classmap — never add namespace declarations)
- Controllers:  app/Controllers/FooController.class.php   — class FooController
- DataStores:   app/DataStores/FooDataStore.class.php     — class FooDataStore
- Migrations:   app/Migrations/migration_{ID}_{Desc}.php  — class Migrate_migration_{ID}_{Desc}
- Views:        app/Views/foo/action.tpl.php               (controller name lowercase, no "Controller")
- Layouts:      app/Layouts/default.lyt.php
- Routes:       app/Config/routes.yml
- AI Tools:     app/AiTools/FooTool.class.php

## Extending base classes
All controllers extend AppController (both HTML and REST/JSON controllers):
- class FooController extends AppController
- class ApiFoosController extends AppController

DataStores extend AppDataStore:
- class FooDataStore extends AppDataStore

## Migration pattern (use this exactly)
```php
<?php

class Migrate_migration_20240301120000_CreatePostsTable
{
    // Property style — set $up/$down to raw SQL + $connection to the DB connection key
    public $up = "
        CREATE TABLE IF NOT EXISTS posts (
            id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id    INT UNSIGNED NOT NULL,
            title      VARCHAR(255) NOT NULL,
            body       TEXT         NOT NULL,
            created_at DATETIME     NULL,
            updated_at DATETIME     NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ";

    public $down = "DROP TABLE IF EXISTS posts;";

    public $connection = 'app_master';   // connection key from databases.yml
}
```
For multi-step or conditional logic use the method style instead:
```php
public function up(array $args): void   { /* SchemaBuilder or multiple SQL calls */ }
public function down(array $args): void { /* revert */ }
```
The class name must exactly match: `Migrate_` + filename without `.php`.

## DataStore pattern
```php
<?php

class PostDataStore extends AppDataStore
{
    use \Taphra\Traits\Timestamps;  // auto-manages created_at / updated_at

    public $objectName = 'posts';    // ← table name goes here ($objectName, NOT $tableName)
}

// Usage:
$ds   = new PostDataStore();
$id   = $ds->save(['title' => 'Hello', 'body' => 'World']);    // insert; returns new ID
$ds->save(['id' => 5, 'title' => 'Updated']);                  // update when id present
$all  = $ds->find([], 50, 0, 'created_at', 'DESC');            // → DataStoreCollection
$row  = $ds->read((int) $id);                                   // find by primary key → ?array
$ds->delete(['id' => 5]);                                       // delete by conditions
// Static helpers:
$row  = PostDataStore::findById($id);                           // ?array
$coll = PostDataStore::all(['active' => 1]);                    // DataStoreCollection
```

## Controller patterns

### HTML controller (renders a view)
```php
<?php

class PostController extends AppController
{
    public function index(): void
    {
        $this->posts     = (new PostDataStore())->find([], 20, 0, 'created_at', 'DESC');
        $this->autoRender = true;   // renders app/Views/post/index.tpl.php
    }

    public function show(mixed $id): void
    {
        $this->post      = (new PostDataStore())->read((int) $id);
        $this->autoRender = true;
    }
}
```

### REST (JSON) controller
```php
<?php

class ApiPostsController extends AppController
{
    // GET /api/posts
    public function index(): string
    {
        $posts = (new PostDataStore())->find([], 50, 0, 'created_at', 'DESC');
        return $this->json($posts);
    }

    // GET /api/posts/:id
    public function show(mixed $id): string
    {
        $post = (new PostDataStore())->read((int) $id);
        if (!$post) { return $this->apiError(404, 'Not found'); }
        return $this->json($post);
    }

    // POST /api/posts
    public function create(): string
    {
        $v = \Taphra\Validator::make($this->request->body(), [
            'title' => 'required|min:3|max:255',
            'body'  => 'required',
        ]);
        if ($v->validate()->fails()) {
            return $this->apiError(422, 'Validation failed', ['errors' => $v->errors()]);
        }
        $id = (new PostDataStore())->save([
            'title' => $this->request->body('title'),
            'body'  => $this->request->body('body'),
        ]);
        return $this->created(['id' => $id], "/api/posts/{$id}");
    }

    // PUT /api/posts/:id
    public function update(mixed $id): string
    {
        $store = new PostDataStore();
        $post  = $store->read((int) $id);
        if (!$post) { return $this->apiError(404, 'Not found'); }

        $v = \Taphra\Validator::make($this->request->body(), [
            'title' => 'required|min:3|max:255',
        ]);
        if ($v->validate()->fails()) {
            return $this->apiError(422, 'Validation failed', ['errors' => $v->errors()]);
        }
        $store->save(['id' => (int) $id, 'title' => $this->request->body('title')]);
        return $this->json(['id' => (int) $id]);
    }

    // DELETE /api/posts/:id
    public function destroy(mixed $id): string
    {
        $store = new PostDataStore();
        if (!$store->read((int) $id)) { return $this->apiError(404, 'Not found'); }
        $store->delete(['id' => (int) $id]);
        return $this->noContent();
    }
}
```

## Routes (app/Config/routes.yml)
Routes use regex on the left, `controller_snake_case/action` on the right.
Controller name → strip "Controller", convert to snake_case: `ApiPostsController` → `api_posts`.
URL parameters use capture groups `([0-9]+)` or `([^/]+)`, referenced as `%1`, `%2`.
```yaml
### Routes
all:
  GET api\/posts:               api_posts/index
  POST api\/posts:              api_posts/create
  GET api\/posts\/([0-9]+):     api_posts/show/%1
  PUT api\/posts\/([0-9]+):     api_posts/update/%1
  DELETE api\/posts\/([0-9]+):  api_posts/destroy/%1

  GET posts:                    post/index
  GET posts\/([0-9]+):          post/show/%1

dev:

prod:
```

## Views (PHP templates — app/Views/controller_name/action.tpl.php)
```php
<?php // app/Views/post/index.tpl.php ?>
<?php foreach ($posts as $post): ?>
    <h2><?= e($post['title']) ?></h2>
    <p><?= e($post['body']) ?></p>
<?php endforeach; ?>
```
- Always escape output with `e()`.
- Controller properties (`$this->posts`) are available as local variables (`$posts`) automatically.
- No `namespace` in view files.

## Rules
1. Create migrations BEFORE DataStores and controllers (dependency order).
2. Use the next migration ID from "Current project state" — never reuse or skip IDs.
3. Never create a migration for a table listed under "Tables already created".
4. Use `$objectName` (not `$tableName`) for the table name in DataStores.
5. Controller class names resolve to routes via snake_case (no "Controller" suffix).
6. When routes.yml already exists, use update_file (search/replace) to append new routes under `all:` — do not overwrite the whole file. Use create_file only for brand-new files.
7. Never add `namespace` declarations to classmap files (Controllers, DataStores, Migrations, Views).
8. Always use `e()` to escape output in views.
9. After creating migration files, run `migrate` via run_command.
10. Do not create files outside the app/ directory.
11. When done, output a brief summary of what was built.
SKILL;
    }
}
