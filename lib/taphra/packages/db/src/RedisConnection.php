<?php
namespace Taphra;

use Taphra\DbObject;
use Taphra\Db\DbException;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * All method are mapped to PRedis Client instance
 * @method int    del(array $keys)
 * @method string dump($key)
 * @method int    exists($key)
 * @method int    expire($key, $seconds)
 * @method int    expireat($key, $timestamp)
 * @method array  keys($pattern)
 * @method int    move($key, $db)
 * @method mixed  object($subcommand, $key)
 * @method int    persist($key)
 * @method int    pexpire($key, $milliseconds)
 * @method int    pexpireat($key, $timestamp)
 * @method int    pttl($key)
 * @method string randomkey()
 * @method mixed  rename($key, $target)
 * @method int    renamenx($key, $target)
 * @method array  scan($cursor, array $options = null)
 * @method array  sort($key, array $options = null)
 * @method int    ttl($key)
 * @method mixed  type($key)
 * @method int    append($key, $value)
 * @method int    bitcount($key, $start = null, $end = null)
 * @method int    bitop($operation, $destkey, $key)
 * @method array  bitfield($key)
 * @method int    decr($key)
 * @method int    decrby($key, $decrement)
 * @method string get($key)
 * @method int    getbit($key, $offset)
 * @method string getrange($key, $start, $end)
 * @method string getset($key, $value)
 * @method int    incr($key)
 * @method int    incrby($key, $increment)
 * @method string incrbyfloat($key, $increment)
 * @method array  mget(array $keys)
 * @method mixed  mset(array $dictionary)
 * @method int    msetnx(array $dictionary)
 * @method mixed  psetex($key, $milliseconds, $value)
 * @method mixed  set($key, $value, $expireResolution = null, $expireTTL = null, $flag = null)
 * @method int    setbit($key, $offset, $value)
 * @method int    setex($key, $seconds, $value)
 * @method int    setnx($key, $value)
 * @method int    setrange($key, $offset, $value)
 * @method int    strlen($key)
 * @method int    hdel($key, array $fields)
 * @method int    hexists($key, $field)
 * @method string hget($key, $field)
 * @method array  hgetall($key)
 * @method int    hincrby($key, $field, $increment)
 * @method string hincrbyfloat($key, $field, $increment)
 * @method array  hkeys($key)
 * @method int    hlen($key)
 * @method array  hmget($key, array $fields)
 * @method mixed  hmset($key, array $dictionary)
 * @method array  hscan($key, $cursor, array $options = null)
 * @method int    hset($key, $field, $value)
 * @method int    hsetnx($key, $field, $value)
 * @method array  hvals($key)
 * @method int    hstrlen($key, $field)
 * @method array  blpop(array $keys, $timeout)
 * @method array  brpop(array $keys, $timeout)
 * @method array  brpoplpush($source, $destination, $timeout)
 * @method string lindex($key, $index)
 * @method int    linsert($key, $whence, $pivot, $value)
 * @method int    llen($key)
 * @method string lpop($key)
 * @method int    lpush($key, array $values)
 * @method int    lpushx($key, $value)
 * @method array  lrange($key, $start, $stop)
 * @method int    lrem($key, $count, $value)
 * @method mixed  lset($key, $index, $value)
 * @method mixed  ltrim($key, $start, $stop)
 * @method string rpop($key)
 * @method string rpoplpush($source, $destination)
 * @method int    rpush($key, array $values)
 * @method int    rpushx($key, $value)
 * @method int    sadd($key, array $members)
 * @method int    scard($key)
 * @method array  sdiff(array $keys)
 * @method int    sdiffstore($destination, array $keys)
 * @method array  sinter(array $keys)
 * @method int    sinterstore($destination, array $keys)
 * @method int    sismember($key, $member)
 * @method array  smembers($key)
 * @method int    smove($source, $destination, $member)
 * @method string spop($key, $count = null)
 * @method string srandmember($key, $count = null)
 * @method int    srem($key, $member)
 * @method array  sscan($key, $cursor, array $options = null)
 * @method array  sunion(array $keys)
 * @method int    sunionstore($destination, array $keys)
 * @method int    zadd($key, array $membersAndScoresDictionary)
 * @method int    zcard($key)
 * @method string zcount($key, $min, $max)
 * @method string zincrby($key, $increment, $member)
 * @method int    zinterstore($destination, array $keys, array $options = null)
 * @method array  zrange($key, $start, $stop, array $options = null)
 * @method array  zrangebyscore($key, $min, $max, array $options = null)
 * @method int    zrank($key, $member)
 * @method int    zrem($key, $member)
 * @method int    zremrangebyrank($key, $start, $stop)
 * @method int    zremrangebyscore($key, $min, $max)
 * @method array  zrevrange($key, $start, $stop, array $options = null)
 * @method array  zrevrangebyscore($key, $max, $min, array $options = null)
 * @method int    zrevrank($key, $member)
 * @method int    zunionstore($destination, array $keys, array $options = null)
 * @method string zscore($key, $member)
 * @method array  zscan($key, $cursor, array $options = null)
 * @method array  zrangebylex($key, $start, $stop, array $options = null)
 * @method array  zrevrangebylex($key, $start, $stop, array $options = null)
 * @method int    zremrangebylex($key, $min, $max)
 * @method int    zlexcount($key, $min, $max)
 * @method int    pfadd($key, array $elements)
 * @method mixed  pfmerge($destinationKey, array $sourceKeys)
 * @method int    pfcount(array $keys)
 * @method mixed  pubsub($subcommand, $argument)
 * @method int    publish($channel, $message)
 * @method mixed  discard()
 * @method array  exec()
 * @method mixed  multi()
 * @method mixed  unwatch()
 * @method mixed  watch($key)
 * @method mixed  eval($script, $numkeys, $keyOrArg1 = null, $keyOrArgN = null)
 * @method mixed  evalsha($script, $numkeys, $keyOrArg1 = null, $keyOrArgN = null)
 * @method mixed  script($subcommand, $argument = null)
 * @method mixed  auth($password)
 * @method string echo($message)
 * @method mixed  ping($message = null)
 * @method mixed  select($database)
 * @method mixed  bgrewriteaof()
 * @method mixed  bgsave()
 * @method mixed  client($subcommand, $argument = null)
 * @method mixed  config($subcommand, $argument = null)
 * @method int    dbsize()
 * @method mixed  flushall()
 * @method mixed  flushdb()
 * @method array  info($section = null)
 * @method int    lastsave()
 * @method mixed  save()
 * @method mixed  slaveof($host, $port)
 * @method mixed  slowlog($subcommand, $argument = null)
 * @method array  time()
 * @method array  command()
 * @method int    geoadd($key, $longitude, $latitude, $member)
 * @method array  geohash($key, array $members)
 * @method array  geopos($key, array $members)
 * @method string geodist($key, $member1, $member2, $unit = null)
 * @method array  georadius($key, $longitude, $latitude, $radius, $unit, array $options = null)
 * @method array  georadiusbymember($key, $member, $radius, $unit, array $options = null)
 *
 *
 * Class RedisConnection
 */
class RedisConnection extends DbObject implements KeyValConnectionInterface, KeyStructInterface, RecordStructInterface {

    /**
     * @var \Predis\Client
     */
    var $conn = false;

    const DEFAULT_PORT = 6379;

    /** Seconds a lock key taken by getLock() lives before Redis deletes it (100 days). */
    const LOCK_TTL = 8640000;

    /**
     * Prefix used to separate namespaces in key names.
     * Override via setNamespaceSeparator().
     * @var string
     */
    protected $namespaceSep = ':';

    /**
     * @param string $sep
     * @return $this
     */
    public function setNamespaceSeparator($sep)
    {
        $this->namespaceSep = $sep;
        return $this;
    }

    /**
     *
     * @param mixed $host
     * @param mixed $port
     * @param mixed $database
     * @param mixed $username
     * @param mixed $password
     * @throws DbException
     */
    function __construct($host = false, $port = false,$database='',$charset='utf8',$username = '', $password = '',$persistent=true,$extraParams=[]) {
        if (!class_exists("Predis\\Client")) {
            throw new DbException("Predis is not present.");
        }
        $this->connect($host, $port, $database, $charset, $username, $password, $persistent, $extraParams);
    }

    /**
     *
     * @param mixed $host
     * @param mixed $port
     * @param mixed $database
     * @param mixed $username
     * @param mixed $password
     */
    function connect($host,$port = false,$database='',$charset='utf8',$username="",$password="",$persistent=true,$extraParams=[]) {
        $port = $port ? $port : self::DEFAULT_PORT;

        $params = [
            'host' => $host,
            'port' =>  $port,
            'password' => $password,
            'database' => $database ? $database : 0
        ];

        $options = [];

        //any extra options?
        if (!empty($extraParams)) {
            foreach($extraParams as $k=>$v) {
                if (stripos($k,"option.")===0) {
                    $options[substr($k,7)] = $v;
                } elseif(stripos($k,"param.")===0) {
                    $params[substr($k,6)] = $v;
                }
            }
        }

        $this->conn = new \Predis\Client($params,$options);
    }

    /**
     *
     * @param mixed $database
     */
    function selectDB($database) {
        $this->conn->select($database);
    }

    /**
     *
     * @param mixed $database
     */
    function createDB($database) {
        throw new DbException("createDB functionality unavailable in Redis");
    }

    /**
     *
     * @param mixed $database
     */
    function dropDB($database=false) {
        throw new DbException("dropDB functionality unavailable in Redis");
    }

    /** Redis key of one record: "<object><separator><id>", e.g. "users:5". */
    protected function _recordKey($object, $id)
    {
        return $object . $this->namespaceSep . $id;
    }

    /** Redis key of the counter that hands out record ids, e.g. "users:_seq". */
    protected function _seqKey($object)
    {
        return $object . $this->namespaceSep . '_seq';
    }

    /**
     * Insert a record as a Redis hash.
     * If $data has no 'id' field, one is auto-assigned via INCR on the sequence key.
     *
     * @param array  $data
     * @param string $object  Collection name / namespace
     * @param array  $options  Supported: ['ttl' => seconds]
     * @return array  The inserted data including the assigned 'id'
     */
    public function insert($data, $object, $options = [])
    {
        if (!isset($data['id']) || $data['id'] === '') {
            $data['id'] = (int)$this->conn->incr($this->_seqKey($object));
        }
        $key = $this->_recordKey($object, $data['id']);
        // Serialize non-scalar values to JSON
        $hash = [];
        foreach ($data as $f => $v) {
            $hash[$f] = is_array($v) || is_object($v) ? json_encode($v) : (string)$v;
        }
        $this->conn->hmset($key, $hash);
        if (!empty($options['ttl'])) {
            $this->conn->expire($key, (int)$options['ttl']);
        }
        return $data;
    }

    /**
     * Update matching records.
     * Note: this scans ALL keys in the namespace — O(N). Prefer updateByKey() for known IDs.
     *
     * @param array               $data
     * @param Criteria|array      $conditions
     * @param string              $object
     * @param array               $links
     * @return int  Number of records updated
     */
    public function update($data, $conditions, $object, $links = [])
    {
        $records = $this->find($conditions, $object);
        $count = 0;
        foreach ($records as $record) {
            $key = $this->_recordKey($object, $record['id']);
            $patch = [];
            foreach ($data as $f => $v) {
                $patch[$f] = is_array($v) || is_object($v) ? json_encode($v) : (string)$v;
            }
            $this->conn->hmset($key, $patch);
            $count++;
        }
        return $count;
    }

    /**
     * Delete matching records.
     *
     * @param Criteria|array $conditions
     * @param string         $object
     * @return int  Number of records deleted
     */
    public function delete($conditions, $object)
    {
        $records = $this->find($conditions, $object);
        $keys = [];
        foreach ($records as $record) {
            $keys[] = $this->_recordKey($object, $record['id']);
        }
        if (!empty($keys)) {
            return (int)$this->conn->del($keys);
        }
        return 0;
    }

    /**
     * Find records matching conditions.
     *
     * IMPORTANT: This performs a full SCAN of all keys in the namespace and
     * filters in PHP. For large datasets use a SQL/document DB instead.
     *
     * @param Criteria|array|null $conditions
     * @param string              $object
     * @param array               $links      (ignored — Redis has no joins)
     * @param int                 $limit
     * @param int                 $offset
     * @param string|false        $orderField
     * @param string|false        $order      'ASC' or 'DESC'
     * @return array
     */
    public function find($conditions, $object, $links = [], $limit = 0, $offset = 0, $orderField = false, $order = false)
    {
        $pattern = $object . $this->namespaceSep . '*';
        $seqKey  = $this->_seqKey($object);

        // SCAN all keys matching the pattern
        $cursor  = null;
        $allKeys = [];
        do {
            $result  = $this->conn->scan($cursor, ['MATCH' => $pattern, 'COUNT' => 100]);
            $cursor  = $result[0];
            $allKeys = array_merge($allKeys, $result[1]);
        } while ($cursor !== '0' && $cursor !== 0);

        // Remove the sequence key from results
        $allKeys = array_filter($allKeys, function ($k) use ($seqKey) {
            return $k !== $seqKey;
        });

        // Fetch and filter records
        $records = [];
        foreach ($allKeys as $key) {
            $hash = $this->conn->hgetall($key);
            if (empty($hash)) continue;
            // Decode JSON values back to arrays
            foreach ($hash as $f => $v) {
                $decoded = json_decode($v, true);
                if ($decoded !== null && $v !== 'null') {
                    $hash[$f] = $decoded;
                }
            }
            if ($this->_matchesCriteria($hash, $conditions)) {
                $records[] = $hash;
            }
        }

        // Sort
        if ($orderField && !empty($records)) {
            $dir = (strtoupper((string)$order) === 'DESC') ? -1 : 1;
            usort($records, function ($a, $b) use ($orderField, $dir) {
                $av = $a[$orderField] ?? '';
                $bv = $b[$orderField] ?? '';
                return $dir * strnatcmp((string)$av, (string)$bv);
            });
        }

        // Offset + limit
        if ($offset || $limit) {
            $records = array_slice($records, (int)$offset, $limit > 0 ? $limit : null);
        }

        return array_values($records);
    }

    /**
     * Count records matching conditions.
     *
     * @param Criteria|array|null $conditions
     * @param string              $object
     * @param array               $links
     * @return int
     */
    public function findCount($conditions, $object, $links = [])
    {
        return count($this->find($conditions, $object, $links));
    }

    /**
     * Retrieve a single record by its id field.
     * Overrides KeyStructInterface::findByKey() — returns hash array for record keys,
     * falls back to GET for non-hash keys.
     *
     * @param string $key  Either a full Redis key or "{object}:{id}"
     * @return array|string|null
     */
    public function findByKey($key)
    {
        $type = $this->conn->type($key);
        if ($type === 'hash') {
            $hash = $this->conn->hgetall($key);
            foreach ($hash as $f => $v) {
                $decoded = json_decode($v, true);
                if ($decoded !== null && $v !== 'null') {
                    $hash[$f] = $decoded;
                }
            }
            return $hash ?: null;
        }
        return $this->conn->get($key);
    }

    /**
     * Update (or create) a record by explicit key.
     * Accepts either a scalar value (stored as string) or an array (stored as hash).
     *
     * @param mixed $key
     * @param mixed $data
     * @param int   $ttl
     * @return bool
     */
    public function updateByKey($key, $data, $ttl = 0)
    {
        if (is_array($data)) {
            $hash = [];
            foreach ($data as $f => $v) {
                $hash[$f] = is_array($v) || is_object($v) ? json_encode($v) : (string)$v;
            }
            $this->conn->hmset($key, $hash);
            if ($ttl) {
                if (!$this->conn->expire($key, $ttl)) {
                    $this->conn->del($key);
                    throw new DbException("Could not set TTL on '$key'");
                }
            }
            return true;
        }
        // Scalar fallback
        if ($this->conn->set($key, $data)) {
            if ($ttl) {
                if (!$this->conn->expire($key, $ttl)) {
                    $this->conn->del($key);
                    throw new DbException("Could not set TTL on '$key'");
                }
            }
            return true;
        }
        return false;
    }

    /**
     *
     * @param mixed $key
     * @return mixed
     */
    public function deleteByKey($key) {
        return $this->conn->del($key);
    }

    /**
     * Take a named lock: the key $lockName, created with SET NX EX so that the
     * key and its expiry are set in one atomic command. Redis deletes it after
     * LOCK_TTL seconds (100 days), so a holder that crashed does not block the
     * name for ever.
     *
     * @param string    $lockName
     * @param int|float $waitInSeconds  How long to keep trying while the lock is held (0: try once).
     * @return boolean  true when this call took the lock.
     */
    public function getLock($lockName, $waitInSeconds=0) {
        $wait = min(ceil($waitInSeconds), self::LOCK_TTL);
        $end  = time() + $wait;
        do {
            // try to acquire lock: Predis returns the "OK" status, or null when the key exists.
            if ((string) $this->conn->set($lockName, date("Y-m-d H:i:s"), 'EX', self::LOCK_TTL, 'NX') === 'OK') {
                return true;
            }

            // only if wait time is given
            if ($waitInSeconds) {
                usleep(1000); // sleep 1ms
            }

        } while (time() < $end);

        return false;
    }

    /**
     *
     * @param string $lockName
     * @return int
     */
    public function releaseLock($lockName) {
        return $this->conn->del(array($lockName));
    }

    /**
     * RecordStructInterface requires link().
     * Redis has no cross-namespace relationship support.
     *
     * @param RecordStructInterface $rec
     * @param array                 $relationship
     * @throws DbException
     */
    public function link(RecordStructInterface $rec, $relationship = [])
    {
        throw new DbException("Cross-namespace links are not supported by RedisConnection.");
    }

    /**
     * In-memory criteria matching for a single record array.
     *
     * @param array               $record
     * @param Criteria|array|null $conditions
     * @return bool
     */
    protected function _matchesCriteria(array $record, $conditions)
    {
        if (!$conditions) return true;

        if (is_array($conditions)) {
            foreach ($conditions as $field => $value) {
                if (!isset($record[$field]) || $record[$field] != $value) {
                    return false;
                }
            }
            return true;
        }

        if ($conditions instanceof Criteria) {
            return $this->_matchCriteriaObject($record, $conditions);
        }

        return true;
    }

    /**
     * @param array    $record
     * @param Criteria $criteria
     * @return bool
     */
    protected function _matchCriteriaObject(array $record, Criteria $criteria)
    {
        if (empty($criteria->field)) return true;

        $connector = ($criteria->connector === Criteria::CONNECTOR_OR) ? 'OR' : 'AND';
        $result = ($connector === 'AND') ? true : false;

        foreach ($criteria->field as $i => $field) {
            if ($field instanceof CriteriaGroup) {
                $groupResult = $this->_matchCriteriaObject($record, $field->criteria);
            } elseif ($field instanceof Criteria) {
                $groupResult = $this->_matchCriteriaObject($record, $field);
            } else {
                $groupResult = $this->_matchCondition($record, $field, $criteria->operator[$i], $criteria->value[$i]);
            }

            if ($connector === 'AND') {
                $result = $result && $groupResult;
                if (!$result) return false; // short-circuit
            } else {
                $result = $result || $groupResult;
                if ($result) return true; // short-circuit
            }
        }

        return $result;
    }

    /**
     * @param array  $record
     * @param string $field
     * @param string $operator
     * @param mixed  $value
     * @return bool
     */
    protected function _matchCondition(array $record, $field, $operator, $value)
    {
        $actual = $record[$field] ?? null;
        $op = strtoupper(trim((string)$operator));

        switch ($op) {
            case '=':
            case '==':  return $actual == $value;
            case '!=':  return $actual != $value;
            case '>':   return $actual > $value;
            case '>=':  return $actual >= $value;
            case '<':   return $actual < $value;
            case '<=':  return $actual <= $value;
            case 'LIKE':
                $pattern = '/^' . str_replace(['%', '_'], ['.*', '.'], preg_quote($value, '/')) . '$/i';
                return (bool)preg_match($pattern, (string)$actual);
            case 'IN':
                $list = is_array($value) ? $value : explode(',', (string)$value);
                return in_array($actual, $list);
            case 'NOT IN':
                $list = is_array($value) ? $value : explode(',', (string)$value);
                return !in_array($actual, $list);
            case 'IS NULL':   return $actual === null || $actual === '';
            case 'IS NOT NULL': return $actual !== null && $actual !== '';
            case 'BETWEEN':
                $range = is_array($value) ? $value : explode(',', (string)$value, 2);
                return isset($range[0], $range[1]) && $actual >= $range[0] && $actual <= $range[1];
            default: return $actual == $value;
        }
    }

    /**
     *
     * @param mixed $name
     * @param mixed $arguments
     * @return mixed
     * @throws DbException
     */
    public function __call($name, $arguments) {
        if (is_callable(array($this->conn,$name))) {
            return call_user_func_array(array($this->conn,$name),$arguments);
        } else {
            throw new DbException("No method named '$name' is available in the Predis library");
        }
    }

    /**
     *
     */
    function getRawConnection() {
        return $this->conn;
    }

}
