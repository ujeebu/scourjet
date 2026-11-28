<?php
namespace Taphra;

use Taphra\Db\DataStoreException;
use Taphra\DatabaseConnection;
use Taphra\SqlDatabaseConnection;
use Taphra\DocDatabaseConnection;
use Taphra\KeyValDatabaseConnection;
use Taphra\SqlConnectionManager;
use Taphra\DocConnectionManager;
use Taphra\KeyValConnectionManager;
use Taphra\DataStoreQueryBuilder;
use Taphra\Criteria;

/*

Taphra (http://www.taphra.com)

*/

/**
 * Base ORM data store — one subclass per database entity.
 *
 * A DataStore wraps a single database table (SQL), collection (MongoDB), or
 * key-value store.  Subclasses declare the connection and entity name:
 *
 *   class UserDataStore extends DataStore {
 *     protected $type       = DatabaseConnection::CONNTYPE_MYSQL;
 *     protected $archeType  = DatabaseConnection::ARCHETYPE_RELATIONAL;
 *     var $connection       = 'main';     // key in app/Config/database.yml
 *     var $objectName       = 'users';    // table name
 *   }
 *
 * ## CRUD (relational)
 *
 *   $ds = new UserDataStore();
 *   $ds->find('active = 1');              // returns DataStoreCollection
 *   $ds->save(['name' => 'Alice']);       // INSERT; fill(), save() for mass-assign
 *   $ds->save(['name' => 'Bob'], 'id=1'); // UPDATE matching rows
 *   $ds->delete('id = 1');               // DELETE matching rows
 *   $ds->cascadeDelete('id = 1');        // DELETE + all hasMany/hasOne children
 *
 * ## Relationships
 *
 *   // Declare in the subclass:
 *   var $links = [
 *     ['name' => 'hasMany',  'className' => 'OrderDataStore',
 *      'conditions' => [['users.id' => 'orders.user_id']]],
 *   ];
 *
 *   // Load with relationships:
 *   $ds->with('orders')->find('active = 1');
 *
 * ## Column casting
 *
 *   protected $casts = ['is_active' => 'bool', 'metadata' => 'json'];
 *
 * ## Mass assignment protection
 *
 *   protected $fillable = ['name', 'email'];  // OR
 *   protected $guarded  = ['password_hash'];
 */
abstract class DataStore {

  const SORT_ASC   = 'ASC';
  const SORT_DESC  = 'DESC';

  const LINK_INNER  = 'inner';
  const LINK_LEFT   = 'left';
  const LINK_RIGHT  = 'right';

  // ── Resolver injection (wired by bootstrap.php via PackageWiring) ──────────
  /** @var callable|null */
  private static $configResolver    = null;
  /** @var callable|null */
  private static $schemaCacheRead   = null;
  /** @var callable|null */
  private static $schemaCacheWrite  = null;
  /** @var callable|null */
  private static $resultCacheDriver = null;
  /** @var \Psr\Log\LoggerInterface|null */
  private static $logger = null;

  public static function setConfigResolver(callable $fn): void   { self::$configResolver    = $fn; }
  public static function setSchemaCache(callable $read, callable $write): void {
      self::$schemaCacheRead  = $read;
      self::$schemaCacheWrite = $write;
  }
  public static function setResultCacheDriver(callable $fn): void { self::$resultCacheDriver = $fn; }
  public static function setLogger(?\Psr\Log\LoggerInterface $logger): void { self::$logger = $logger; }

  /**
   * One-call bootstrap for standalone use (without the full Taphra framework).
   *
   * Pass a flat map of connection name → config array and every DataStore
   * will resolve its connection from it automatically.
   *
   * Required keys per connection: type, host, port, name, user, password.
   * Optional keys: charset (default 'utf8mb4'), persistent (default false), extra (default []).
   *
   * Example:
   *
   *   DataStore::configure([
   *       'main' => [
   *           'type'     => 'mysql',
   *           'host'     => 'localhost',
   *           'port'     => 3306,
   *           'name'     => 'mydb',
   *           'user'     => 'root',
   *           'password' => 'secret',
   *       ],
   *       'read' => [
   *           'type'     => 'mysql',
   *           'host'     => 'replica.internal',
   *           'port'     => 3306,
   *           'name'     => 'mydb',
   *           'user'     => 'reader',
   *           'password' => 'secret',
   *       ],
   *   ]);
   *
   * @param  array<string, array> $connections  Connection name → config array.
   * @throws \InvalidArgumentException  When a required key is missing from a connection.
   */
  public static function configure(array $connections): void
  {
      $required = ['type', 'host', 'port', 'name', 'user', 'password'];
      $defaults = ['charset' => 'utf8mb4', 'persistent' => false, 'extra' => []];

      $normalised = [];
      foreach ($connections as $name => $cfg) {
          foreach ($required as $key) {
              if (!array_key_exists($key, $cfg)) {
                  throw new \InvalidArgumentException(
                      "DataStore::configure(): connection '{$name}' is missing required key '{$key}'."
                  );
              }
          }
          $normalised[$name] = array_merge($defaults, $cfg);
      }

      self::setConfigResolver(static function (string $name) use ($normalised): array {
          if (!isset($normalised[$name])) {
              throw new \Taphra\Db\DataStoreException(
                  "DataStore::configure(): unknown connection '{$name}'. " .
                  "Available: " . implode(', ', array_keys($normalised)) . "."
              );
          }
          return $normalised[$name];
      });
  }

  // ── Local studlyCaps — avoids doctrine/inflector dep in standalone mode ────
  private static function studlyCaps(string $str): string
  {
      return str_replace(' ', '', ucwords(str_replace('_', ' ', $str)));
  }

  /**
   * Entity name inferred from the class name (e.g. 'User' for UserDataStore).
   * @var string
   */
  protected $name = '';

  /**
   * (future) type of data structure this store will hold.
   * Intended values: 'record', 'queue', 'tree', etc. Empty = default record behavior.
   * @var string
   */
  public $dataStructure = '';

  /**
   * Database system: Mysql, MsSql, Mongo etc..
   * one of the integers under DatabaseConnection::TYPE_
   *
   * @var integer
   */
  protected $type = "";

  /**
   * Identifies the type of model we're dealing with. supported types are
   * relational (TYPE_RELATIONAL), document (TYPE_DOCUMENT), key value (TYPE_KEYVAL)
   *
   * @var integer
   */
  protected $archeType = "";

  /**
   * The entity name: table name for SQL, collection name for MongoDB, etc.
   *
   * @var string
   */
  public $objectName = '';

  /**
   * Metadata about the default connection. May be stale when multiple
   * connection managers are in use.
   *
   * @var string|array
   */
  public $connectionInfo = '';

  /**
   * Connection key as defined in app/Config/database.yml (e.g. 'main').
   *
   * @var string
   */
  public $connection = '';

  /**
   * Active database connection object.
   *
   * @var object|string
   */
  public $connectionObj = '';

  /**
   * Connection manager instance (SqlConnectionManager, DocConnectionManager, etc.).
   *
   * @var object|null
   */
  public $connectionManager = null;

  /**
   * When true, overrides all caching in find(), _retrieveRelationalDataDefinition(), etc.
   * Set to true to force a live DB read even when a cached result is available.
   *
   * @var bool
   */
  public $noCache = false;

  /**
   * Column schema as ['field' => 'type', ...].
   * - null  → schema is fetched automatically from the DB (and cached).
   * - false → skip schema retrieval entirely.
   * - array → use the provided schema; no DB introspection performed.
   *
   * @var array|null|false
   */
  public $dataDefinition = null;

  /**
   * Primary key column(s). Inferred automatically for relational DBs;
   * must be specified explicitly for document / key-value stores.
   * Format: ['column_name' => 'type', ...].
   *
   * @var array<string, string>
   */
  public $primaryKey = [];

  /**
   * The currently active record (set by find/findOne for active-record style access).
   *
   * @var array
   */
  protected $activeRecord = [];

  /**
   * When true, the next save() call will INSERT instead of UPDATE.
   * Set internally by fill() + save() for new-record creation.
   *
   * @var bool
   */
  protected $insertWhenSave = false;

	/**
	 *
	 * @var mixed
	 */
	protected $lastInsertId = false;

  /**
   * Whitelist of fields allowed for mass assignment via fill().
   * Empty array means all fields are allowed (unless $guarded overrides).
   * @var array
   */
  protected $fillable = [];

  /**
   * Blacklist of fields denied for mass assignment via fill().
   * ['*'] (default) guards everything unless $fillable is set.
   * @var array
   */
  protected $guarded = ['*'];

  /**
   * Column casting map.  Applied transparently on read (afterFind) and write (beforeSave).
   *
   * Supported types: 'bool', 'boolean', 'int', 'integer', 'float', 'double',
   *                   'string', 'array', 'json', 'object', 'datetime'
   *
   * Example:
   *   protected $casts = [
   *       'is_active'  => 'bool',
   *       'metadata'   => 'json',
   *       'price'      => 'float',
   *       'created_at' => 'datetime',
   *   ];
   * @var array
   */
  protected $casts = [];

  /**
   * What other DataStores this is linked to?
   * @var array
   */
  var $links = array();

  /**
   * This is used as a cache for
   * all links and used to avoid
   * calling link() each time one
   * of the association functions is called.
   *
   * @var array
   */
  var $linkCache = array();

  /**
   *
   */
  public function __construct(string $connection = '', string $objectName = '') {
    // Wire resolvers on first use — no-op if already applied or PackageWiring not loaded.
    if (class_exists(\Taphra\PackageWiring::class, false)) {
      \Taphra\PackageWiring::applyTo(DataStore::class);
    }

    if ($connection) {
      $this->connection = $connection;
    }

    if ($objectName) {
      $this->objectName = $objectName;
    }

    $this->loadUp();
  }

  /**
   *
   * @throws DataStoreException
   *
   */
  protected function loadUp() {
    if ($this->connection) {
      $this->_loadConnectionInfo();
    } else {
      throw new DataStoreException(
        'No $connection defined on ' . static::class . '. Set it in the class body or pass it to the constructor.'
      );
    }

    if ($this->archeType == DatabaseConnection::ARCHETYPE_RELATIONAL && !$this->objectName) {
      throw new DataStoreException(
        'No $objectName defined on ' . static::class . '. Set it in the class body or pass it to the constructor.'
      );
    }

    //Extract name
    $className = self::class;   // get_class() with no argument (deprecated in PHP 8.3): the class this method is in
    $this->name = str_replace("DataStore","",$className);

    if ($this->archeType == DatabaseConnection::ARCHETYPE_RELATIONAL) {
      if (!$this->dataDefinition) {
        $this->init();
        $this->_retrieveRelationalDataDefinition();
      } else {
        $this->init();
      }
    } else {
      $this->dataDefinition = false;
      $this->init();
    }
  }

  /**
   * Switch to a different database connection.
   *
   * @param string $connection Connection name from database.yml.
   */
  public function setConnection(string $connection): void {
    $this->connection = $connection;
    $this->loadUp();
  }

  /**
   * Change the entity/table name this DataStore operates on.
   *
   * @param string $objectName Table or collection name.
   */
  public function setObjectName(string $objectName): void {
    $this->objectName = $objectName;
    $this->loadUp();
  }

  /**
   * Initialise the connection object and connection manager from $connectionInfo.
   *
   * Called internally after the connection info is resolved. Instantiates the
   * appropriate driver (SqlDatabaseConnection, DocDatabaseConnection, or
   * KeyValDatabaseConnection) based on $archeType.
   */
  public function init(): void {
    switch ($this->archeType) {

      case DatabaseConnection::ARCHETYPE_RELATIONAL:
          $this->connectionObj = new SqlDatabaseConnection($this->connectionInfo['type'],
                                                           $this->connectionInfo['host'], $this->connectionInfo['port'],$this->connectionInfo['name'], $this->connectionInfo['charset'],
                                                           $this->connectionInfo['user'], $this->connectionInfo['password'],"",$this->connectionInfo['persistent'],$this->connectionInfo['extra']);
          $this->connectionManager = new SqlConnectionManager($this->connectionObj);break;


      case DatabaseConnection::ARCHETYPE_DOCUMENT:
          $this->connectionObj = new DocDatabaseConnection($this->connectionInfo['type'],
                                                           $this->connectionInfo['host'], $this->connectionInfo['port'],$this->connectionInfo['name'], $this->connectionInfo['charset'],
                                                           $this->connectionInfo['user'], $this->connectionInfo['password'],"",$this->connectionInfo['persistent'],$this->connectionInfo['extra']);
          $this->connectionManager = new DocConnectionManager($this->connectionObj);break;

      case DatabaseConnection::ARCHETYPE_KEYVAL:
          $this->connectionObj = new KeyValDatabaseConnection($this->connectionInfo['type'],
                                                           $this->connectionInfo['host'], $this->connectionInfo['port'],$this->connectionInfo['name'], $this->connectionInfo['charset'],
                                                           $this->connectionInfo['user'], $this->connectionInfo['password'],"",$this->connectionInfo['persistent'],$this->connectionInfo['extra']);
          $this->connectionManager = new KeyValConnectionManager($this->connectionObj);break;
    }
  }

  /**
   *
   * @return string
   */
  public function getconnectionName() {
    return $this->connection;
  }

  /**
   *
   * @return string
   */
  public function getObjectName() {
    return $this->objectName;
  }

  /**
   * Return the primary key field name(s) for this entity.
   *
   * @return array
   */
  public function getPrimaryKey(): array {
    return $this->primaryKey;
  }

  /**
   * Override the connection manager (useful for testing with stubs).
   *
   * @param SqlConnectionManager|DocConnectionManager|KeyValConnectionManager $connManager
   */
  public function setConnectionManager(mixed $connManager): void {
    $this->connectionManager = $connManager;
  }

  /**
   * Return the active connection manager.
   *
   * @return SqlConnectionManager|DocConnectionManager|KeyValConnectionManager|null
   */
  public function getconnectionManager() {
    return $this->connectionManager;
  }

  /**
   * Retrieve object schema. Tries from cache first, if a cached version doesn't exist
   * retrieves it from the DB and caches it.
   */
  protected function _retrieveRelationalDataDefinition() {

    if (self::$schemaCacheRead !== null && !$this->noCache) {
      $cached = (self::$schemaCacheRead)($this->objectName);
      if ($cached !== false) {
        $this->dataDefinition = $cached;
        foreach ($this->dataDefinition as $field => $deets) {
          if ($deets['isPrimary']) {
            $this->primaryKey[$field] = $deets;
            $this->primaryKey[$field]['value'] = '';
          }
        }
        return;
      }
    }

    // Retrieve via DB connection
    $dbConn = $this->connectionObj;
    $this->dataDefinition = $dbConn->getSchema($this->objectName);

    if (self::$schemaCacheWrite !== null && !$this->noCache) {
      (self::$schemaCacheWrite)($this->objectName, $this->dataDefinition);
    }

    // Primary keys
    foreach ($this->dataDefinition as $field => $deets) {
      if ($deets['isPrimary']) {
        $this->primaryKey[$field] = $deets;
        $this->primaryKey[$field]['value'] = '';
      }
    }
  }

  /**
   * returns Database Type
   * @return mixed
   */
  final protected function _loadConnectionInfo() {
    if (self::$configResolver === null) {
      throw new DataStoreException(
        "DataStore::setConfigResolver() must be called before using DataStore. " .
        "In a Taphra app this is wired automatically via bootstrap.php."
      );
    }
    $dbInfo = (self::$configResolver)($this->connection);

    //TODO: have a loadup default somewhere in DatabaseConnection.class.php..
    $dbInfo['persistent'] = isset($dbInfo['persistent']) ? $dbInfo['persistent'] : true;
    $dbInfo['charset'] = isset($dbInfo['charset']) ? $dbInfo['charset'] : "utf8";
    $dbInfo['extra'] = isset($dbInfo['extra']) ? $dbInfo['extra'] : [];

    $this->connectionInfo = $dbInfo;

    $typeStr = $dbInfo['type'];
    $dbTypes = array_flip(DatabaseConnection::$TYPES_STRINGS);
    $this->type = $dbTypes[$typeStr];

    $this->archeType = DatabaseConnection::dbArcheType($this->type);
  }

  /**
   *
   * @return mixed
   */
  public function getArcheType() {
    return $this->archeType;
  }

  /**
   *
   * @return mixed
   */
  public function getType() {
    return $this->type;
  }

  /**
   * 1. Does Runtime binding for finders. FUTURE RELEASE.
   *
   * 2. Will pass down the call to the connection manager.
   *
   * @param mixed $name
   * @param mixed $arguments
   */
  public function __call(string $name, array $arguments): mixed {
    $this->unlink();
    return call_user_func_array(array($this->connectionManager,$name),$arguments);
  }

  /**
   *
   * @param mixed $name
   * @return mixed
   * @throws DataStoreException
   */
  public function get(string $name): mixed {
    if (array_key_exists($name,$this->activeRecord)) {
      $this->unlink();
      return $this->activeRecord[$name];
    } else {
      throw new DataStoreException("'$name': unknown property");
    }
  }

  /**
   *
   * @param mixed $name if array is provided $value is discarded and instead function expects an array of key=>value
   * @param mixed $value
   */
  public function set(string $name, mixed $value = null): void {
    if (is_array($name)) {
      foreach($name as $k=>$v) {
        $this->activeRecord[$k] = $v;
      }
    } else {
      $this->activeRecord[$name] = $value;
    }
    $this->unlink();
  }

  /**
   * Mass-assign fields from an array, respecting $fillable / $guarded.
   *
   * @param  array $data  Associative array of field => value
   * @return $this
   */
  public function fill(array $data): self {
    foreach ($data as $field => $value) {
      if ($this->isFillable($field)) {
        $this->activeRecord[$field] = $value;
      }
    }
    $this->unlink();
    return $this;
  }

  /**
   * Determine whether a field is mass-assignable.
   *
   * Rules (in order):
   *  1. If $fillable is non-empty, only those fields are allowed.
   *  2. Otherwise if $guarded contains '*', nothing is allowed.
   *  3. Otherwise, any field not in $guarded is allowed.
   *
   * @param  string $field
   * @return bool
   */
  public function isFillable(string $field): bool {
    if (!empty($this->fillable)) {
      return in_array($field, $this->fillable, true);
    }
    if (in_array('*', $this->guarded, true)) {
      return false;
    }
    return !in_array($field, $this->guarded, true);
  }

  /**
   * Mass-assign fields bypassing $fillable / $guarded — for trusted internal code.
   *
   * @param  array $data
   * @return $this
   */
  public function forceFill(array $data): self {
    foreach ($data as $field => $value) {
      $this->activeRecord[$field] = $value;
    }
    $this->unlink();
    return $this;
  }

  /**
   * Return a fresh query builder for this DataStore.
   *
   * @return DataStoreQueryBuilder
   */
  public function query(): DataStoreQueryBuilder {
    return new DataStoreQueryBuilder($this);
  }

  /**
   *
   * @param mixed $conditions array, String or Criteria
   * @param integer $count
   * @param integer $offset
   * @param string $orderField
   * @param string $order
   * @param boolean $skipHooks
   * @param mixed $cacheRules
   * @return DataStoreCollection
   */
  public function find(mixed $conditions = [], mixed $count = 0, mixed $offset = 0, mixed $orderField = false, mixed $order = false, bool $skipHooks = false, mixed $cacheRules = null): DataStoreCollection {

    if ($this->noCache) $cacheRules = null;

    if ($skipHooks || $this->beforeFind($conditions)) {
      $args = [$conditions, $this->objectName, $this->links, $count, $offset, $orderField, $order];
      if (self::$resultCacheDriver !== null && $cacheRules !== null) {
        $result = (self::$resultCacheDriver)([$this->connectionManager, 'find'], $args, $cacheRules);
      } else {
        $result = $this->connectionManager->find(...$args);
      }

      if (!$skipHooks) {
        $this->afterFind($conditions, $result);
        $this->fireObservers('afterFind', $conditions, $result);
      }

      $this->unlink();

      return new DataStoreCollection($result ?: [], get_class($this));
    }

    $this->unlink();

    return new DataStoreCollection([]);
  }

  /**
   * Return the count of records matching the given conditions.
   *
   * @param  mixed $conditions WHERE clause string or Criteria object.
   * @param  mixed $cacheRules Cache rules; null skips caching.
   * @return int
   */
  public function findCount(mixed $conditions = [], mixed $cacheRules = null): int {
    if ($this->noCache) $cacheRules = null;
    $this->unlink();
    if (self::$resultCacheDriver !== null && $cacheRules !== null) {
      return (int) (self::$resultCacheDriver)([$this->connectionManager, 'findCount'], [$conditions, $this->objectName], $cacheRules);
    }
    return (int) $this->connectionManager->findCount($conditions, $this->objectName);
  }

  /**
   * Return the first matching record directly (not wrapped in an array), or null.
   * Alias for find($conditions, 1) that unwraps the result.
   *
   * @param  mixed $conditions
   * @return DataStoreRow|null
   */
  public function findOne(mixed $conditions = array()): ?DataStoreRow {
    return $this->find($conditions, 1)->first();
  }

  /**
   * Like find() but throws NotFoundException if no rows match.
   *
   * @param  mixed $conditions
   * @param  int   $count
   * @param  int   $offset
   * @param  mixed $orderField
   * @param  mixed $order
   * @throws \Taphra\Exceptions\NotFoundException
   * @return DataStoreCollection
   */
  public function findOrFail(mixed $conditions = array(), mixed $count = 0, mixed $offset = 0, mixed $orderField = false, mixed $order = false): DataStoreCollection {
    $result = $this->find($conditions, $count, $offset, $orderField, $order);
    if ($result->isEmpty()) {
      throw new \Taphra\Exceptions\NotFoundException("No records found for " . $this->objectName);
    }
    return $result;
  }

  /**
   * Return true if any rows match the given conditions.
   *
   * @param  mixed $conditions
   * @return bool
   */
  public function exists(mixed $conditions = []): bool {
    return ((int) $this->findCount($conditions)) > 0;
  }

  /**
   * Return a flat array of values for a single column across all matching rows.
   *
   * @param  string $column
   * @param  mixed  $conditions
   * @return array
   */
  public function pluck(string $column, mixed $conditions = array()): array {
    $rows = $this->find($conditions);
    if ($rows->isEmpty()) return [];
    $out = [];
    foreach ($rows as $row) {
      if (isset($row[$column])) {
        $out[] = $row[$column];
      }
    }
    return $out;
  }

  /**
   * Process all matching rows in batches to avoid memory exhaustion.
   *
   * @param  int      $size      Batch size
   * @param  callable $callback  function(array $batch): void|false  Return false to stop.
   * @param  mixed    $conditions
   */
  public function chunk(int $size, callable $callback, mixed $conditions = array()): void {
    $size   = max(1, $size);
    $offset = 0;
    while (true) {
      $batch = $this->find($conditions, $size, $offset);
      if ($batch->isEmpty()) break;
      $result = $callback($batch);
      if ($result === false) break;
      if (count($batch) < $size) break;
      $offset += $size;
    }
  }

  /**
   * Find the first record matching $conditions, or create a new one with
   * array_merge($conditions, $data) if none exists.
   *
   * @param  array $conditions  Fields used to look up the record
   * @param  array $data        Extra fields merged in on create
   * @return array              The found or newly-created record
   */
  public function firstOrCreate(array $conditions, array $data = []): array {
    $result = $this->findOne($conditions);
    if ($result !== null) {
      return $result;
    }
    $this->resetRecord();
    $this->forceFill(array_merge($conditions, $data));
    $this->save();
    return $this->getActiveRecord();
  }

  /**
   * Update the first record matching $conditions or insert a new one.
   *
   * @param  array $conditions  Lookup criteria
   * @param  array $data        Fields to set (merged with conditions for insert)
   * @return bool
   */
  public function updateOrCreate(array $conditions, array $data): bool {
    try {
      $this->connectionManager->getConnection()->beginTransaction();
    } catch (\Exception $e) {
      // Some connections don't support explicit transactions — proceed without
    }

    $result = $this->findOne($conditions);

    if ($result !== null) {
      $ret = (bool) $this->update($conditions, $data);
    } else {
      $this->resetRecord();
      $this->forceFill(array_merge($conditions, $data));
      $ret = (bool) $this->save();
    }

    try {
      $this->connectionManager->getConnection()->commit();
    } catch (\Exception $e) {
      // ignore
    }

    return $ret;
  }

	/**
	 *
	 * @return mixed associative array if composite key or simple value (scalar or else)
	 */
	public function getLastInsertId(): mixed {
		return $this->lastInsertId;
	}

  /**
   * Insert a record. Returns the insert ID on success, or false on failure.
   */
  public function insert(mixed $data = false, array $links = array()): mixed {

    if ($data) {
      $usedActiveRecord = false;
    } else {
      $usedActiveRecord = true;
      $data = $this->activeRecord;
    }

    $ret = $this->connectionManager->insert($data,$this->objectName,$links);

    if ($ret && !empty($this->primaryKey)) {
      $pdoLastId    = null;
      $resolvedIds  = [];

      foreach ($this->primaryKey as $k => $d) {
        if (isset($data[$k]) && $data[$k] !== '' && $data[$k] !== null) {
          $resolvedIds[$k] = $data[$k];
        } else {
          if ($pdoLastId === null) {
            $pdoLastId = $this->connectionManager->lastInsertId();
          }
          $resolvedIds[$k] = $pdoLastId;
        }
      }

      if ($usedActiveRecord) {
        foreach ($resolvedIds as $k => $v) {
          $this->primaryKey[$k]['value'] = $v;
          $this->activeRecord[$k]        = $v;
        }
      }

      $this->lastInsertId = count($resolvedIds) === 1 ? reset($resolvedIds) : $resolvedIds;
    }

    $this->unlink();

    return $ret ? $this->lastInsertId : false;
  }

  /**
   * returns primary key value for supplied record
   * @param mixed $data
   */
  protected function _getKeyValue(mixed $data): mixed {
    $val = array();
    if (!empty($this->primaryKey)) {
      foreach($this->primaryKey as $f=>$keyDeets) {
        $val[$f] = ("=" . $data[$f]);
      }
      return $val;
    }

    throw new DataStoreException("No Key defined so getKeyValue() can return a valid value.");
  }

  /**
   *
   * @param mixed $datum
   * @param mixed $links
   * @return mixed
   */
  protected function _saveOne(mixed $datum, array $links): mixed {
    //if override insert...else figure it out
    if ($this->insertWhenSave) {
      return $this->insert($datum,$links);
    } elseif (!empty($this->primaryKey)) {
      //key present? update..else insert
      $key = $this->_getKeyValue($datum);
    }
  }

  /**
   * Save the record.
   *
   * @param  array|bool  $data       Record data; false uses $this->activeRecord.
   * @param  bool        $skipHooks  True to skip beforeSave/afterSave hooks.
   * @param  array       $links      Related DataStore links for cascading writes.
   * @return mixed
   * @throws DataStoreException
   */
  public function save(mixed $data = false, bool $skipHooks = false, array $links = []): mixed {

    if ($data) {
      $savedData = $data;
    } else {
      $savedData = $this->activeRecord;
    }

    //passing an array of data arrays? Bulk save
    if (isset($savedData[0]) && is_array($savedData[0])) {
      foreach($savedData as $d) {
        $ret[]= $this->save($d,$skipHooks,$links);
      }
      return $ret;
    }

    $result = false;
    if (!empty($savedData)) {
      if ($skipHooks || $this->beforeSave($savedData)) {
        //insert or update?
        if ($this->insertWhenSave) {
          //data rather than savedData because insert needs to know if we're using activeRecord or param
          $result = $this->insert($data,$links);
          if ($result) {
            $this->insertWhenSave =  false;
          }
        } elseif (!empty($this->primaryKey)) {
          // Only UPDATE when every primary-key column is present and non-null in
          // the data. If any PK column is missing the record is new → INSERT.
          $hasPk = true;
          foreach ($this->primaryKey as $f => $keyDeets) {
            if (!array_key_exists($f, $savedData) || $savedData[$f] === null || $savedData[$f] === '') {
              $hasPk = false;
              break;
            }
          }
          if ($hasPk) {
            $key = $this->_getKeyValue($savedData);
            //data rather than savedData because update needs to know if we're using activeRecord or param
            $result = $this->update($key,$data,$links);
          } else {
            $result = $this->insert($data,$links);
          }
        } else {
          throw new DataStoreException("Primary Key not defined for $this->objectName... Save aborted.");
        }
        if (!$skipHooks) {
          $this->afterSave($savedData, $result);
          $this->fireObservers('afterSave', $savedData, $result);
        }
        return $result;
      }
    } else {
      throw new DataStoreException("data is empty. aborting save");
    }
  }


  /**
   * Atomically save the current DataStore and optionally a set of related
   * DataStore instances in a single database transaction.
   *
   * @param  array|false $data          Record data; false uses activeRecord.
   * @param  bool        $skipHooks     Skip beforeSave/afterSave hooks.
   * @param  DataStore[] $relatedStores Additional DataStore instances to save.
   * @return mixed                      Insert ID / true on success; false on failure.
   */
  public function push(mixed $data = false, bool $skipHooks = false, array $relatedStores = []): mixed {
    $conn = null;
    $inTransaction = false;

    try {
      $conn = $this->connectionManager->getConnection();
      $conn->beginTransaction();
      $inTransaction = true;
    } catch (\Exception $e) {
      // Connection does not support explicit transactions — proceed without.
    }

    $result = $this->save($data, $skipHooks);

    if ($result === false) {
      if ($inTransaction && $conn) {
        try { $conn->rollback(); } catch (\Exception $e) {}
      }
      return false;
    }

    foreach ($relatedStores as $store) {
      if (!($store instanceof DataStore)) {
        if ($inTransaction && $conn) {
          try { $conn->rollback(); } catch (\Exception $e) {}
        }
        throw new DataStoreException('push(): $relatedStores must contain DataStore instances.');
      }
      $storeResult = $store->save();
      if ($storeResult === false) {
        if ($inTransaction && $conn) {
          try { $conn->rollback(); } catch (\Exception $e) {}
        }
        return false;
      }
    }

    if ($inTransaction && $conn) {
      try { $conn->commit(); } catch (\Exception $e) {}
    }

    return $result;
  }

  /**
   *
   * @param array|Criteria $criteria
   * @param array|boolean $data
   * @param array $links
   * @return array
   */
  public function update(mixed $criteria, mixed $data = false, array $links = array()): mixed {
    if ($data) {
      $usedActiveRecord = false;
    } else {
      $usedActiveRecord = true;
      $data = $this->activeRecord;
    }

    $ret = $this->connectionManager->update($criteria,$data,$this->objectName,$links);

    $this->unlink();

    return $ret;
  }

  /**
   * Delete records matching the given criteria, or the active record if none given.
   *
   * @param  string|Criteria|bool $criteria WHERE clause, Criteria object, or false to use activeRecord.
   * @return bool|int
   */
  public function delete(mixed $criteria = false): mixed {
    if (!$criteria) {
      if (empty($this->activeRecord)) return false;
      $usedActiveRecord = true;
    } else {
      $usedActiveRecord = false;
    }

    if (!$this->beforeDelete($criteria)) {
      return false;
    }

    $ret = $this->connectionManager->delete($criteria,$this->objectName);

    if ($usedActiveRecord && $ret) {
      $this->resetRecord();
    }

    $this->unlink();

    $this->afterDelete($criteria, $ret);
    $this->fireObservers('afterDelete', $criteria, $ret);

    return $ret;
  }

  /**
   * Insert a row, or update it on a unique-key conflict.
   *
   * Delegates to the driver-native upsert (INSERT … ON DUPLICATE KEY UPDATE for MySQL,
   * INSERT … ON CONFLICT … DO UPDATE SET for PostgreSQL/SQLite, MERGE for MSSQL).
   *
   * Does NOT fire beforeSave/afterSave hooks — use save() for hook-aware writes.
   *
   * @param  array         $data             Full column → value map to insert or update.
   * @param  string[]      $conflictColumns  Column(s) that define uniqueness (the ON CONFLICT target).
   * @param  string[]|null $updateColumns    Columns to update on conflict. Defaults to all non-conflict columns.
   * @return void
   * @throws \Taphra\Db\DataStoreException
   */
  public function upsert(array $data, array $conflictColumns, ?array $updateColumns = null): void
  {
      $conn = $this->connectionManager->getConnection();
      (new SqlQuery($conn))
          ->upsert($this->objectName, $data, $conflictColumns, $updateColumns)
          ->execute();
  }

  /**
   * Insert one or more rows into a pivot (junction) table.
   *
   * @param  string     $pivotTable  Junction table name.
   * @param  string     $localKey    Column in pivot referencing current DataStore.
   * @param  string     $foreignKey  Column in pivot referencing related records.
   * @param  mixed      $idsOrData   Scalar ID, array of scalar IDs, or array of full row arrays.
   * @return bool
   * @throws DataStoreException
   */
  public function attach(string $pivotTable, string $localKey, string $foreignKey, mixed $idsOrData): mixed {
    $localValue = $this->_getCurrentPkValue();

    $rows = $this->_normalisePivotInput($foreignKey, $idsOrData);

    foreach ($rows as $row) {
      $row[$localKey] = $localValue;
      $this->connectionManager->insert($row, $pivotTable);
    }

    return true;
  }

  /**
   * Remove rows from a pivot (junction) table.
   *
   * @param  string        $pivotTable  Junction table name.
   * @param  string        $localKey    Column in pivot referencing current DataStore.
   * @param  string        $foreignKey  Column in pivot referencing related records.
   * @param  mixed|null    $ids         Scalar ID, array of IDs, or null to remove all.
   * @return bool
   * @throws DataStoreException
   */
  public function detach(string $pivotTable, string $localKey, string $foreignKey, mixed $ids = null): mixed {
    $localValue = $this->_getCurrentPkValue();

    $criteria = new Criteria($localKey, '=', $localValue);

    if ($ids !== null) {
      $idList = is_array($ids) ? $ids : [$ids];
      $criteria->add($foreignKey, 'IN', $idList);
    }

    $this->connectionManager->delete($criteria, $pivotTable);

    return true;
  }

  /**
   * Return the value of the current active record's primary key.
   *
   * @return mixed
   * @throws DataStoreException
   */
  protected function _getCurrentPkValue() {
    if (!empty($this->primaryKey)) {
      $pkDef = reset($this->primaryKey);
      if (isset($pkDef['value']) && $pkDef['value'] !== null) {
        return $pkDef['value'];
      }
    }
    throw new DataStoreException(
      get_class($this) . '::attach/detach requires an active record with a primary key value. ' .
      'Call read() or save() first.'
    );
  }

  /**
   * Normalise the $idsOrData argument of attach() into an array of row arrays.
   *
   * @param  string $foreignKey
   * @param  mixed  $idsOrData
   * @return array
   */
  protected function _normalisePivotInput(string $foreignKey, mixed $idsOrData): array {
    if (!is_array($idsOrData)) {
      return [[$foreignKey => $idsOrData]];
    }

    // Indexed array of scalars → convert each to a row array
    if (isset($idsOrData[0]) && !is_array($idsOrData[0])) {
      $rows = [];
      foreach ($idsOrData as $id) {
        $rows[] = [$foreignKey => $id];
      }
      return $rows;
    }

    // Already an array of row arrays — return as-is
    return $idsOrData;
  }


  /**
   * Deletes according to criteria if given, or the current records.
   * Then also deletes records from the linked Data Stores.
   *
   * @param mixed $criteria
   */
  public function cascadeDelete(mixed $criteria = false): mixed {
    if (!$criteria) {
      if (empty($this->activeRecord)) return false;
      $criteria = $this->_getKeyValue($this->activeRecord);
    }

    // Fetch parent rows to resolve FK values for each child table
    if (!empty($this->links)) {
      $parents = $this->connectionManager->find($criteria, $this->objectName);

      foreach ($this->links as $link) {
        // Only cascade deletes for explicit parent→child associations
        if (!in_array($link['name'], ['hasMany', 'hasOne'])) {
          continue;
        }
        foreach ($link['conditions'] as $condition) {
          foreach ($condition as $parentRef => $childRef) {
            $parentParts = explode('.', $parentRef, 2);
            $childParts  = explode('.', $childRef,  2);
            if (count($childParts) !== 2) continue;

            $parentPkCol = count($parentParts) === 2 ? $parentParts[1] : $parentRef;
            $childTable  = $childParts[0];
            $childFkCol  = $childParts[1];

            $parentIds = array_filter(
              array_column((array) $parents, $parentPkCol),
              function ($v) { return $v !== null && $v !== ''; }
            );
            if (empty($parentIds)) continue;

            $conn = $this->connectionManager->getConnection();
            $escaped = array_map(
              function ($v) use ($conn) { return "'" . $conn->escapeValue((string) $v) . "'"; },
              $parentIds
            );
            $inClause = '`' . $childFkCol . '` IN (' . implode(',', $escaped) . ')';
            $this->connectionManager->delete($inClause, $childTable);
          }
        }
      }
    }

    $ret = $this->connectionManager->delete($criteria, $this->objectName);
    $this->unlink();
    return $ret;
  }

  /**
   * Reset to a blank record and flag the next save() call as an INSERT.
   *
   * Call this before fill() + save() when inserting a new row via the
   * instance-based active-record pattern.
   *
   * For the static factory pattern use the static create() method instead:
   *   $user = UserDataStore::create(['name' => 'Alice']);
   */
  public function resetRecord(): void {
    $this->insertWhenSave = true;
    $this->activeRecord = array();

    if ($this->primaryKey) {
      foreach($this->primaryKey as $k=>&$d) {
        $d['value'] = '';
      }
    }

    $this->unlink();
  }

  /**
   * Return the currently loaded active record array.
   *
   * @return array
   */
  public function getActiveRecord(): array {
    return $this->activeRecord;
  }

  /**
   * Read into active record
   * @param mixed $id could be a simple value or a composed key
   */
  public function read(mixed $id): mixed {

    if (is_array($id)) {
      $conditions = new Criteria($id);
    } else {
      $k = array_keys($this->primaryKey);
      $k = $k[0];
      $conditions = array($k => $id);
    }

    $rec = $this->find($conditions,1);

    if (!$rec->isEmpty()) {
      $this->insertWhenSave = false;
      $first = $rec->first();
      // Rows from find() are flat — $first['email'], not $first['users']['email'].
      $data = is_array($first) ? $first : $first->toArray();
      $this->refreshActiveRecord($data);
      return $this->activeRecord;
    } else {
      $this->insertWhenSave = true;
      return false;
    }
  }

  /**
   * Overwrite the active record with $data and update primary key values.
   *
   * @param array $data Row data from the database.
   */
  protected function refreshActiveRecord(array $data): void {
    $this->activeRecord = $data;
    foreach($this->primaryKey as $k=>&$d) {
      if (isset($data[$k])) {
        $d['value'] = $data[$k];
      }
    }
  }

  /**
   * Hook called before find(). Return false to abort the query.
   *
   * @param  mixed $conditions
   * @return bool
   */
  public function beforeFind(mixed &$conditions): bool {
    return true;
  }

  /**
   * Apply column casts to result rows after a find().
   *
   * @param mixed $conditions
   * @param mixed $result
   * @return bool
   */
  public function afterFind(mixed $conditions, mixed &$result): void {
    if (!is_array($result)) {
      return;
    }

    foreach ($result as &$row) {
      if (!is_array($row)) {
        continue;
      }
      // Apply column casts
      if (!empty($this->casts)) {
        foreach ($this->casts as $col => $type) {
          if (array_key_exists($col, $row)) {
            $row[$col] = $this->_castValue($row[$col], $type);
          }
        }
      }
      // Wrap in a typed DataStoreRow with origin context so save()/delete() work
      $row = new DataStoreRow($row, $this->casts, static::class, $this->primaryKey);
    }
    unset($row);
  }

  /**
   * Serialize casted fields back to storage format before save().
   *
   * @param  mixed $data
   * @return bool
   */
  public function beforeSave(mixed $data): bool {
    if (!empty($this->casts) && is_array($this->activeRecord)) {
      foreach ($this->casts as $col => $type) {
        if (array_key_exists($col, $this->activeRecord)) {
          $this->activeRecord[$col] = $this->_serializeCastValue($this->activeRecord[$col], $type);
        }
      }
    }

    return true;
  }

  /**
   * Called after a successful save(). Override to add post-save logic.
   * Registered observers are notified automatically — no need to call parent::afterSave().
   */
  public function afterSave(mixed $data, mixed $result): void {
  }

  // -------------------------------------------------------------------------
  // Cast helpers
  // -------------------------------------------------------------------------

  /**
   * Cast a raw DB value to its PHP type.
   *
   * @param  mixed  $value
   * @param  string $type
   * @return mixed
   */
  protected function _castValue(mixed $value, string $type): mixed {
    if ($value === null) return null;

    switch (strtolower($type)) {
      case 'bool':
      case 'boolean':
        return (bool) $value;

      case 'int':
      case 'integer':
        return (int) $value;

      case 'float':
      case 'double':
        return (float) $value;

      case 'string':
        return (string) $value;

      case 'array':
      case 'json':
        if (is_array($value)) return $value;
        $decoded = json_decode((string) $value, true);
        return $decoded !== null ? $decoded : [];

      case 'object':
        if (is_object($value)) return $value;
        return json_decode((string) $value);

      case 'datetime':
        if ($value instanceof \DateTime) return $value;
        try {
          return new \DateTime((string) $value);
        } catch (\Exception $e) {
          return null;
        }

      default:
        return $value;
    }
  }

  /**
   * Serialize a PHP value back to a storage-ready format before save().
   *
   * @param  mixed  $value
   * @param  string $type
   * @return mixed
   */
  protected function _serializeCastValue(mixed $value, string $type): mixed {
    if ($value === null) return null;

    switch (strtolower($type)) {
      case 'bool':
      case 'boolean':
        return $value ? 1 : 0;

      case 'array':
      case 'json':
        if (is_array($value) || is_object($value)) {
          return json_encode($value);
        }
        return (string) $value;

      case 'object':
        if (is_object($value) || is_array($value)) {
          return json_encode($value);
        }
        return (string) $value;

      case 'datetime':
        if ($value instanceof \DateTime) {
          return $value->format('Y-m-d H:i:s');
        }
        return (string) $value;

      default:
        return $value;
    }
  }

  /**
   * Called before delete(). Return false to abort the delete.
   * @param mixed $criteria
   * @return bool
   */
  public function beforeDelete(mixed $criteria): bool {
    return true;
  }

  /**
   * Called after delete() completes.
   * @param mixed $criteria
   * @param mixed $result
   */
  public function afterDelete(mixed $criteria, mixed $result): void {
  }



  private function unlink() {
    $this->links = array();
  }

  protected function &link($dataStoreName,$conditions,$linkName,$linkType=self::LINK_LEFT,$skipdataStoreCheck=false) {

    if (!$skipdataStoreCheck) {
      $class = self::studlyCaps($dataStoreName) . "DataStore";
    }
    if ($skipdataStoreCheck || (!$skipdataStoreCheck && class_exists($class)) ) {
      $this->links[] = array(
        'className'  => $dataStoreName,
        'conditions' => $conditions,
        'type'       => $linkType,
        'name'       => $linkName,
      );
    } else {
      throw new DataStoreException("Data Store $dataStoreName could not be found");
    }

    return $this;
  }

  /**
   * @param mixed $relationName
   * @param mixed $dataStoreName
   * @param mixed $rightField
   * @param mixed $otherConditions
   *
   * @throws DataStoreException
   */
  private function oneToOneOrMany(string $relationName, string $dataStoreName, string $rightField, mixed $otherConditions = false, string $linkType = self::LINK_LEFT): mixed {

    $class = self::studlyCaps($dataStoreName) . "DataStore";
    if (!class_exists($class)) {
      throw new DataStoreException("Data Store $dataStoreName could not be found");
    }

    $conditions = array();
    if (is_array($rightField)) {
      $i=0;
      foreach($this->primaryKey as $k=>$v) {
        $conditions[] = array("{$this->objectName}.{$k}"=>"{$dataStoreName}.{$rightField[$i]}");
        $i++;
      }
    } else {
      $k = array_keys($this->primaryKey);
      $k = $k[0];
      $conditions[] = array($k => $rightField);
    }

    if ($otherConditions && is_array($otherConditions)) {
      $conditions = array_merge($conditions,$otherConditions);
    }

    $this->link($dataStoreName, $conditions, $relationName,$linkType,false);
    return null;
  }

  /**
   *
   * @param mixed $dataStoreName
   * @param mixed $rightField string or  array if we're dealing with a composite key
   * @param mixed $otherConditions
   * @return \DataStore
   */
  protected function &hasMany($dataStoreName,$rightField,$otherConditions=false,$linkType=self::LINK_LEFT) {

    $relationId = "hasMany*{$dataStoreName}*{$rightField}*{$linkType}";

    if (isset($this->linkCache[$relationId])) {
      return $this;
    }

    if ($linkType==self::LINK_RIGHT) {
      throw new DataStoreException("Right join not allowed for hasMany");
    }

    $this->oneToOneOrMany("hasMany", $dataStoreName, $rightField,$otherConditions,$linkType);


    $this->linkCache[$relationId] = $relationId;

    return $this;
  }

  /**
   *
   * @param mixed $dataStoreName
   * @param mixed $rightField string or array
   * @param mixed $otherConditions
   * @return \DataStore
   */
  protected function &hasOne($dataStoreName,$rightField,$otherConditions=false,$linkType=self::LINK_LEFT) {

    $relationId = "hasOne*{$dataStoreName}*{$rightField}*{$linkType}";

    if (isset($this->linkCache[$relationId])) {
      return $this;
    }

    if ($linkType==self::LINK_RIGHT) {
      throw new DataStoreException("Right join not allowed for hasOne");
    }

    $this->oneToOneOrMany("hasOne", $dataStoreName, $rightField,$otherConditions,$linkType);

    $this->linkCache[$relationId] = $relationId;

    return $this;
  }

  /**
   *
   * @param mixed $dataStoreName
   * @param mixed $rightField string or array
   * @param mixed $otherConditions
   * @return \DataStore
   */
  protected function &has($dataStoreName,$rightField,$otherConditions=false,$linkType=self::LINK_LEFT) {

    if ($linkType==self::LINK_RIGHT) {
      throw new DataStoreException("Right join not allowed for has");
    }

    $this->oneToOneOrMany("has", $dataStoreName, $rightField,$otherConditions,$linkType);
    return $this;
  }

  /**
   *
   * @param mixed $dataStoreName
   * @param mixed $leftField
   * @param mixed $rightField
   * @param mixed $otherConditions
   * @param mixed $linkType
   * @return \DataStore
   * @throws DataStoreException
   */
  protected function &belongsTo($dataStoreName,$leftField,$rightField='',$otherConditions=false,$linkType=self::LINK_LEFT) {

    $relationId = "belongsTo*{$dataStoreName}*{$leftField}*{$rightField}*{$linkType}";

    if (isset($this->linkCache[$relationId])) {
      return $this;
    }

    if ($linkType==self::LINK_RIGHT) {
      throw new DataStoreException("Right join not allowed for belongsTo");
    }

    if (!$rightField) {
      $class = self::studlyCaps($dataStoreName) . "DataStore";
      if (!class_exists($class)) {
        throw new DataStoreException("Data Store $dataStoreName could not be found");
      }

      $ds = new $class();
      $rightField = array_keys($ds->getPrimaryKey());
    }

    $conditions = array();
    if (is_array($leftField)) {
      $i=0;
      foreach($rightField as $k) {
        $conditions[] = array("{$dataStoreName}.{$k}"=>"{$this->objectName}.{$leftField[$i]}");
        $i++;
      }
    } else {
      $rightKeys = array_keys((array)$rightField);
      $k = $rightKeys[0];
      $conditions[] = array("{$dataStoreName}.{$k}" => "{$this->objectName}.{$leftField}");
    }

    if ($otherConditions && is_array($otherConditions)) {
      $conditions = array_merge($conditions,$otherConditions);
    }

    $this->link($dataStoreName, $conditions, "belongsTo",$linkType);

    $this->linkCache[$relationId] = $relationId;

    return $this;
  }

  /**
   *
   * @param mixed $dataStoreName
   * @param string $pivotTable
   * @param mixed $leftField string or array
   * @param mixed $rightField string or array
   * @return \DataStore
   */
  protected function &belongsToMany($dataStoreName,$pivotTable,$leftField,$rightField,$linkType=self::LINK_LEFT) {

    $relationId = "belongsToMany*{$dataStoreName}*{$pivotTable}*{$leftField}*{$rightField}*{$linkType}";

    if (isset($this->linkCache[$relationId])) {
      return $this;
    }

    if ($linkType==self::LINK_RIGHT) {
      throw new DataStoreException("Right join not allowed for belongsToMany");
    }

    $conditions = array();

    //1. current.id=pivotTable.leftField
    if (is_array($leftField)) {
      $i=0;
      foreach($this->primaryKey as $k=>$v) {
        $conditions[] = array("{$this->objectName}.{$k}"=>"{$pivotTable}.{$leftField[$i]}");
        $i++;
      }
    } else {
      $k = array_keys($this->primaryKey);
      $k = $k[0];
      $conditions[] = array("{$this->objectName}.{$k}" => "{$pivotTable}.{$leftField}");
    }
    $this->link($dataStoreName, $conditions, "belongsToManyLeft",$linkType,true);

    //2. pivotTable.rightField = dataStoreName.id
    $conditions = array();
    $class = self::studlyCaps($dataStoreName) . "DataStore";
    if (!class_exists($class)) {
      throw new DataStoreException("Data Store $dataStoreName could not be found");
    }
    $ds = new $class();
    $dsPrimaryKey = $ds->getPrimaryKey();

    if (is_array($rightField)) {
      $i=0;
      foreach($dsPrimaryKey as $k=>$v) {
        $conditions[] = array("{$dataStoreName}.{$k}"=>"{$this->objectName}.{$rightField[$i]}");
        $i++;
      }
    } else {
      $k = array_keys($dsPrimaryKey);
      $k = $k[0];
      $conditions[] = array("{$dataStoreName}.{$k}" => "{$this->objectName}.{$rightField}");
    }
    $this->link($dataStoreName, $conditions, "belongsToManyRight",$linkType,true);

    $this->linkCache[$relationId] = $relationId;

    return $this;
  }

  /**
   * Ad-hoc association: add a JOIN to the next find() call.
   *
   * @param  string $dataStoreName  Table/DataStore name to join
   * @param  array  $conditions     Join conditions
   * @param  int    $linkType       self::LINK_LEFT (default), LINK_RIGHT, LINK_INNER
   * @return $this
   */
  public function &with($dataStoreName, $conditions, $linkType = self::LINK_LEFT) {
    $this->link($dataStoreName, $conditions, 'with', $linkType, true);
    return $this;
  }

  /**
   *
   */
  public function closeConnection() {
    $this->connectionManager->close();
  }

  // ── Batch insert ──────────────────────────────────────────────────────────

  /**
   * Insert multiple rows in a single parameterised SQL statement.
   *
   * Rows are automatically split into chunks of $chunkSize so that enormous
   * datasets don't exhaust PDO placeholder limits or database memory.
   *
   * Borrowing from Django's bulk_create():
   *   - $chunkSize controls the maximum rows per statement (not per transaction).
   *   - $skipConflicts silently discards rows that violate a unique constraint
   *     (INSERT IGNORE for MySQL/MariaDB, INSERT OR IGNORE for SQLite,
   *      ON CONFLICT DO NOTHING for PostgreSQL).  MSSQL falls back to a regular
   *      INSERT and surfaces the error.
   *
   * @param  array $rows           Associative row arrays; all must share the same column set.
   * @param  int   $chunkSize      Max rows per statement (default 500).
   * @param  bool  $skipConflicts  Silently skip conflicting rows.
   * @return int                   Total rows accepted across all chunks.
   * @throws \Taphra\Db\DataStoreException  When called on a non-relational DataStore.
   */
  public function insertBatch(array $rows, int $chunkSize = 500, bool $skipConflicts = false): int
  {
      if (empty($rows)) {
          return 0;
      }

      if ($this->archeType !== DatabaseConnection::ARCHETYPE_RELATIONAL) {
          throw new DataStoreException(
              get_class($this) . '::insertBatch() is only supported for relational DataStores.'
          );
      }

      $chunkSize = max(1, $chunkSize);
      $inserted  = 0;

      foreach (array_chunk($rows, $chunkSize) as $chunk) {
          $inserted += $this->connectionObj->insertBatch($chunk, $this->objectName, $skipConflicts);
      }

      return $inserted;
  }

  /**
   * Upsert multiple rows in chunks, each chunk as a single parameterized
   * INSERT … ON CONFLICT DO UPDATE (MySQL/PG/SQLite) or per-row MERGE (MSSQL).
   *
   * @param  array         $rows            Rows to upsert — associative arrays sharing the same columns.
   * @param  string[]      $conflictColumns Columns that identify a conflict (PK or unique-index columns).
   * @param  string[]|null $updateColumns   Columns to overwrite on conflict. Defaults to every non-conflict column.
   * @param  int           $chunkSize       Max rows per statement (default 500).
   * @return int                            Driver-reported affected-row total.
   * @throws DataStoreException             When called on a non-relational DataStore.
   */
  public function upsertBatch(array $rows, array $conflictColumns, ?array $updateColumns = null, int $chunkSize = 500): int
  {
      if (empty($rows)) {
          return 0;
      }

      if ($this->archeType !== DatabaseConnection::ARCHETYPE_RELATIONAL) {
          throw new DataStoreException(
              get_class($this) . '::upsertBatch() is only supported for relational DataStores.'
          );
      }

      $chunkSize = max(1, $chunkSize);
      $upserted  = 0;

      foreach (array_chunk($rows, $chunkSize) as $chunk) {
          $upserted += $this->connectionObj->upsertBatch($chunk, $this->objectName, $conflictColumns, $updateColumns);
      }

      return $upserted;
  }

  // ── Global query filters ───────────────────────────────────────────────────

  /**
   * Named query filters registered per DataStore subclass.
   * Structure: [ DataStoreSubclass::class => ['filterName' => callable, ...] ]
   *
   * @var array<string, array<string, callable>>
   */
  private static array $queryFilters = [];

  /**
   * Register a named query filter on this DataStore class.
   *
   * Filters are callables that receive a DataStoreQueryBuilder and add
   * conditions to it.  They are applied automatically before every get(),
   * count(), and aggregate call on the query builder.
   *
   * Unlike Eloquent global scopes, filters are named so they can be selectively
   * bypassed without disabling all filters:
   *
   *   UserDataStore::addFilter('active', fn($q) => $q->where('active', 1));
   *
   *   UserDataStore::where('role', 'admin')->get();
   *   // → SELECT … WHERE active = 1 AND role = 'admin'
   *
   *   UserDataStore::where('role', 'admin')->unfiltered('active')->get();
   *   // → SELECT … WHERE role = 'admin'   (active filter bypassed)
   *
   *   UserDataStore::where('role', 'admin')->unfiltered()->get();
   *   // → SELECT … WHERE role = 'admin'   (all filters bypassed)
   *
   * @param string   $name  Unique filter name (e.g. 'active', 'tenant').
   * @param callable $fn    fn(DataStoreQueryBuilder): void — mutates the builder.
   */
  public static function addFilter(string $name, callable $fn): void
  {
      self::$queryFilters[static::class][$name] = $fn;
  }

  /**
   * Remove a named filter from this DataStore class.
   *
   * @param string $name  Filter name previously passed to addFilter().
   */
  public static function removeFilter(string $name): void
  {
      unset(self::$queryFilters[static::class][$name]);
  }

  /**
   * Remove all filters for this DataStore class.
   * Useful in tests to prevent cross-test filter pollution.
   */
  public static function flushFilters(): void
  {
      self::$queryFilters[static::class] = [];
  }

  /**
   * Return all registered filters for this DataStore class.
   *
   * @return array<string, callable>  Filter name → callable.
   */
  public static function getFilters(): array
  {
      return self::$queryFilters[static::class] ?? [];
  }

  // ── hasManyVia ─────────────────────────────────────────────────────────────

  /**
   * Two-hop JOIN relation: retrieve records from a target table that are linked
   * to the current record through a pivot (intermediate) table.
   *
   * Inspired by Eloquent's hasManyThrough but named distinctly and operating
   * directly on the active record.
   *
   * Example — Country → Users (country_id on users) → Posts (user_id on posts):
   *
   *   // In CountryDataStore:
   *   public function posts(): DataStoreCollection {
   *       return $this->hasManyVia(
   *           PostDataStore::class,  // target
   *           UserDataStore::class,  // pivot
   *           'country_id',          // FK on pivot referencing current table
   *           'user_id',             // FK on target referencing pivot table
   *       );
   *   }
   *
   * Generated SQL:
   *   SELECT posts.* FROM posts
   *   INNER JOIN users ON users.id = posts.user_id
   *   WHERE users.country_id = :currentId
   *
   * @param string $targetClass  DataStore class for the final result rows.
   * @param string $pivotClass   DataStore class for the intermediate table.
   * @param string $firstKey     FK column on the pivot table referencing this table's PK.
   * @param string $secondKey    FK column on the target table referencing the pivot table's PK.
   * @param string $localKey     PK column on this table (default 'id').
   * @param string $pivotKey     PK column on the pivot table (default 'id').
   * @return DataStoreCollection
   */
  protected function hasManyVia(
      string $targetClass,
      string $pivotClass,
      string $firstKey,
      string $secondKey,
      string $localKey = 'id',
      string $pivotKey = 'id'
  ): DataStoreCollection {
      $localValue = $this->activeRecord[$localKey] ?? null;

      if ($localValue === null) {
          return new DataStoreCollection([], $targetClass);
      }

      /** @var DataStore $pivotDs */
      $pivotDs  = new $pivotClass();
      /** @var DataStore $targetDs */
      $targetDs = new $targetClass();
      $conn     = $this->connectionObj;

      $escaped = is_numeric($localValue)
          ? (string) $localValue
          : "'" . $conn->escapeValue((string) $localValue) . "'";

      $sql = "SELECT {$targetDs->objectName}.* FROM {$targetDs->objectName}"
           . " INNER JOIN {$pivotDs->objectName}"
           . " ON {$pivotDs->objectName}.{$pivotKey} = {$targetDs->objectName}.{$secondKey}"
           . " WHERE {$pivotDs->objectName}.{$firstKey} = {$escaped}";

      $result = $conn->query($sql, true, false);
      return new DataStoreCollection($result ?: [], $targetClass);
  }

  // ── Polymorphic relations ──────────────────────────────────────────────────

  /**
   * Global alias → DataStore class registry for polymorphic relations.
   *
   * Populated by registerPolymorphicTypes().  Keyed by the string alias that
   * is stored in the `{morphName}_type` column (e.g. 'post', 'video').
   *
   * Storing aliases instead of class names is REQUIRED by design — storing PHP
   * class names in the database is a portability anti-pattern (refactoring class
   * names breaks data).
   *
   * @var array<string, string>  alias → DataStore FQCN
   */
  private static array $polymorphicTypeMap = [];

  /**
   * Register the type-alias map for polymorphic relations.
   *
   * Call this once in your bootstrap or service provider:
   *
   *   DataStore::registerPolymorphicTypes([
   *       'post'    => PostDataStore::class,
   *       'video'   => VideoDataStore::class,
   *       'podcast' => PodcastDataStore::class,
   *   ]);
   *
   * Unlike Eloquent's optional morphMap, this registry is REQUIRED before using
   * any polymorphicParent / polymorphicChildren / polymorphicChild call. Unregistered
   * type aliases throw immediately, preventing silent class-name persistence bugs.
   *
   * @param array<string, string> $map  alias → DataStore FQCN.
   */
  public static function registerPolymorphicTypes(array $map): void
  {
      foreach ($map as $alias => $class) {
          self::$polymorphicTypeMap[$alias] = $class;
      }
  }

  /**
   * Return the registered type alias for this DataStore class, or null.
   *
   * @return string|null
   */
  private function _myPolymorphAlias(): ?string
  {
      return array_search(static::class, self::$polymorphicTypeMap, true) ?: null;
  }

  /**
   * Retrieve the parent record of a polymorphic relation.
   *
   * Reads `{$morphName}_type` and `{$morphName}_id` from the active record,
   * looks up the class from the global type registry, and returns the parent row.
   *
   * Example — in CommentDataStore (comments.commentable_type / comments.commentable_id):
   *
   *   public function parent(): ?DataStoreRow {
   *       return $this->polymorphicParent('commentable');
   *   }
   *
   * @param string $morphName  Base name (column prefix without _type / _id suffix).
   * @return DataStoreRow|null
   * @throws DataStoreException  When the type alias is not registered.
   */
  protected function polymorphicParent(string $morphName): ?DataStoreRow
  {
      $typeAlias = $this->activeRecord["{$morphName}_type"] ?? null;
      $morphId   = $this->activeRecord["{$morphName}_id"]   ?? null;

      if ($typeAlias === null || $morphId === null) {
          return null;
      }

      $targetClass = self::$polymorphicTypeMap[$typeAlias] ?? null;
      if ($targetClass === null) {
          throw new DataStoreException(
              get_class($this) . "::polymorphicParent('{$morphName}'): " .
              "type alias '{$typeAlias}' is not registered. " .
              "Call DataStore::registerPolymorphicTypes() before using polymorphic relations."
          );
      }

      $targetDs = new $targetClass();
      $pk       = array_key_first($targetDs->getPrimaryKey()) ?? 'id';
      return $targetDs->findOne([$pk => $morphId]);
  }

  /**
   * Retrieve all related records of a polymorphic one-to-many relation.
   *
   * Queries $relatedClass WHERE {$morphName}_type = (this class's alias)
   * AND {$morphName}_id = (this record's PK value).
   *
   * Example — in PostDataStore (retrieve all comments on a post):
   *
   *   public function comments(): DataStoreCollection {
   *       return $this->polymorphicChildren(CommentDataStore::class, 'commentable');
   *   }
   *
   * @param string $relatedClass  DataStore class that owns the morphable columns.
   * @param string $morphName     Column prefix (e.g. 'commentable' → commentable_type + commentable_id).
   * @return DataStoreCollection
   * @throws DataStoreException  When this class has no registered type alias.
   */
  protected function polymorphicChildren(string $relatedClass, string $morphName): DataStoreCollection
  {
      $typeAlias = $this->_myPolymorphAlias();
      if ($typeAlias === null) {
          throw new DataStoreException(
              get_class($this) . "::polymorphicChildren(): " .
              "this class has no registered type alias. " .
              "Call DataStore::registerPolymorphicTypes() and include " . static::class . "."
          );
      }

      $pkField   = array_key_first($this->primaryKey) ?? 'id';
      $localValue = $this->activeRecord[$pkField] ?? null;

      if ($localValue === null) {
          return new DataStoreCollection([], $relatedClass);
      }

      $relatedDs = new $relatedClass();
      $conn      = $this->connectionObj;
      $escaped   = is_numeric($localValue)
          ? (string) $localValue
          : "'" . $conn->escapeValue((string) $localValue) . "'";
      $typeEscaped = "'" . $conn->escapeValue($typeAlias) . "'";

      $sql = "SELECT * FROM {$relatedDs->objectName}"
           . " WHERE {$morphName}_type = {$typeEscaped}"
           . " AND {$morphName}_id = {$escaped}";

      $result = $conn->query($sql, true, false);
      return new DataStoreCollection($result ?: [], $relatedClass);
  }

  /**
   * Retrieve the single related record of a polymorphic one-to-one relation.
   *
   * Identical to polymorphicChildren() but returns only the first matching row.
   *
   * @param string $relatedClass
   * @param string $morphName
   * @return DataStoreRow|null
   */
  protected function polymorphicChild(string $relatedClass, string $morphName): ?DataStoreRow
  {
      return $this->polymorphicChildren($relatedClass, $morphName)->first();
  }

  // ── Observers ─────────────────────────────────────────────────────────────

  /**
   * Observer registry.
   * Structure: [ DataStoreSubclass::class => [observerInstance, ...] ]
   *
   * @var array<string, object[]>
   */
  private static array $observers = [];

  /**
   * Register an observer for this DataStore class.
   *
   * The observer's methods are called automatically after lifecycle events.
   * Supported events (method names on the observer): afterFind, afterSave, afterDelete.
   *
   *   class PostObserver {
   *       public function afterSave(mixed $data, mixed $result): void {
   *           Cache::forget('post.' . $data['id']);
   *       }
   *       public function afterDelete(mixed $criteria, mixed $result): void {
   *           SearchIndex::remove($criteria);
   *       }
   *   }
   *
   *   // Register once in bootstrap or a service provider:
   *   PostDataStore::observe(PostObserver::class);
   *   PostDataStore::observe(new PostObserver());   // instance also accepted
   *
   * @param  string|object $observer  Class name or pre-built instance.
   */
  public static function observe(string|object $observer): void
  {
    $instance = is_string($observer) ? new $observer() : $observer;
    static::$observers[static::class][] = $instance;
  }

  /**
   * Remove all registered observers for this DataStore class.
   * Useful in tests to prevent cross-test observer pollution.
   */
  public static function flushObservers(): void
  {
    static::$observers[static::class] = [];
  }

  /**
   * Call the named event method on every registered observer for this class.
   *
   * @internal Called from save(), delete(), and find().
   */
  private function fireObservers(string $event, mixed ...$args): void
  {
    foreach (static::$observers[static::class] ?? [] as $observer) {
      if (method_exists($observer, $event)) {
        $observer->{$event}(...$args);
      }
    }
  }

  // ── Named scopes ──────────────────────────────────────────────────────────

  /**
   * Static proxy for named scopes and query-builder methods.
   *
   * Resolution order:
   *   1. Named scope  — a public method named `scope<Name>()` on the subclass.
   *   2. Builder method — any method on DataStoreQueryBuilder (where, select, orderBy, …).
   *
   * Named scopes:
   *   // Defined on PostDataStore:
   *   public function scopePublished(DataStoreQueryBuilder $q): DataStoreQueryBuilder {
   *       return $q->where('status', 'published');
   *   }
   *
   *   PostDataStore::published()->orderBy('created_at', 'desc')->paginate(20);
   *
   * Builder proxy (no `new` needed):
   *   UserDataStore::where('active', 1)->orderBy('name')->get();
   *   PostDataStore::select(['id','title'])->limit(10)->get();
   *
   * Built-in static methods (findById, firstWhere, all, paginate, create,
   * transaction) are resolved before __callStatic — no shadowing.
   *
   * @throws DataStoreException  When neither a scope nor a builder method matches.
   */
  public static function __callStatic(string $name, array $arguments): mixed
  {
    $instance    = new static();
    $scopeMethod = 'scope' . ucfirst($name);

    // 1. Named scope takes priority
    if (method_exists($instance, $scopeMethod)) {
      $result = $instance->{$scopeMethod}(...$arguments);
      if ($result instanceof DataStoreQueryBuilder) {
        return $result;
      }
      throw new DataStoreException(
        static::class . "::scope" . ucfirst($name) . "() must return a DataStoreQueryBuilder. " .
        "Return \$this->query()->where(...) from your scope method."
      );
    }

    // 2. Proxy to the query builder
    $builder = $instance->query();
    if (method_exists($builder, $name)) {
      return $builder->{$name}(...$arguments);
    }

    throw new DataStoreException(
      static::class . "::{$name}() does not exist. " .
      "Define scope" . ucfirst($name) . "() for a named scope, " .
      "or use a valid query builder method (where, select, orderBy, limit, get, …)."
    );
  }

  // ── Static convenience methods ──────────────────────────────────────────────
  // Use late static binding (new static()) so these work correctly on every
  // subclass. No magic — just readable shorthand for common patterns.

  /**
   * Find a single row by primary key. Returns the row array or null.
   *
   * For a composite primary key pass an associative array:
   *   PostTagDataStore::findById(['post_id' => 1, 'tag_id' => 5])
   *
   * @param  mixed $id  Scalar PK value, or Criteria array for composite keys.
   * @return array|null
   */
  public static function findById(mixed $id): ?DataStoreRow {
    $ds = new static();
    if (!is_array($id)) {
      $pk      = $ds->getPrimaryKey();
      $pkField = !empty($pk) ? array_key_first($pk) : 'id';
      $id      = [$pkField => $id];
    }
    return $ds->findOne($id);
  }

  /**
   * Return the first row matching $conditions, or null if none found.
   *
   * @param  array $conditions  Associative criteria array.
   * @return array|null
   */
  public static function firstWhere(array $conditions = []): ?DataStoreRow {
    return (new static())->findOne($conditions);
  }

  /**
   * Return all rows matching $conditions as a DataStoreCollection.
   *
   * @param  array $conditions  Associative criteria array (empty = every row).
   * @return \Taphra\DataStoreCollection
   */
  public static function all(array $conditions = []): \Taphra\DataStoreCollection {
    return (new static())->find($conditions);
  }

  /**
   * Return a paginated subset of rows as a PaginatedResult.
   *
   * When $page is null the current page is read from $_GET['page'] (defaults
   * to 1), so you can call this directly from an index action without
   * manually extracting the query string.
   *
   * @param  int        $perPage     Rows per page.
   * @param  int|null   $page        1-based page number; null reads $_GET['page'].
   * @param  array      $conditions  Optional WHERE conditions.
   * @return \Taphra\PaginatedResult
   */
  public static function paginate(int $perPage, ?int $page = null, array $conditions = []): \Taphra\PaginatedResult {
    $ds      = new static();
    $perPage = max(1, $perPage);
    $page    = $page !== null ? max(1, $page) : max(1, (int) ($_GET['page'] ?? 1));
    $total   = (int) $ds->findCount($conditions);
    $offset  = ($page - 1) * $perPage;
    $rows    = $ds->find($conditions, $perPage, $offset)->toArray();
    return new \Taphra\PaginatedResult($rows, $total, $perPage, $page);
  }

  /**
   * Insert a new row and return it as a hydrated DataStoreRow.
   *
   * Fires beforeSave / afterSave hooks (including Timestamps) and
   * re-fetches the row from the database so auto-incremented / default
   * columns are reflected in the returned object.
   *
   * The returned DataStoreRow is fully persistable — you can mutate it and
   * call save() or delete() directly on the row:
   *
   *   $user = UserDataStore::create(['name' => 'Alice', 'email' => 'alice@example.com']);
   *   echo $user['id'];       // auto-assigned PK
   *   $user->name = 'Bob';
   *   $user->save();          // UPDATE users SET name='Bob' WHERE id=…
   *
   * @param  array $data  Column → value map.  Respects $fillable / $guarded.
   * @return DataStoreRow  The freshly-inserted row including any DB-generated values.
   * @throws DataStoreException  When the insert fails or no PK can be resolved.
   */
  public static function create(array $data): DataStoreRow
  {
    $ds = new static();
    $ds->resetRecord();
    $ds->fill($data);
    $id = $ds->save();

    if ($id === false) {
      throw new DataStoreException(static::class . '::create() — INSERT failed.');
    }

    // Build PK criteria from the values resolved in insert()
    $criteria = [];
    foreach ($ds->primaryKey as $field => $def) {
      $value = $def['value'] ?? null;
      if ($value !== null && $value !== '') {
        $criteria[$field] = $value;
      } elseif (isset($data[$field])) {
        $criteria[$field] = $data[$field];
      }
    }

    if (!empty($criteria)) {
      $row = $ds->findOne($criteria);
      if ($row !== null) {
        return $row;
      }
    }

    // Fallback: construct from the data we have (e.g. no-PK table or introspection unavailable)
    $merged = $data;
    foreach ($ds->primaryKey as $field => $def) {
      if (isset($def['value']) && $def['value'] !== '') {
        $merged[$field] = $def['value'];
      }
    }
    return new DataStoreRow($merged, $ds->casts, static::class, $ds->primaryKey);
  }

  /**
   * Execute a callable inside a database transaction.
   *
   * Commits on success, rolls back and re-throws on any exception.
   *
   *   UserDataStore::transaction(function () {
   *       $user  = UserDataStore::create(['name' => 'Alice']);
   *       OrderDataStore::create(['user_id' => $user['id'], 'total' => 99]);
   *   });
   *
   * The callable receives no arguments.  Its return value is forwarded to
   * the caller so you can return computed results:
   *
   *   $user = UserDataStore::transaction(fn() => UserDataStore::create(['name' => 'Bob']));
   *
   * @param  callable $fn  The work to do inside the transaction.
   * @return mixed         Whatever $fn returns.
   * @throws \Throwable    Re-throws any exception after rolling back.
   */
  public static function transaction(callable $fn): mixed
  {
    $ds   = new static();
    $conn = $ds->connectionManager->getConnection();

    $conn->beginTransaction();
    try {
      $result = $fn();
      $conn->commit();
      return $result;
    } catch (\Throwable $e) {
      try { $conn->rollback(); } catch (\Exception $re) {}
      throw $e;
    }
  }

}
