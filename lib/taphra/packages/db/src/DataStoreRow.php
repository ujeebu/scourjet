<?php
namespace Taphra;

/**
 * Typed wrapper for a single DataStore result row.
 *
 * Returned by DataStore::find(), findOne(), findOrFail(), findById(),
 * firstWhere(), and DataStoreQueryBuilder::get().
 *
 * ## Backward compatibility
 *
 * Implements ArrayAccess so all existing `$row['key']` access continues to work
 * without modification. Existing code needs no changes.
 *
 * ## New capabilities
 *
 *   $user->name                // property access (IDE-friendly)
 *   $user->name = 'Alice';     // mutate
 *   $user->isDirty('name')     // dirty tracking
 *   $user->getOriginal('name') // original DB value
 *   $user->only(['id', 'name'])// project a subset
 *   $user->except(['password'])// exclude columns
 *   $user->toArray()           // plain array
 *   $user->toJson()            // JSON string
 *   json_encode($user)         // works via JsonSerializable
 *   foreach ($user as $k => $v)// iterable
 *
 * ## Casting
 *
 * The DataStore applies casts in afterFind() before constructing DataStoreRow.
 * DataStoreRow stores the cast map so it can re-apply casts on __set(), keeping
 * types consistent after in-memory mutations.
 */
class DataStoreRow implements \ArrayAccess, \IteratorAggregate, \JsonSerializable, \Stringable
{
    /** @var array<string, mixed> Current (possibly mutated) column values. */
    private array $data;

    /** @var array<string, mixed> Values as they were when the row was hydrated. */
    private array $original;

    /** @var array<string, string> Cast map from DataStore::$casts. */
    private array $casts;

    /**
     * Pre-loaded relation results keyed by relation name.
     * Populated by DataStoreCollection::load().
     *
     * @var array<string, DataStoreCollection>
     */
    private array $relations = [];

    /**
     * Fully-qualified class name of the DataStore that produced this row.
     * Used by save() and delete() to instantiate the right DataStore.
     *
     * @var string
     */
    private string $datastoreClass;

    /**
     * Primary-key definition from DataStore::$primaryKey at hydration time.
     * Format: ['col' => ['isPrimary' => true, 'type' => 'int', 'value' => 5, ...], ...]
     *
     * @var array<string, array>
     */
    private array $originPrimaryKey;

    /**
     * @param array<string, mixed>  $data             Already-cast row data from afterFind().
     * @param array<string, string> $casts            DataStore::$casts for future __set() casting.
     * @param string                $datastoreClass   FQCN of the originating DataStore subclass.
     * @param array<string, array>  $originPrimaryKey DataStore::$primaryKey at hydration time.
     */
    public function __construct(
        array $data,
        array $casts = [],
        string $datastoreClass = '',
        array $originPrimaryKey = []
    ) {
        $this->data            = $data;
        $this->original        = $data;
        $this->casts           = $casts;
        $this->datastoreClass  = $datastoreClass;
        $this->originPrimaryKey = $originPrimaryKey;
    }

    // -------------------------------------------------------------------------
    // Property access
    // -------------------------------------------------------------------------

    public function __get(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    /** Set a column, applying the row's cast for it (see DataStore::$casts). */
    public function __set(string $key, mixed $value): void
    {
        if (isset($this->casts[$key])) {
            $value = $this->cast($value, $this->casts[$key]);
        }
        $this->data[$key] = $value;
    }

    /** True when the column is present and not null. */
    public function __isset(string $key): bool
    {
        return isset($this->data[$key]);
    }

    /** Remove a column from the row. */
    public function __unset(string $key): void
    {
        unset($this->data[$key]);
    }

    // -------------------------------------------------------------------------
    // ArrayAccess — backward compat: $row['key'] continues to work
    // -------------------------------------------------------------------------

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->data[$offset]);
    }

    /** $row['col']: the column value, or null when it is missing. */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->data[$offset] ?? null;
    }

    /**
     * $row['col'] = $value, with the column's cast applied as for property
     * assignment; $row[] = $value appends under the next integer key.
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->data[] = $value;
        } else {
            if (isset($this->casts[$offset])) {
                $value = $this->cast($value, $this->casts[$offset]);
            }
            $this->data[$offset] = $value;
        }
    }

    /** unset($row['col']): remove a column from the row. */
    public function offsetUnset(mixed $offset): void
    {
        unset($this->data[$offset]);
    }

    // -------------------------------------------------------------------------
    // IteratorAggregate — foreach ($row as $k => $v) works
    // -------------------------------------------------------------------------

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->data);
    }

    // -------------------------------------------------------------------------
    // JsonSerializable — json_encode($row) works
    // -------------------------------------------------------------------------

    public function jsonSerialize(): mixed
    {
        return $this->data;
    }

    // -------------------------------------------------------------------------
    // Stringable
    // -------------------------------------------------------------------------

    public function __toString(): string
    {
        return $this->toJson();
    }

    // -------------------------------------------------------------------------
    // Dirty tracking
    // -------------------------------------------------------------------------

    /**
     * Returns true if the given column (or any column) has changed since hydration.
     *
     *   $row->isDirty()         // any change?
     *   $row->isDirty('name')   // specific column?
     */
    public function isDirty(?string $key = null): bool
    {
        if ($key !== null) {
            return ($this->data[$key] ?? null) !== ($this->original[$key] ?? null);
        }
        return $this->data !== $this->original;
    }

    /**
     * Returns the original DB value(s) before any in-memory mutation.
     *
     *   $row->getOriginal()         // full original array
     *   $row->getOriginal('email')  // single original value
     */
    public function getOriginal(?string $key = null): mixed
    {
        if ($key !== null) {
            return $this->original[$key] ?? null;
        }
        return $this->original;
    }

    /**
     * Return only the columns that have changed since hydration.
     *
     * @return array<string, mixed>
     */
    public function getDirty(): array
    {
        $dirty = [];
        foreach ($this->data as $key => $value) {
            if ($value !== ($this->original[$key] ?? null)) {
                $dirty[$key] = $value;
            }
        }
        return $dirty;
    }

    // -------------------------------------------------------------------------
    // Active-record persistence
    // -------------------------------------------------------------------------

    /**
     * Persist only the columns that changed since this row was hydrated.
     *
     * Fires the origin DataStore's update() path, which includes beforeSave /
     * afterSave hooks (e.g. Timestamps trait sets updated_at automatically).
     *
     * Returns true if nothing is dirty (no-op), the affected row count on
     * success, or false on failure.
     *
     *   $user = UserDataStore::findById(1);
     *   $user->name = 'Bob';
     *   $user->save();   // UPDATE users SET name='Bob' WHERE id=1
     *
     * @throws \RuntimeException When the row has no origin DataStore context
     *                           (e.g. constructed manually without a DataStore).
     */
    public function save(): bool|int
    {
        if (!$this->datastoreClass || empty($this->originPrimaryKey)) {
            throw new \RuntimeException(
                'DataStoreRow::save() requires origin DataStore context. ' .
                'Retrieve rows via DataStore query methods (findById, where, etc.) ' .
                'rather than constructing DataStoreRow directly.'
            );
        }

        if (!$this->isDirty()) {
            return true;
        }

        $dirty    = $this->getDirty();
        $pkFields = array_keys($this->originPrimaryKey);

        // Strip PK columns from the SET clause
        foreach ($pkFields as $f) {
            unset($dirty[$f]);
        }

        if (empty($dirty)) {
            return true;
        }

        // Validates the key as loaded (throws when a key column is empty).
        $this->_buildPkCriteria();

        $ds = new $this->datastoreClass();
        // Attributes set on the row are trusted code (not request mass
        // assignment), so they go through the active record, which
        // $fillable / $guarded do not filter. The key is the one the row was
        // loaded with, so a key changed in memory never selects other rows.
        // DataStore::save() runs beforeSave()/afterSave() (Timestamps sets
        // updated_at there) and the observers.
        $record = $dirty;
        foreach ($pkFields as $f) {
            $record[$f] = $this->original[$f] ?? $this->data[$f] ?? ($this->originPrimaryKey[$f]['value'] ?? null);
        }
        $ds->forceFill($record);
        $result = $ds->save();
        if ($result === null) {
            $result = false; // beforeSave() vetoed the write
        }

        if ($result !== false) {
            // Pick up columns the hooks set (e.g. updated_at).
            foreach ($ds->getActiveRecord() as $k => $v) {
                if (!array_key_exists($k, $dirty) && !in_array($k, $pkFields, true)) {
                    $this->data[$k] = $v;
                }
            }
            $this->original = $this->data;
        }

        return $result;
    }

    /**
     * Delete this row from the database.
     *
     * Respects SoftDeletes if the origin DataStore uses it.
     *
     *   $user = UserDataStore::findById(1);
     *   $user->delete();
     *
     * @throws \RuntimeException When the row has no origin DataStore context.
     */
    public function delete(): bool|int
    {
        if (!$this->datastoreClass || empty($this->originPrimaryKey)) {
            throw new \RuntimeException(
                'DataStoreRow::delete() requires origin DataStore context. ' .
                'Retrieve rows via DataStore query methods before calling delete().'
            );
        }

        $criteria = $this->_buildPkCriteria();
        $ds       = new $this->datastoreClass();
        return $ds->delete($criteria);
    }

    /**
     * Reload this row's data from the database, discarding any in-memory mutations.
     *
     *   $user->refresh();
     *   echo $user->name;  // fresh from DB
     *
     * @throws \RuntimeException When the row has no origin DataStore context.
     */
    public function refresh(): static
    {
        if (!$this->datastoreClass || empty($this->originPrimaryKey)) {
            throw new \RuntimeException(
                'DataStoreRow::refresh() requires origin DataStore context.'
            );
        }

        $criteria = $this->_buildPkCriteria();
        $ds       = new $this->datastoreClass();
        $fresh    = $ds->findOne($criteria);

        if ($fresh !== null) {
            $this->data     = $fresh->toArray();
            $this->original = $this->data;
        }

        return $this;
    }

    /**
     * Return true when this row has an origin DataStore and can be saved/deleted.
     */
    public function isPersistable(): bool
    {
        return $this->datastoreClass !== '' && !empty($this->originPrimaryKey);
    }

    // -------------------------------------------------------------------------
    // Projection helpers
    // -------------------------------------------------------------------------

    /**
     * Return a plain array containing only the specified keys.
     *
     *   $row->only(['id', 'name', 'email'])
     */
    public function only(array $keys): array
    {
        return array_intersect_key($this->data, array_flip($keys));
    }

    /**
     * Return a plain array with the specified keys removed.
     *
     *   $row->except(['password', 'remember_token'])
     */
    public function except(array $keys): array
    {
        return array_diff_key($this->data, array_flip($keys));
    }

    // -------------------------------------------------------------------------
    // Serialisation
    // -------------------------------------------------------------------------

    /** Return the row as a plain PHP array. */
    public function toArray(): array
    {
        return $this->data;
    }

    /** Return the row as a JSON string. */
    public function toJson(int $flags = 0): string
    {
        return (string) json_encode($this->data, $flags);
    }

    // -------------------------------------------------------------------------
    // Eager-loaded relations
    // -------------------------------------------------------------------------

    /**
     * Attach a pre-loaded relation result to this row.
     * Called internally by DataStoreCollection::load().
     *
     * @param string              $name    Relation method name (e.g. 'comments').
     * @param DataStoreCollection $related The pre-fetched related rows.
     */
    public function setRelation(string $name, DataStoreCollection $related): void
    {
        $this->relations[$name] = $related;
    }

    /**
     * Return a pre-loaded relation collection, or null if not loaded.
     *
     * For hasMany / belongsToMany — returns all related rows.
     * For hasOne / belongsTo    — call ->first() on the returned collection.
     *
     *   $comments = $post->getRelation('comments');   // DataStoreCollection
     *   $author   = $post->getRelation('author')?->first(); // DataStoreRow|null
     *
     * @param  string $name Relation method name.
     * @return DataStoreCollection|null  null when the relation was not eager-loaded.
     */
    public function getRelation(string $name): ?DataStoreCollection
    {
        return $this->relations[$name] ?? null;
    }

    /**
     * Return true when the named relation has been eager-loaded onto this row.
     */
    public function relationLoaded(string $name): bool
    {
        return isset($this->relations[$name]);
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    /**
     * Bound WHERE criteria for this row's primary key, built from the key as
     * it was loaded (a key changed in memory never selects other rows).
     *
     * @throws \RuntimeException when a key column has no scalar value
     */
    private function _buildPkCriteria(): Criteria
    {
        $criteria = new Criteria();
        foreach ($this->originPrimaryKey as $field => $def) {
            $value = $this->original[$field] ?? $this->data[$field] ?? $def['value'] ?? null;
            if ($value === null || $value === '' || !is_scalar($value)) {
                throw new \RuntimeException("DataStoreRow: primary key '{$field}' has no usable value.");
            }
            DatabaseConnection::assertIdentifier((string) $field);
            $criteria->add((string) $field, '=', $value);
        }
        return $criteria;
    }

    /**
     * Cast a value to a type from DataStore::$casts (bool, int, float, string,
     * array, json or datetime, any case). Null stays null and an unknown type
     * leaves the value as it is. A datetime string PHP cannot parse throws.
     */
    private function cast(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        $map = [
            'bool'     => fn($v) => (bool) $v,
            'boolean'  => fn($v) => (bool) $v,
            'int'      => fn($v) => (int) $v,
            'integer'  => fn($v) => (int) $v,
            'float'    => fn($v) => (float) $v,
            'double'   => fn($v) => (float) $v,
            'string'   => fn($v) => (string) $v,
            'array'    => fn($v) => is_string($v) ? json_decode($v, true) : (array) $v,
            'json'     => fn($v) => is_string($v) ? json_decode($v, true) : $v,
            'datetime' => fn($v) => $v instanceof \DateTime ? $v : new \DateTime((string) $v),
        ];

        return isset($map[strtolower($type)]) ? ($map[strtolower($type)])($value) : $value;
    }
}
