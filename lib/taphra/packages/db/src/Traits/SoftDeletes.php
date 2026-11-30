<?php
namespace Taphra\Traits;

use Taphra\DataStoreCollection;

/**
 * Usage in a DataStore subclass:
 *   class PostDataStore extends AppDataStore {
 *       use \Taphra\Traits\SoftDeletes;
 *   }
 *
 * The table must have a nullable DATETIME column (default: `deleted_at`).
 * Deleted rows have `deleted_at` set to the current timestamp.
 *
 * Hooks:
 *  - beforeFind() is overridden to append "deleted_at IS NULL" automatically.
 *  - delete() is overridden to set deleted_at instead of deleting the row.
 *
 * Additional methods:
 *  - withTrashed()   — next find() / query() includes soft-deleted rows
 *  - onlyTrashed()   — next find() / query() returns only soft-deleted rows
 *  - restore($crit)  — un-delete rows matching $crit
 *  - forceDelete($crit) — permanently delete
 */
trait SoftDeletes
{
    /** Column used to store the deletion timestamp. */
    protected $softDeleteColumn = 'deleted_at';

    /** When true the next find() call includes soft-deleted rows. */
    protected $includeTrashed = false;

    /** When true the next find() call returns only soft-deleted rows. */
    protected $showOnlyTrashed = false;

    // -------------------------------------------------------------------------
    // Fluent scope modifiers
    // -------------------------------------------------------------------------

    /** Include soft-deleted rows in the next query. Chainable. */
    public function withTrashed(): self
    {
        $this->includeTrashed  = true;
        $this->showOnlyTrashed = false;
        return $this;
    }

    /** Return only soft-deleted rows in the next query. Chainable. */
    public function onlyTrashed(): self
    {
        $this->includeTrashed  = false;
        $this->showOnlyTrashed = true;
        return $this;
    }

    // -------------------------------------------------------------------------
    // Overrides
    // -------------------------------------------------------------------------

    /**
     * Inject soft-delete scope before every find().
     * Conditions are passed by reference so we can modify them in place.
     *
     * @param  mixed &$conditions
     */
    public function beforeFind(mixed &$conditions): bool
    {
        $col = $this->softDeleteColumn;

        if ($this->includeTrashed) {
            // No filter — show everything
            $this->includeTrashed = false;
            return true;
        }

        if ($this->showOnlyTrashed) {
            // Append "deleted_at IS NOT NULL"
            $this->showOnlyTrashed = false;
            $conditions = $this->appendSoftDeleteCondition($conditions, "$col IS NOT NULL");
            return true;
        }

        // Default: exclude soft-deleted rows
        $conditions = $this->appendSoftDeleteCondition($conditions, "$col IS NULL");
        return true;
    }

    /**
     * Soft-delete: set deleted_at instead of removing the row.
     *
     * Overrides DataStore::delete().
     */
    public function delete(mixed $criteria = false): mixed
    {
        if (!$criteria) {
            if (empty($this->activeRecord)) {
                return false;
            }
            $criteria = $this->_getKeyValue($this->activeRecord);
            if (empty($criteria)) {
                return false;
            }
        }

        if (!$this->beforeDelete($criteria)) {
            return false;
        }

        $data = [$this->softDeleteColumn => date('Y-m-d H:i:s')];
        $ret  = $this->connectionManager->update($criteria, $data, $this->objectName, []);

        if ($ret && !empty($this->activeRecord)) {
            $this->resetRecord();
        }

        $this->unlink();
        $this->afterDelete($criteria, $ret);

        return $ret;
    }

    // -------------------------------------------------------------------------
    // New methods
    // -------------------------------------------------------------------------

    /**
     * Restore (un-delete) rows matching $criteria.
     *
     * @param  mixed $criteria  Same formats as DataStore::delete()
     */
    public function restore(mixed $criteria = false): mixed
    {
        if (!$criteria) {
            if (empty($this->activeRecord)) {
                return false;
            }
            $criteria = $this->_getKeyValue($this->activeRecord);
        }

        $data = [$this->softDeleteColumn => null];
        return $this->connectionManager->update($criteria, $data, $this->objectName, []);
    }

    /**
     * Permanently delete (hard delete), bypassing soft-delete.
     *
     * @param  mixed $criteria
     */
    public function forceDelete(mixed $criteria = false): mixed
    {
        if (!$criteria) {
            if (empty($this->activeRecord)) {
                return false;
            }
            $criteria = $this->_getKeyValue($this->activeRecord);
        }

        if (!$this->beforeDelete($criteria)) {
            return false;
        }

        $ret = $this->connectionManager->delete($criteria, $this->objectName);

        if ($ret && !empty($this->activeRecord)) {
            $this->resetRecord();
        }

        $this->unlink();
        $this->afterDelete($criteria, $ret);

        return $ret;
    }

    // -------------------------------------------------------------------------
    // Internal helper
    // -------------------------------------------------------------------------

    /**
     * Append a raw soft-delete SQL fragment to the existing $conditions.
     *
     * Supports array conditions, string conditions, and Criteria objects.
     */
    private function appendSoftDeleteCondition(mixed $conditions, string $fragment): mixed
    {
        if (empty($conditions) || $conditions === []) {
            // No existing condition — use the fragment directly as a string
            return $fragment;
        }

        if (is_string($conditions)) {
            return "($conditions) AND $fragment";
        }

        if (is_array($conditions)) {
            // A nested Criteria (the only thing an integer key may carry)
            $conditions[] = new \Taphra\Criteria($fragment);
            return $conditions;
        }

        if ($conditions instanceof \Taphra\Criteria) {
            // Wrap rather than append: "(<conditions>) AND <fragment>" keeps an
            // OR inside the caller's conditions from swallowing the filter.
            $combined = new \Taphra\Criteria();
            if (count($conditions) > 0) {
                $combined->add($conditions);
            }
            $combined->add($fragment, '', '');
            return $combined;
        }

        // Fallback: convert to string
        return $fragment;
    }
}
