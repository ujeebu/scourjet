# taphra/db

Database abstraction layer for PHP. Covers SQL databases via PDO, MongoDB, and Redis. Ships a fluent query builder, a full-featured DataStore ORM, and a programmatic schema builder (DDL). Zero framework dependencies — requires only `ext-pdo` and `psr/log`.

---

## Requirements

- PHP 8.2+
- `ext-pdo`
- `psr/log` ^3.0
- Optional: `predis/predis` (Redis), `mongodb/mongodb` + `ext-mongodb` (MongoDB)

---

## Installation

```bash
composer require taphra/db
```

---

## Standalone bootstrap

When using `taphra/db` without the full Taphra framework, call `DataStore::configure()` once before instantiating any DataStore (in your bootstrap / container setup file):

```php
use Taphra\DataStore;

DataStore::configure([
    'main' => [
        'type'       => 'mysql',      // mysql | postgres | sqlite | mssql | mongodb | redis
        'host'       => 'localhost',
        'port'       => 3306,
        'name'       => 'mydb',
        'user'       => 'root',
        'password'   => 'secret',
        // Optional — shown with defaults:
        'charset'    => 'utf8mb4',
        'persistent' => false,
        'extra'      => [],
    ],
]);
```

Multiple named connections are supported — just add more keys. The connection name matches `$connection` on each DataStore subclass.

**SQLite example:**

```php
DataStore::configure([
    'default' => [
        'type'     => 'sqlite',
        'host'     => '',
        'port'     => '',
        'name'     => '/path/to/database.sqlite',  // or ':memory:'
        'user'     => '',
        'password' => '',
    ],
]);
```

`configure()` is a shorthand for `setConfigResolver()`. If you need a dynamic source (env vars, a DI container, a YAML file) you can call the lower-level resolver directly:

```php
DataStore::setConfigResolver(function (string $connection): array {
    return MyConfig::getDatabaseConfig($connection);
});
```

---

## DataStore ORM

One DataStore class per database table. Extend `\Taphra\DataStore` and optionally add traits and relations:

```php
use Taphra\DataStore;
use Taphra\Traits\Timestamps;
use Taphra\Traits\SoftDeletes;

class PostDataStore extends DataStore
{
    use Timestamps;    // auto created_at / updated_at
    use SoftDeletes;   // sets deleted_at instead of DELETE

    protected $objectName  = 'posts';
    protected $connection  = 'main';

    // Relations
    public function comments(): array
    {
        return $this->hasMany(CommentDataStore::class, 'post_id');
    }

    public function author(): ?array
    {
        return $this->belongsTo(UserDataStore::class, 'user_id');
    }

    // Named scope
    public function scopePublished(\Taphra\DataStoreQueryBuilder $q): \Taphra\DataStoreQueryBuilder
    {
        return $q->where('status', 'published');
    }
}
```

### Querying

```php
// Static fluent builder — no `new` required
$posts = PostDataStore::where('status', 'published')
    ->whereIn('category_id', [1, 2, 3])
    ->orderBy('created_at', 'desc')
    ->limit(20)
    ->get();   // DataStoreCollection

// Select specific columns
$posts = PostDataStore::select(['id', 'title', 'created_at'])->get();

// Named scopes (define scopePublished() on the DataStore)
$posts = PostDataStore::published()->orderBy('created_at', 'desc')->get();

// Aggregates
$count = PostDataStore::where('status', 'draft')->count();
$total = OrderDataStore::where('user_id', $id)->sum('amount');

// Eager loading
$posts = PostDataStore::where('active', 1)->with(['comments', 'author'])->get();
$posts = PostDataStore::where('active', 1)->withCount(['comments'])->get();
```

### Static convenience methods

```php
PostDataStore::findById(42);                           // ?DataStoreRow
PostDataStore::findById(['post_id' => 1, 'tag_id' => 5]); // composite PK
PostDataStore::firstWhere(['status' => 'published']);  // ?DataStoreRow
PostDataStore::all(['active' => 1]);                   // DataStoreCollection
PostDataStore::paginate(20);                           // PaginatedResult (reads ?page from $_GET)
PostDataStore::paginate(20, 3, ['active' => 1]);       // page 3, with conditions
```

### Create, update, delete

```php
// Static factory — insert and return a hydrated DataStoreRow (preferred)
$post = PostDataStore::create(['title' => 'Hello', 'status' => 'draft']);
echo $post['id'];    // auto-assigned PK

// Mutate and persist dirty columns only
$post->title = 'Updated';
$post->save();       // UPDATE posts SET title='Updated' WHERE id=…

// Delete via the row
$post->delete();     // DELETE FROM posts WHERE id=…  (or soft-delete if SoftDeletes is used)

// Reload from DB (discard in-memory mutations)
$post->refresh();

// Upsert — single atomic SQL, no hooks
$ds = new PostDataStore();
$ds->upsert(['email' => 'alice@example.com', 'name' => 'Alice'], ['email']); // INSERT … ON CONFLICT

// Legacy active-record pattern (still works)
$ds = new PostDataStore();
$ds->resetRecord();                             // prepare for INSERT
$ds->fill(['title' => 'New post']);
$id = $ds->save();

$ds->save(['id' => 5, 'title' => 'Updated']);  // UPDATE (PK present in data)
$ds->delete(['id' => 5]);                       // DELETE
```

### Transactions

```php
PostDataStore::transaction(function () use ($userId) {
    $post    = PostDataStore::create(['title' => 'Hello', 'user_id' => $userId]);
    TagDataStore::create(['post_id' => $post['id'], 'name' => 'php']);
});

// Return values flow through
$post = PostDataStore::transaction(fn() => PostDataStore::create(['title' => 'Hi']));
```

### findOrFail

```php
$post = (new PostDataStore())->findOrFail(['id' => $id]);
// throws \Taphra\Exceptions\NotFoundException (→ HTTP 404) if not found
```

---

## DataStoreCollection

Returned by `get()`, `find()`, `findAll()`, and relation methods.

```php
$posts->count();
$posts->first();                         // ?DataStoreRow
$posts->last();                          // ?DataStoreRow
$posts->filter(fn($p) => $p['active']); // DataStoreCollection
$posts->map(fn($p) => $p['title']);     // DataStoreCollection
$posts->keyBy('id');                     // DataStoreCollection keyed by id
$posts->pluck('title');                  // flat string[]
$posts->chunk(10);                       // array of DataStoreCollection
$posts->sortBy('title');                 // sorted DataStoreCollection
$posts->unique('user_id');               // DataStoreCollection (unique by column)
$posts->each(fn($p) => ...);            // iterate, returns self
$posts->toArray();                       // plain array of arrays
$posts->toJson();                        // JSON string
```

---

## DataStoreRow

Typed wrapper returned by all query methods. Full array-access backward compat plus
property access, dirty tracking, and active-record persistence:

```php
$post = PostDataStore::findById(1);

// Read
echo $post['title'];          // array access (backward compat)
echo $post->title;            // property access

// Mutate and save — only dirty columns are written
$post->title = 'Updated';
$post->save();                // UPDATE posts SET title='Updated' WHERE id=1

// Check what changed
$post->isDirty('title');      // true
$post->getDirty();            // ['title' => 'Updated']
$post->getOriginal('title');  // value before mutation

// Delete
$post->delete();

// Reload from DB
$post->refresh();

// Check if the row can be saved/deleted
$post->isPersistable();       // true when returned from a DataStore query method

// Relations
$post->comments();            // call relations directly
```

---

## PaginatedResult + ListQuery

```php
// PaginatedResult
$page = PostDataStore::paginate(20);
$page->items    // DataStoreCollection
$page->total    // int — total matching rows
$page->perPage  // int
$page->currentPage
$page->lastPage
$page->hasMore  // bool

// ListQuery — build paginated, searchable, sortable queries from HTTP params
// Reads ?search, ?sort, ?dir, ?page from the current request automatically.
use Taphra\Http\ListQuery;

$result = ListQuery::fromRequest()
    ->searchable(['title', 'body'])
    ->sortable(['title', 'created_at'], 'created_at', 'desc')
    ->where('status', 'published')
    ->paginate(new PostDataStore(), 20);   // PaginatedResult
```

---

## Traits

**`Taphra\Traits\Timestamps`** — Automatically sets `created_at` on insert and `updated_at` on every save. Source: `packages/db/src/Traits/Timestamps.php`

**`Taphra\Traits\SoftDeletes`** — Sets `deleted_at` to the current timestamp instead of hard-deleting. Queries automatically exclude soft-deleted rows. Source: `packages/db/src/Traits/SoftDeletes.php`

---

## Relations

```php
// In PostDataStore
public function comments(): array  { return $this->hasMany(CommentDataStore::class, 'post_id'); }
public function author(): ?array   { return $this->belongsTo(UserDataStore::class, 'user_id'); }
public function cover(): ?array    { return $this->hasOne(ImageDataStore::class, 'post_id'); }
public function tags(): array      { return $this->belongsToMany(TagDataStore::class, 'post_tags', 'post_id', 'tag_id'); }
```

---

## Batch writes

### insertBatch

Inserts multiple rows in a single parameterized statement, auto-splitting into chunks to stay within driver placeholder limits:

```php
$ds = new PostDataStore();

$inserted = $ds->insertBatch($rows);                         // default chunk = 500 rows
$inserted = $ds->insertBatch($rows, chunkSize: 100);         // explicit chunk size
$inserted = $ds->insertBatch($rows, skipConflicts: true);    // silently skip duplicates
```

Returns the total number of rows accepted by the database (driver-reported affected-row count).

**Conflict skipping is driver-aware:**

| Driver | Strategy |
|---|---|
| MySQL | `INSERT IGNORE INTO` |
| SQLite | `INSERT OR IGNORE INTO` |
| PostgreSQL | `ON CONFLICT DO NOTHING` |
| MSSQL | Regular INSERT (no conflict-skip support without a conflict target) |

### upsertBatch

Inserts or updates multiple rows — one multi-row statement per chunk (MySQL/PG/SQLite) or individual MERGE statements (MSSQL):

```php
// Insert or update on primary key conflict — update all non-conflict columns
$ds->upsertBatch($rows, ['id']);

// Explicit chunk size (default 500)
$ds->upsertBatch($rows, ['id'], chunkSize: 100);

// Update only specific columns on conflict
$ds->upsertBatch($rows, ['email'], updateColumns: ['name', 'updated_at']);
```

Returns the driver-reported affected-row count. **MySQL note:** `ON DUPLICATE KEY UPDATE` counts 1 for each inserted row and 2 for each updated row, so the return value may exceed the number of input rows when rows are overwritten.

**Driver behaviour:**

| Driver | Strategy |
|---|---|
| MySQL | `INSERT … ON DUPLICATE KEY UPDATE col = VALUES(col)` |
| PostgreSQL | `INSERT … ON CONFLICT (cols) DO UPDATE SET col = EXCLUDED.col` |
| SQLite | same as PostgreSQL |
| MSSQL | individual `MERGE INTO … USING (SELECT ?) …` per row |

---

## Global query filters

Named, class-scoped filters are applied automatically to every query on a DataStore. Unlike Eloquent global scopes, each filter has an explicit string name so individual filters can be bypassed by name without removing all of them.

```php
// Register filters on a DataStore class (e.g. in a ServiceProvider or bootstrap)
PostDataStore::addFilter('published', fn($q) => $q->where('status', 'published'));
PostDataStore::addFilter('not_deleted', fn($q) => $q->where('deleted_at', null));

// Every query now applies both filters automatically
$posts = PostDataStore::where('user_id', 1)->get();  // WHERE status='published' AND deleted_at IS NULL AND user_id=1

// Bypass all filters for this query
$all = PostDataStore::unfiltered()->get();

// Bypass a specific filter by name, keep the rest
$drafts = PostDataStore::unfiltered('published')->get();  // WHERE deleted_at IS NULL AND user_id=…

// Inspect / manage
PostDataStore::getFilters();            // ['published' => Closure, 'not_deleted' => Closure]
PostDataStore::removeFilter('published');
PostDataStore::flushFilters();          // remove all
```

Filters are applied lazily at `get()` / `count()` time and are idempotent — calling `count()` then `get()` on the same builder (e.g. inside `paginate()`) applies each filter exactly once.

---

## Two-hop relation (`hasManyVia`)

Traverse two JOIN steps through a pivot/intermediate table in a single call. Inspired by Rails' `has_many :through` — named differently from Eloquent's `hasManyThrough` to emphasise the pivot role.

```php
class CountryDataStore extends DataStore
{
    // Country → Users (via country_id) → Posts (via user_id)
    public function posts(): DataStoreCollection
    {
        return $this->hasManyVia(
            PostDataStore::class,   // target
            UserDataStore::class,   // pivot/intermediate
            'country_id',          // FK on pivot pointing to this record
            'user_id',             // FK on target pointing to pivot
        );
    }
}

$country = new CountryDataStore();
$country->read(1);
$posts = $country->posts();  // DataStoreCollection of PostDataStore rows
```

Full signature:
```php
protected function hasManyVia(
    string $targetClass,
    string $pivotClass,
    string $firstKey,          // FK on pivot table referencing the local record
    string $secondKey,         // FK on target table referencing the pivot record
    string $localKey  = 'id',  // PK on this table (default: id)
    string $pivotKey  = 'id',  // PK on pivot table (default: id)
): DataStoreCollection
```

---

## JSON column querying

Driver-aware JSON querying on `DataStoreQueryBuilder`. All methods are chainable and compose with regular `where()` / `orderBy()` calls.

```php
// Exact value match at a JSON path
PostDataStore::jsonPath('metadata', 'color', '=', 'blue')->get();

// Check whether a key/path exists in a JSON column
PostDataStore::jsonHas('metadata', 'tags')->get();

// Check whether a JSON array column contains a value
PostDataStore::jsonContains('tags', 'php')->get();

// Order by a JSON path value
PostDataStore::orderByJson('metadata', 'priority', 'asc')->get();
```

**Driver mapping:**

| Method | MySQL | PostgreSQL | SQLite | MSSQL |
|---|---|---|---|---|
| `jsonPath` | `JSON_UNQUOTE(JSON_EXTRACT(col, '$.path'))` | `col->>'path'` | `json_extract(col, '$.path')` | `JSON_VALUE(col, '$.path')` |
| `jsonHas` | `JSON_CONTAINS_PATH(col, 'one', '$.path')` | `col ? 'key'` / `jsonb_path_exists` | `json_extract IS NOT NULL` | `JSON_PATH_EXISTS = 1` |
| `jsonContains` | `JSON_CONTAINS(col, '"val"')` | `col @> '"val"'::jsonb` | `json_each + WHERE` | not supported |
| `orderByJson` | same `JSON_UNQUOTE(JSON_EXTRACT(...))` | same `->>'path'` | same `json_extract` | same `JSON_VALUE` |

---

## Polymorphic relations

The type-alias map is **required** — class names are never stored in the database, preventing breakage when classes are renamed or namespaces change.

```php
// Register once (e.g. in a ServiceProvider or bootstrap)
DataStore::registerPolymorphicTypes([
    'post'    => PostDataStore::class,
    'product' => ProductDataStore::class,
]);

// Parent side — reads {morphName}_type + {morphName}_id from active record
class ReactionDataStore extends DataStore
{
    public function commentable(): DataStoreRow|null
    {
        return $this->polymorphicParent('commentable');
    }
}

// Polymorphic children — uses the alias registered for this class
class PostDataStore extends DataStore
{
    public function reactions(): DataStoreCollection
    {
        return $this->polymorphicChildren(ReactionDataStore::class, 'commentable');
    }
}

// Fetch a single child of a specific type
class PostDataStore extends DataStore
{
    public function featuredReaction(): DataStoreRow|null
    {
        return $this->polymorphicChild(ReactionDataStore::class, 'commentable');
    }
}
```

`polymorphicParent()` throws `DataStoreException` if the type alias stored in the column is not in the registered map. This is intentional — an unregistered alias means a misconfiguration, not a missing row.

---

## Exceptions

| Class | Namespace | Thrown by |
|---|---|---|
| `DbException` | `Taphra\Db` | `DatabaseConnection`, `SqlQuery`, `SqlDatabaseConnection`, adapters |
| `DataStoreException` | `Taphra\Db` | `DataStore`, `DataStoreCollection`, `DataStoreQueryBuilder` |

Both extend `\RuntimeException` — no framework dependency.

---

## SqlQuery (raw query builder)

For queries that don't map to a DataStore:

```php
use Taphra\SqlQuery;
use Taphra\Criteria;
use Taphra\CriteriaGroup;

$q = new SqlQuery($conn);
$q->select(['u.id', 'u.name', 'COUNT(o.id) AS order_count'])
  ->from('users u')
  ->join('orders o', 'o.user_id = u.id')
  ->where(new Criteria('u.active', '=', 1))
  ->groupBy('u.id')
  ->orderBy('order_count', 'desc')
  ->limit(10);

$results = $q->fetch(true);   // array of associative arrays
$sql     = $q->toString();    // rendered SQL string (no execution)
```

### Advanced features

```php
// Raw expressions
$q->whereRaw('YEAR(created_at) = ?', [2024]);
$q->selectRaw('SUM(amount) AS total');

// CTEs (Common Table Expressions)
$q->with('recent', $subQuery)->from('recent');
$q->withRecursive('tree', $anchorQuery, $recursiveQuery);

// Window functions
use Taphra\WindowSpec;
$spec = (new WindowSpec())->partitionBy('dept')->orderBy('salary', 'desc');
$q->selectWindow('RANK()', $spec, 'rnk');

// Set operations
$q->union($otherQuery);
$q->intersect($otherQuery);
$q->except($otherQuery);

// Row locking
$q->lockForUpdate();
$q->sharedLock();

// Nested criteria groups (AND/OR)
$q->where(new CriteriaGroup([
    new Criteria('status', '=', 'active'),
    new Criteria('role', 'IN', ['admin', 'editor']),
], 'OR'));

// Upsert
$conn->upsert('users', ['email' => 'a@b.com'], ['name' => 'Alice'], ['email']);
```

### Parameterized WHERE (SELECT / UPDATE / DELETE)

`where()` conditions built with `Criteria` objects are executed as **PDO prepared statements** — column values are never interpolated into the SQL string. This prevents SQL injection without any extra escaping on your part.

```php
// SELECT — values bound as ? placeholders at execution time
$rows = (new SqlQuery($conn))
    ->select('*')
    ->from('orders')
    ->where(new Criteria('status', '=', 'paid'))
    ->where(new Criteria('total', '>=', 100))
    ->fetch(true);

// UPDATE — same Criteria-based WHERE, executed with prepared statement
(new SqlQuery($conn))
    ->update('orders', ['status' => 'archived'])
    ->where(new Criteria('status', '=', 'paid'))
    ->where(new Criteria('created_at', '<', '2024-01-01'))
    ->execute();

// DELETE — same pattern
(new SqlQuery($conn))
    ->delete('orders')
    ->where(new Criteria('status', '=', 'draft'))
    ->execute();
```

Raw SQL fragments with `?` placeholders are passed through as-is and their values are appended to the binding list in clause order (SELECT → WHERE → HAVING):

```php
$rows = (new SqlQuery($conn))
    ->from('events')
    ->whereRaw('ts BETWEEN ? AND ?', [$start, $end])
    ->whereRaw('type != ?', ['internal'])
    ->fetch(true);
```

### Fluent UPDATE and DELETE

`update()` and `delete()` both accept an **optional** selector argument. When omitted, the WHERE conditions accumulated via `where()` / `whereRaw()` are used automatically — enabling a fully chainable style:

```php
// Fluent UPDATE — selector via where()
(new SqlQuery($conn))
    ->update('users', ['active' => 0])
    ->where(new Criteria('last_login', '<', '2023-01-01'))
    ->execute();

// Fluent DELETE — selector via where()
(new SqlQuery($conn))
    ->delete('sessions')
    ->where(new Criteria('expires_at', '<', date('Y-m-d H:i:s')))
    ->execute();

// Traditional form still works — pass the selector directly
(new SqlQuery($conn))
    ->update('users', ['active' => 0], new Criteria('id', '=', 42))
    ->execute();
```

An UPDATE or DELETE with no WHERE condition (neither a direct selector nor any `where()` calls) throws `DbException` to prevent accidental full-table writes.

---

## SchemaBuilder (DDL)

```php
use Taphra\SchemaBuilder;

$sb = new SchemaBuilder($conn);

$sb->create('posts', function (\Taphra\TableBlueprint $t) {
    $t->id();                                          // AUTO_INCREMENT PK
    $t->string('title');
    $t->text('body')->nullable();
    $t->enum('status', ['draft', 'published'])->default('draft');
    $t->unsignedInteger('author_id');
    $t->timestamps();                                  // created_at + updated_at
    $t->softDeletes();                                 // deleted_at
    $t->index(['author_id']);
    $t->foreign('author_id')->references('id')->on('users')->onDelete('cascade');
});

$sb->alter('posts', function (\Taphra\TableBlueprint $t) {
    $t->string('slug')->after('title');
    $t->dropColumn('legacy_field');
});

$sb->hasTable('posts');   // bool
$sb->hasColumn('posts', 'slug');  // bool
$sb->drop('posts');
$sb->dropIfExists('posts');
```

Column types: `id`, `bigId`, `string`, `text`, `longText`, `integer`, `unsignedInteger`, `bigInteger`, `float`, `double`, `decimal`, `boolean`, `date`, `dateTime`, `timestamp`, `timestamps`, `softDeletes`, `json`, `enum`, `binary`, `char`, `tinyInteger`, `mediumText`, `mediumInteger`, `year`.

---

## Supported backends

| Backend | Driver class | Notes |
|---|---|---|
| MySQL / MariaDB | `SqlDatabaseConnection` + `MysqlAdapter` | Full feature set |
| PostgreSQL | `SqlDatabaseConnection` + `PostgreSqlAdapter` | `ON CONFLICT DO UPDATE` upsert |
| SQLite | `SqlDatabaseConnection` + `SqliteAdapter` | `INSERT OR REPLACE` upsert; no row locking |
| MSSQL | `SqlDatabaseConnection` + `MssqlAdapter` | `MERGE` upsert; table hints for locking |
| MongoDB | `MongodbConnection` | `mongodb/mongodb` library required |
| Redis | `RedisConnection` | `predis/predis` required |

---

## PSR-3 logger

```php
$conn->setLogger($psr3Logger);
// Logs all queries with timing information
```

---

## Package layout

```
packages/db/
  composer.json
  src/
    DataStore.php
    DataStoreCollection.php
    DataStoreQueryBuilder.php
    DataStoreRow.php
    PaginatedResult.php
    SqlQuery.php
    Criteria.php / CriteriaGroup.php
    SqlRawExpr.php / SqlRawFragment.php
    WindowSpec.php
    SchemaBuilder.php / TableBlueprint.php / ColumnDefinition.php
    DatabaseConnection.php / ConnectionManager.php
    SqlDatabaseConnection.php / SqlConnectionManager.php (implicit)
    MongodbConnection.php / DocDatabaseConnection.php / DocConnectionManager.php
    RedisConnection.php / KeyValDatabaseConnection.php / KeyValConnectionManager.php
    TypeCaster.php / QueryLog.php / DbObject.php
    Database/
      SqlAdapter.php / MysqlAdapter.php / PostgreSqlAdapter.php
      SqliteAdapter.php / MssqlAdapter.php
      DataStoreFactory.php
    Http/
      ListQuery.php
    Traits/
      Timestamps.php
      SoftDeletes.php
    Db/
      DbException.php           # Taphra\Db\DbException
      DataStoreException.php    # Taphra\Db\DataStoreException
```
