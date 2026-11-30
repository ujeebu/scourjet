<?php
namespace Taphra;

use Taphra\Db\DataStoreException;

/**
 * Chainable collection wrapper for DataStore results.
 *
 * Returned by DataStore::find(), DataStore::all(), and DataStoreQueryBuilder::get().
 * Implements Countable and IteratorAggregate so it works natively in foreach and count().
 * Items are DataStoreRow objects — ArrayAccess means $row['field'] still works.
 *
 *   $users = $ds->find(['active' => 1]);
 *   $users->filter(fn($u) => $u['age'] > 18)
 *         ->map(fn($u) => ['id' => $u['id'], 'name' => $u['name']])
 *         ->each(fn($u) => sendEmail($u));
 */
class DataStoreCollection implements \Countable, \IteratorAggregate, \JsonSerializable
{
    /** @var array */
    private $items;

    /**
     * Fully-qualified DataStore class that produced this collection.
     * Set automatically by DataStore::find() — used by load() to resolve relation methods.
     * @var string|null
     */
    private ?string $datastoreClass = null;

    /**
     * @param array       $items          Initial rows.
     * @param string|null $datastoreClass Optional source DataStore class (set by find()).
     */
    public function __construct(array $items = [], ?string $datastoreClass = null)
    {
        $this->items          = $items;
        $this->datastoreClass = $datastoreClass;
    }

    // -------------------------------------------------------------------------
    // Transformation
    // -------------------------------------------------------------------------

    /** Return a new collection containing only items for which $fn returns true. */
    public function filter(callable $fn): self
    {
        return new self(array_values(array_filter($this->items, $fn)));
    }

    /** Return a new collection with each item transformed by $fn. */
    public function map(callable $fn): self
    {
        return new self(array_map($fn, $this->items));
    }

    /** Call $fn for each item and return $this (side-effect iteration). */
    public function each(callable $fn): self
    {
        foreach ($this->items as $item) {
            $fn($item);
        }
        return $this;
    }

    /**
     * Key the collection by a column value.
     * Items without the column (or with null value) are silently skipped.
     */
    public function keyBy(string $column): self
    {
        $keyed = [];
        foreach ($this->items as $item) {
            if (is_array($item)) {
                $key = $item[$column] ?? null;
            } elseif (is_object($item)) {
                $key = $item->{$column} ?? null;
            } else {
                $key = null;
            }
            if ($key !== null) {
                $keyed[$key] = $item;
            }
        }
        return new self($keyed);
    }

    // -------------------------------------------------------------------------
    // Accessors
    // -------------------------------------------------------------------------

    /** Return the first item, or null if empty. */
    public function first(): mixed
    {
        if (empty($this->items)) {
            return null;
        }
        return reset($this->items);
    }

    /** Return the last item, or null if empty. */
    public function last()
    {
        if (empty($this->items)) {
            return null;
        }
        return end($this->items);
    }

    /** Return the underlying array. */
    public function toArray(): array
    {
        return $this->items;
    }

    /** Alias for toArray(). */
    public function all(): array
    {
        return $this->items;
    }

    /** JSON-encode the collection. */
    public function toJson(int $flags = 0): string
    {
        return (string) json_encode($this, $flags);
    }

    /**
     * The rows as a JSON list of objects: json_encode($collection) and
     * toJson() give the same text (a plain object with no public properties
     * used to encode as {}).
     *
     * @return list<mixed>
     */
    public function jsonSerialize(): array
    {
        return array_map(static function ($item) {
            if ($item instanceof DataStoreRow) {
                return $item->toArray();
            }
            return $item instanceof \JsonSerializable ? $item->jsonSerialize() : $item;
        }, array_values($this->items));
    }

    /** Return true when the collection has no items. */
    public function isEmpty(): bool
    {
        return empty($this->items);
    }

    // -------------------------------------------------------------------------
    // Eager loading
    // -------------------------------------------------------------------------

    /**
     * Eager-load one or more named relations onto every row in the collection.
     *
     * Fires ONE batched query per relation instead of N queries in a loop.
     * Items must be DataStoreRow instances (the default when using DataStore::find()).
     *
     *   $posts = PostDataStore::all(['status' => 'published']);
     *   $posts->load('comments', 'author');
     *
     *   foreach ($posts as $post) {
     *       $comments = $post->getRelation('comments');        // DataStoreCollection
     *       $author   = $post->getRelation('author')?->first(); // DataStoreRow|null
     *   }
     *
     * Supported relation types: hasMany, hasOne, belongsTo.
     * Many-to-many (belongsToMany) requires the pivot JOIN — use with() instead.
     *
     * @param  string ...$relations  Relation method names defined on the source DataStore.
     * @return $this
     */
    public function load(string ...$relations): self
    {
        if ($this->datastoreClass === null || $this->isEmpty()) {
            return $this;
        }

        foreach ($relations as $relation) {
            $this->eagerLoadRelation($relation);
        }

        return $this;
    }

    /**
     * Fire a single batched query for $relation and attach results to each row.
     */
    private function eagerLoadRelation(string $relation): void
    {
        if (!class_exists($this->datastoreClass)) {
            return;
        }

        $sourceDs = new ($this->datastoreClass)();

        if (!method_exists($sourceDs, $relation)) {
            throw new DataStoreException(
                "Relation method '{$relation}' not found on {$this->datastoreClass}. " .
                "Define a public method that calls hasMany(), hasOne(), or belongsTo()."
            );
        }

        // Call the relation method to register the link definition on the fresh instance.
        $sourceDs->{$relation}();

        if (empty($sourceDs->links)) {
            return;
        }

        $link      = end($sourceDs->links);
        $linkName  = $link['name']      ?? '';
        $conditions = $link['conditions'] ?? [];
        $className  = $link['className'] ?? '';

        if (empty($conditions) || $className === '') {
            return;
        }

        // Parse the first condition pair to derive local/foreign field names.
        $cond     = $conditions[0];
        $leftRef  = (string) array_key_first($cond);
        $rightRef = (string) reset($cond);

        // Strip optional "table." prefix (e.g. "posts.id" → "id").
        $strip = static fn(string $ref): string =>
            str_contains($ref, '.') ? explode('.', $ref, 2)[1] : $ref;

        $leftField  = $strip($leftRef);
        $rightField = $strip($rightRef);

        // Resolve the related DataStore class.
        $relatedClass = $link['class'] ?? null;
        if ($relatedClass === null) {
            $relatedClass = str_replace(' ', '', ucwords(str_replace('_', ' ', $className))) . 'DataStore';
        }
        if (!class_exists($relatedClass)) {
            return;
        }

        $relatedDs = new $relatedClass();

        if ($linkName === 'belongsTo') {
            // Post belongsTo User: post.user_id → users.id
            // The right side of the condition is the local FK on this table.
            $localField = $rightField;
            // Use the related DataStore's actual primary key as the foreign field —
            // avoids the numeric-index artefact in the legacy belongsTo condition builder.
            $relatedPk    = array_keys($relatedDs->getPrimaryKey());
            $foreignField = !empty($relatedPk) ? $relatedPk[0] : 'id';
        } elseif (in_array($linkName, ['hasMany', 'hasOne'], true)) {
            // Post hasMany Comments: posts.id → comments.post_id
            $localField   = $leftField;   // parent PK ('id')
            $foreignField = $rightField;  // child FK ('post_id')
        } else {
            // belongsToMany requires a pivot JOIN — use DataStore::with() instead.
            return;
        }

        // Collect unique non-null local values from the collection.
        $localIds = [];
        foreach ($this->items as $row) {
            $val = ($row instanceof DataStoreRow) ? $row->{$localField} : ($row[$localField] ?? null);
            if ($val !== null && $val !== '') {
                $localIds[$val] = true;
            }
        }

        if (empty($localIds)) {
            return;
        }

        // One batched query for ALL parent IDs.
        $related = $relatedDs->query()->whereIn($foreignField, array_keys($localIds))->get();

        // Group related rows by the foreign key value.
        $grouped = [];
        foreach ($related as $relRow) {
            $fkVal = ($relRow instanceof DataStoreRow)
                ? $relRow->{$foreignField}
                : ($relRow[$foreignField] ?? null);

            if ($fkVal !== null) {
                $grouped[(string) $fkVal][] = $relRow;
            }
        }

        // Attach the appropriate slice to each parent row.
        foreach ($this->items as $row) {
            if (!($row instanceof DataStoreRow)) {
                continue;
            }
            $localVal = (string) $row->{$localField};
            $slice    = $grouped[$localVal] ?? [];
            $row->setRelation($relation, new DataStoreCollection($slice, $relatedClass));
        }
    }

    // -------------------------------------------------------------------------
    // Countable / IteratorAggregate
    // -------------------------------------------------------------------------

    /** Return the number of items in the collection (supports count()). */
    public function count(): int
    {
        return count($this->items);
    }

    /** Return an ArrayIterator so the collection works in foreach loops. */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->items);
    }
}
