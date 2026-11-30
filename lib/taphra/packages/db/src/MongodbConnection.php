<?php
namespace Taphra;

use Taphra\DbObject;
use Taphra\Db\DbException;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * MongoDB connection using the official mongodb/mongodb library.
 *
 * Requires: composer require mongodb/mongodb
 *
 * Records are stored as BSON documents. The _id field is MongoDB's ObjectId
 * unless you provide your own 'id' or '_id' in the data array.
 *
 * Implements RecordStructInterface so it plugs into the same abstraction
 * layer as SqlDatabaseConnection and DocDatabaseConnection.
 */
class MongodbConnection extends DbObject implements DocConnectionInterface, RecordStructInterface
{
    /** @var \MongoDB\Client|false */
    protected $conn = false;

    /** @var \MongoDB\Database|false */
    protected $db = false;

    /** @var string */
    protected $dbName = '';

    /** @var array|null  Cached last find params for findCount deduplication */
    protected $lastFind = null;

    /** @var int|null */
    protected $lastFindCount = null;

    const DEFAULT_PORT = 27017;

    /**
     * @param string $host
     * @param int    $port
     * @param string $name      Database name
     * @param string $charset   (ignored — MongoDB is UTF-8 natively)
     * @param string $username
     * @param string $password
     * @param bool   $persistent (ignored — driver manages pooling)
     * @param array  $extraParams  Supports 'option.*' keys for driver options
     * @throws DbException
     */
    public function __construct($host = false, $port = false, $name = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = [])
    {
        if (!class_exists('MongoDB\Client')) {
            throw new DbException("MongoDB: mongodb/mongodb library is not installed. Run: composer require mongodb/mongodb");
        }
        $this->connect($host, $port ? $port : self::DEFAULT_PORT, $name, $charset, $username, $password, $persistent, $extraParams);
    }

    /**
     * @param string $host
     * @param int    $port
     * @param string $name
     * @param string $charset
     * @param string $username
     * @param string $password
     * @param bool   $persistent
     * @param array  $extraParams
     */
    public function connect($host, $port = false, $name = '', $charset = 'utf8', $username = '', $password = '', $persistent = true, $extraParams = [])
    {
        $port = $port ? $port : self::DEFAULT_PORT;

        $uriParams  = [];
        $driverOpts = [];

        if (!empty($extraParams)) {
            foreach ($extraParams as $k => $v) {
                if (stripos($k, 'param.') === 0) {
                    $uriParams[substr($k, 6)] = $v;
                } elseif (stripos($k, 'option.') === 0) {
                    $driverOpts[substr($k, 7)] = $v;
                }
            }
        }

        if ($username) {
            $dsn = "mongodb://" . rawurlencode($username) . ":" . rawurlencode($password) . "@{$host}:{$port}";
        } else {
            $dsn = "mongodb://{$host}:{$port}";
        }

        if (!empty($uriParams)) {
            $dsn .= '/?' . http_build_query($uriParams);
        }

        $this->conn   = new \MongoDB\Client($dsn, [], $driverOpts);
        $this->dbName = $name;
        if ($name) {
            $this->db = $this->conn->selectDatabase($name);
        }
    }

    /**
     * Switch the active database.
     * @param string $database
     * @return \MongoDB\Database
     */
    public function selectDB($database)
    {
        $this->dbName = $database;
        $this->db = $this->conn->selectDatabase($database);
        return $this->db;
    }

    /**
     * Ensure a database "exists" by creating an admin collection and dropping it.
     * MongoDB creates databases lazily on first write.
     * @param string $database
     */
    public function createDB($database)
    {
        $db = $this->conn->selectDatabase($database);
        // Force creation
        $db->createCollection('_taphra_init');
        $db->dropCollection('_taphra_init');
        return $db;
    }

    /**
     * Drop a database.
     * @param string|false $database  null = current database
     */
    public function dropDB($database = false)
    {
        if ($database) {
            return $this->conn->selectDatabase($database)->drop();
        }
        return $this->db->drop();
    }

    /**
     * Find documents in a collection.
     *
     * @param Criteria|array|null $conditions
     * @param string              $object     Collection name
     * @param array               $links      (not yet supported — throws if non-empty)
     * @param int                 $limit
     * @param int                 $offset
     * @param string|false        $orderField
     * @param string|false        $order      'ASC' or 'DESC'
     * @return array  Array of associative arrays (BSON documents decoded)
     * @throws DbException
     */
    public function find($conditions, $object, $links = [], $limit = 0, $offset = 0, $orderField = false, $order = false)
    {
        $this->_assertConnected();
        $filter  = $this->parseConditions($conditions);
        $this->lastFind = serialize(['conditions' => $conditions, 'object' => $object, 'links' => $links]);
        $options = [];

        if ($limit)      $options['limit'] = (int)$limit;
        if ($offset)     $options['skip']  = (int)$offset;
        if ($orderField) {
            $dir = (strtoupper((string)$order) === 'DESC') ? -1 : 1;
            $options['sort'] = [$orderField => $dir];
        }

        $collection = $this->db->selectCollection($object);
        $cursor     = $collection->find($filter, $options);

        $results = [];
        foreach ($cursor as $doc) {
            $results[] = $this->_docToArray($doc);
        }

        $this->lastFindCount = count($results);
        return $results;
    }

    /**
     * Count documents matching conditions.
     *
     * @param Criteria|array|null $conditions
     * @param string              $object
     * @param array               $links
     * @return int
     */
    public function findCount($conditions, $object, $links = [])
    {
        $params = serialize(['conditions' => $conditions, 'object' => $object, 'links' => $links]);
        if ($params === $this->lastFind && $this->lastFindCount !== null) {
            return $this->lastFindCount;
        }
        $this->_assertConnected();
        $filter     = $this->parseConditions($conditions);
        $collection = $this->db->selectCollection($object);
        return (int)$collection->countDocuments($filter);
    }

    /**
     * Insert one or many documents.
     *
     * @param array|array[] $data     Associative array (single doc) or indexed array of docs
     * @param string        $object   Collection name
     * @param array         $options
     * @return \MongoDB\InsertOneResult|\MongoDB\InsertManyResult
     */
    public function insert($data, $object, $options = [])
    {
        $this->_assertConnected();
        $collection = $this->db->selectCollection($object);
        // Multi-insert: indexed array of arrays
        if (isset($data[0]) && is_array($data[0])) {
            return $collection->insertMany($data, $options);
        }
        return $collection->insertOne($data, $options);
    }

    /**
     * Alias for insert() — kept for API compatibility.
     *
     * @param array  $data
     * @param string $object
     * @param array  $options
     * @return mixed
     */
    public function save($data, $object, $options = [])
    {
        return $this->insert($data, $object, $options);
    }

    /**
     * Update documents matching conditions using $set.
     *
     * Empty conditions are refused: this never updates every document.
     *
     * @param array               $data
     * @param Criteria|array|null $conditions
     * @param string              $object
     * @param array               $links
     * @return \MongoDB\UpdateResult
     * @throws DbException  On empty conditions, or ones parseConditions() cannot translate.
     */
    public function update($data, $conditions, $object, $links = [])
    {
        $this->_assertConnected();
        $filter     = $this->writeFilter($conditions, 'update', $object);
        $collection = $this->db->selectCollection($object);
        return $collection->updateMany($filter, ['$set' => $data]);
    }

    /**
     * Delete documents matching conditions.
     *
     * Empty conditions are refused: this never deletes every document.
     *
     * @param Criteria|array|null $conditions
     * @param string              $object
     * @return \MongoDB\DeleteResult
     * @throws DbException  On empty conditions, or ones parseConditions() cannot translate.
     */
    public function delete($conditions, $object)
    {
        $this->_assertConnected();
        $filter     = $this->writeFilter($conditions, 'delete', $object);
        $collection = $this->db->selectCollection($object);
        return $collection->deleteMany($filter);
    }

    /**
     * The filter for an update or delete: parseConditions(), refusing a
     * filter that would match every document.
     *
     * @throws DbException
     */
    protected function writeFilter($conditions, string $operation, $object): array
    {
        $filter = $this->parseConditions($conditions);
        if ($filter === []) {
            throw new DbException(
                'Refusing to ' . $operation . ' every document',
                "MongoDB: refusing to $operation every document of '$object': give a condition"
                . " (use getRawDatabase() to act on a whole collection)"
            );
        }
        return $filter;
    }

    /**
     * Translate a Criteria object or associative array into a MongoDB filter array.
     *
     * Empty conditions give [] (every document). A field => value array is
     * used as the filter as it is; integer-keyed entries must be Criteria
     * objects, which are added with $and. Anything that cannot be translated
     * (a SQL string, a raw SQL expression, an operator MongoDB has no match
     * for) throws, so it can never turn into an empty or wrong filter.
     *
     * @param Criteria|array|null $conditions
     * @return array
     * @throws DbException
     */
    public function parseConditions($conditions)
    {
        if (!$conditions) return [];

        if (is_array($conditions)) {
            $filter = [];
            $and    = [];
            foreach ($conditions as $field => $value) {
                if (is_int($field)) {
                    if (!$value instanceof Criteria) {
                        throw self::untranslatable('an array entry without a field name: ' . get_debug_type($value));
                    }
                    $sub = $this->_criteriaToMongoFilter($value);
                    if ($sub !== []) {
                        $and[] = $sub;
                    }
                } else {
                    // Simple field => value map
                    $filter[$field] = $value;
                }
            }
            if ($and === []) {
                return $filter;
            }
            if ($filter !== []) {
                array_unshift($and, $filter);
            }
            return count($and) === 1 ? $and[0] : ['$and' => $and];
        }

        if ($conditions instanceof Criteria) {
            return $this->_criteriaToMongoFilter($conditions);
        }

        throw self::untranslatable(is_string($conditions) ? "the SQL string condition '$conditions'" : get_debug_type($conditions));
    }

    /** The error for a condition that has no MongoDB filter. */
    private static function untranslatable(string $what): DbException
    {
        return new DbException(
            'Invalid MongoDB condition',
            "MongoDB conditions must be a Criteria or a field => value array; cannot translate $what"
        );
    }

    /**
     * @param Criteria $criteria
     * @return array
     */
    protected function _criteriaToMongoFilter(Criteria $criteria)
    {
        if (empty($criteria->field)) return [];

        $isOr  = ($criteria->connector === Criteria::CONNECTOR_OR);
        $parts = [];

        foreach ($criteria->field as $i => $field) {
            if ($field instanceof CriteriaGroup) {
                $inner = $this->_criteriaToMongoFilter($field->criteria);
                if (!empty($inner)) {
                    $conn    = ($field->outerConnector === 'OR') ? '$or' : '$and';
                    $parts[] = [$conn => [$inner]];
                }
            } elseif ($field instanceof Criteria) {
                $nested = $this->_criteriaToMongoFilter($field);
                if (!empty($nested)) {
                    $parts[] = $nested;
                }
            } else {
                $part = $this->_conditionToMongo($field, $criteria->operator[$i], $criteria->value[$i]);
                if ($part !== null) {
                    $parts[] = $part;
                }
            }
        }

        if (empty($parts)) return [];

        if (count($parts) === 1 && !$isOr) {
            return $parts[0];
        }

        return $isOr ? ['$or' => $parts] : ['$and' => $parts];
    }

    /**
     * Convert a single condition to a MongoDB filter expression.
     *
     * @param string $field
     * @param string $operator
     * @param mixed  $value
     * @return array|null
     * @throws DbException  For a raw SQL expression (empty operator), a SQL
     *                      value, or an operator MongoDB has no match for.
     */
    protected function _conditionToMongo($field, $operator, $value)
    {
        $op = strtoupper(trim(preg_replace('/\s+/', ' ', (string)$operator)));

        if (!is_string($field) || $field === '') {
            throw self::untranslatable('a condition on ' . get_debug_type($field));
        }
        if ($op === '') {
            throw self::untranslatable("the raw SQL expression '$field'");
        }
        if ($value instanceof SqlRawExpr || $value instanceof SqlQuery) {
            throw self::untranslatable("a SQL value for '$field'");
        }

        switch ($op) {
            case '=':
            case '==':
                return [$field => $value];
            case '!=':
            case '<>':
                return [$field => ['$ne' => $value]];
            case '>':
                return [$field => ['$gt' => $value]];
            case '>=':
                return [$field => ['$gte' => $value]];
            case '<':
                return [$field => ['$lt' => $value]];
            case '<=':
                return [$field => ['$lte' => $value]];
            case 'LIKE':
                // Convert SQL LIKE to regex: % -> .*, _ -> .
                $pattern = preg_quote($value, '/');
                $pattern = str_replace(['%', '_'], ['.*', '.'], $pattern);
                return [$field => ['$regex' => $pattern, '$options' => 'i']];
            case 'IN':
                $list = is_array($value) ? $value : explode(',', (string)$value);
                return [$field => ['$in' => $list]];
            case 'NOT IN':
                $list = is_array($value) ? $value : explode(',', (string)$value);
                return [$field => ['$nin' => $list]];
            case 'IS NULL':
                return [$field => null];
            case 'IS NOT NULL':
                return [$field => ['$ne' => null]];
            case 'BETWEEN':
                $range = is_array($value) ? array_values($value) : explode(',', (string)$value, 2);
                if (isset($range[0], $range[1])) {
                    return [$field => ['$gte' => $range[0], '$lte' => $range[1]]];
                }
                throw self::untranslatable("BETWEEN on '$field' without two bounds");
            default:
                throw self::untranslatable("the operator '$operator' on '$field'");
        }
    }

    /**
     * Convert a BSON document to a plain PHP array.
     *
     * @param \MongoDB\Model\BSONDocument|\ArrayObject|array $doc
     * @return array
     */
    protected function _docToArray($doc)
    {
        if ($doc instanceof \MongoDB\Model\BSONDocument || $doc instanceof \ArrayObject) {
            $arr = (array)$doc;
        } else {
            $arr = (array)$doc;
        }

        // Convert _id ObjectId to string
        if (isset($arr['_id'])) {
            if ($arr['_id'] instanceof \MongoDB\BSON\ObjectId) {
                $arr['_id'] = (string)$arr['_id'];
            }
        }

        // Recursively convert nested BSON types
        foreach ($arr as $k => $v) {
            if ($v instanceof \MongoDB\Model\BSONDocument || $v instanceof \MongoDB\Model\BSONArray) {
                $arr[$k] = $this->_docToArray($v);
            }
        }

        return $arr;
    }

    /**
     * Proxy unknown method calls to the active MongoDB Database object.
     * @param string $name
     * @param array  $arguments
     * @return mixed
     * @throws DbException
     */
    public function __call($name, $arguments)
    {
        if ($this->db && is_callable([$this->db, $name])) {
            return call_user_func_array([$this->db, $name], $arguments);
        }
        throw new DbException("No method '$name' available on the MongoDB database object");
    }

    /**
     * @return \MongoDB\Client|false
     */
    public function getRawConnection()
    {
        return $this->conn;
    }

    /**
     * @return \MongoDB\Database|false
     */
    public function getRawDatabase()
    {
        return $this->db;
    }

    /**
     * Cross-collection relationships via $lookup aggregation pipeline are not
     * yet supported by this adapter. Use getRawDatabase() and build an
     * aggregation pipeline directly if you need $lookup.
     *
     * @param RecordStructInterface $rec
     * @param array                 $relationship
     * @throws DbException
     */
    public function link(RecordStructInterface $rec, $relationship = [])
    {
        throw new DbException(
            "Cross-collection links are not yet supported by MongodbConnection. " .
            "Use getRawDatabase()->selectCollection(...)->aggregate([...]) with \$lookup directly."
        );
    }

    /**
     * @throws DbException
     */
    protected function _assertConnected()
    {
        if (!$this->db) {
            throw new DbException("MongodbConnection: no database selected. Pass a database name to the constructor or call selectDB().");
        }
    }
}
