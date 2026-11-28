<?php
namespace Taphra\Database;

/**
 * Base class for DataStore model factories.
 *
 * Create factories in app/Factories/:
 *
 *   class UserFactory extends DataStoreFactory {
 *     protected $dataStore = UserDataStore::class; // or just 'UserDataStore'
 *
 *     public function definition(): array {
 *       static $n = 0;
 *       $n++;
 *       return [
 *         'name'       => "Test User {$n}",
 *         'email'      => "user{$n}@example.com",
 *         'role'       => 'user',
 *         'created_at' => date('Y-m-d H:i:s'),
 *       ];
 *     }
 *
 *     // Optional state modifier
 *     public function admin(): self {
 *       return $this->state(fn($attrs) => ['role' => 'admin']);
 *     }
 *   }
 *
 * Usage in seeders or tests:
 *
 *   // Create one record, returns the DataStore instance
 *   $user = (new UserFactory())->create();
 *
 *   // Create 20 records
 *   (new UserFactory())->count(20)->create();
 *
 *   // Apply a state
 *   (new UserFactory())->admin()->create(['name' => 'Alice']);
 *
 *   // Build an array without touching the DB
 *   $attrs = (new UserFactory())->make(['email' => 'custom@example.com']);
 */
abstract class DataStoreFactory
{
    /**
     * The DataStore class this factory creates records for.
     * Set in every subclass: protected $dataStore = UserDataStore::class;
     *
     * @var string
     */
    protected $dataStore = '';

    /** @var int */
    private $count = 1;

    /** @var callable[] */
    private $states = [];

    // ── Definition ───────────────────────────────────────────────────────────

    /**
     * Return the default attribute values for a new record.
     * Override in every subclass.
     *
     * @return array
     */
    abstract public function definition(): array;

    // ── Modifiers (chainable) ────────────────────────────────────────────────

    /**
     * Set the number of records to create/make.
     *
     * @param  int $n
     * @return static
     */
    public function count(int $n): self
    {
        $clone        = clone $this;
        $clone->count = $n;
        return $clone;
    }

    /**
     * Apply a state transformation.
     *
     * The callable receives the current attributes and must return an array of
     * overrides to merge in.
     *
     * @param  callable $fn  fn(array $attrs): array
     * @return static
     */
    public function state(callable $fn): self
    {
        $clone           = clone $this;
        $clone->states[] = $fn;
        return $clone;
    }

    // ── Output ───────────────────────────────────────────────────────────────

    /**
     * Build attribute array(s) without persisting to the database.
     *
     * Returns a single array when count is 1, or an array of arrays otherwise.
     *
     * @param  array $overrides  Attribute overrides applied last
     * @return array
     */
    public function make(array $overrides = [])
    {
        if ($this->count === 1) {
            return $this->resolve($overrides);
        }

        $results = [];
        for ($i = 0; $i < $this->count; $i++) {
            $results[] = $this->resolve($overrides);
        }
        return $results;
    }

    /**
     * Create and persist record(s) via the configured DataStore.
     *
     * Returns the DataStore instance when count is 1, or an array of instances.
     *
     * @param  array $overrides  Attribute overrides applied last
     * @return object|object[]
     */
    public function create(array $overrides = [])
    {
        if ($this->count === 1) {
            return $this->createOne($overrides);
        }

        $results = [];
        for ($i = 0; $i < $this->count; $i++) {
            $results[] = $this->createOne($overrides);
        }
        return $results;
    }

    // ── Internals ─────────────────────────────────────────────────────────────

    /**
     * Resolve attributes: definition → state transforms → overrides.
     */
    private function resolve(array $overrides): array
    {
        $attrs = $this->definition();
        foreach ($this->states as $state) {
            $attrs = array_merge($attrs, $state($attrs));
        }
        return array_merge($attrs, $overrides);
    }

    /**
     * Create a single record and return the DataStore instance.
     *
     * @return object  DataStore instance after save
     */
    private function createOne(array $overrides)
    {
        $attrs = $this->resolve($overrides);
        $ds    = new $this->dataStore();
        $ds->resetRecord();
        $ds->fill($attrs);
        $ds->save();
        return $ds;
    }
}
