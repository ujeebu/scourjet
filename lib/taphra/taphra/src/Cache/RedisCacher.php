<?php
namespace Taphra\Cache;

use Taphra\TaphraException;
use Taphra\Logger;
use Taphra\RedisConnection;

/*

Taphra (https://github.com/taphra/taphra)

*/
class RedisCacher extends AbstractCacher {

  protected $host = null;
  protected $port = null;
  protected $database = null;

  protected $redis = null;
	protected $password;

  /**
   * @param mixed $config  ['servers' => ['main' => ['host' => '127.0.0.1', 'port' => 6379,
   *                       'database' => 0, 'password' => '']]] (app.caching.servers).
   *                       See serverFromConfig().
   */
  public function __construct(mixed $config = '') {
    $server = self::serverFromConfig($config);

    $this->host     = $server['host'];
    $this->port     = $server['port'];
    $this->database = $server['database'];
    $this->password = $server['password'];

    $this->redis =  new RedisConnection($this->host,$this->port,$this->database, '', $this->password);

    //Connect
    if (!$this->redis->conn) {
      Logger::entry("can't connect to Redis server $this->host on port:$this->port",
                    Logger::TYPE_WARNING, 'Cache');
    }
  }

  /**
   * The Redis server to use, from app.caching.servers: one entry (a map or a
   * list), with host (default 127.0.0.1), port (6379), database (0) and
   * password (''). No servers means a local Redis.
   *
   * The cache talks to one server. More than one entry is refused: picking
   * one per request, as this class used to, splits the cache between servers
   * (a value written to one is missed and never deleted on the other). For
   * several machines use Redis Cluster behind one address, or a Sentinel or
   * proxy endpoint, and list that.
   *
   * @return array{host: string, port: int, database: int, password: string}
   * @throws TaphraException  on more than one server or a malformed entry
   */
  public static function serverFromConfig(mixed $config): array {
    $servers = is_array($config) ? ($config['servers'] ?? []) : [];
    if (!is_array($servers)) {
      throw new TaphraException('app.caching.servers must be a list of Redis servers (host, port, database, password).');
    }
    if (isset($servers['host'])) {
      $servers = [$servers]; // a single server written without a name
    }
    if (count($servers) > 1) {
      throw new TaphraException(
        'app.caching.servers lists ' . count($servers) . ' Redis servers; the Redis cache uses one. '
        . 'List one server (a Redis Cluster, Sentinel or proxy address for several machines).'
      );
    }
    $server = $servers === [] ? [] : reset($servers);
    if (!is_array($server)) {
      throw new TaphraException('Each entry of app.caching.servers must have a host (and optionally port, database, password).');
    }
    return [
      'host'     => (string) ($server['host'] ?? '127.0.0.1'),
      'port'     => (int) ($server['port'] ?? 6379),
      'database' => (int) ($server['database'] ?? 0),
      'password' => (string) ($server['password'] ?? ''),
    ];
  }

  /**
   *
   * @param mixed $key
   * @param mixed $value
   * @param mixed $ttl
   * @return boolean
   * @throws Exception
   */
  public function write(mixed $key, mixed $value, mixed $ttl = 0): bool {
    $key = APP_HANDLE . "." . $key;
    $value =  serialize($value);

    $res = $this->redis->updateByKey($key,$value,$ttl);

    if (!$res) {
      throw new TaphraException("Could not set value for '$key' in Redis on host $this->host:{$this->port}");
    }

    return true;
  }


  /**
   *
   * @internal note that with Memcache there's no way to differentiate between the case
   * where a cached value of false is found and when the value is not present
   * @param <type> $key
   * @param <type> $found
   * @return <type>
   */
  public function read(mixed $key, bool &$found): mixed {
    $key = APP_HANDLE . "." . $key;
    $found = (bool) $this->redis->exists($key);
    if ($found) {
      $val = $this->redis->findByKey($key);
      return is_string($val) ? self::unserializeValue($val) : false;
    }
    return false;
  }

  /**
   * Atomic add (see AddIfAbsentInterface): SET with NX, and EX for the
   * expiry, in one command, so of two parallel calls only one stores.
   */
  public function add(string $key, mixed $value, int $ttl = 0): bool {
    $key   = APP_HANDLE . "." . $key;
    $reply = $ttl > 0
      ? $this->redis->set($key, serialize($value), 'EX', $ttl, 'NX')
      : $this->redis->set($key, serialize($value), 'NX');
    return (string) $reply === 'OK';
  }

  /** Lua run by deleteIfEquals(): delete the key only while it holds the value, in one step on the server. */
  private const DELETE_IF_EQUALS = "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) else return 0 end";

  /**
   * Atomic compare-and-delete (see CompareAndDeleteInterface): one Lua
   * script, so no other command runs between the comparison and the delete.
   */
  public function deleteIfEquals(string $key, mixed $value): bool {
    return (int) $this->redis->eval(self::DELETE_IF_EQUALS, 1, APP_HANDLE . "." . $key, serialize($value)) === 1;
  }

  /**
   *
   * @param mixed $key
   * @return boolean
   * @throws Exception
   */
  public function delete(mixed $key): bool {
    $key = APP_HANDLE . "." . $key;
    if ($this->redis->exists($key)) {
      if (!$this->redis->del($key)) {
        throw new \Exception("Could not delete value for '$key' in Redis on host $this->host");
      }
    }
    return true;
  }

  /**
   *
   * @param mixed $name
   * @param mixed $arguments
   * @return mixed
   * @throws Exception
   */
  public function __call(string $name, array $arguments): mixed {
    if (is_callable(array($this->redis,$name))) {
      return call_user_func_array(array($this->redis,$name),$arguments);
    }else {
      throw new TaphraException("No function '$name' is available in the PHP Redis extension (PRedis)");
    }
  }

  /**
   *
   * @param mixed $app
   * @return boolean
   */
  public function clear(mixed $app = ''): bool {
    $keys = $this->redis->keys( ($app ? $app : APP_HANDLE) . ".*" );
    foreach ($keys as $k) {
      if (!$this->redis->del($k)) return false;
    }
    return true;
  }

  /** Atomic: INCR, with the expiry set by the first hit. */
  public function increment(string $key, int $window): array {
    $k = APP_HANDLE . "." . $key . ".n";
    $count = (int) $this->redis->incr($k);
    $ttl = (int) $this->redis->ttl($k);
    if ($count === 1 || $ttl < 0) {
      $this->redis->expire($k, max(1, $window));
      $ttl = max(1, $window);
    }
    return ['count' => $count, 'reset' => time() + $ttl];
  }

  /**
   * The counter as ['count' => n, 'reset' => unix time], or null when the key
   * does not exist. A key without a TTL reports a reset one second from now.
   *
   * @return array{count: int, reset: int}|null
   */
  public function counter(string $key): ?array {
    $k = APP_HANDLE . "." . $key . ".n";
    $count = $this->redis->get($k);
    if ($count === null || $count === false) {
      return null;
    }
    $ttl = (int) $this->redis->ttl($k);
    return ['count' => (int) $count, 'reset' => time() + max(1, $ttl)];
  }

  /** Delete the counter key written by increment(). */
  public function forgetCounter(string $key): void {
    $this->redis->del(APP_HANDLE . "." . $key . ".n");
  }
}
