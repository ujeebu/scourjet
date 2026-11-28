<?php
namespace Taphra\Traits;

/**
 * Automatically sets `created_at` on INSERT and `updated_at` on every save.
 *
 * Usage in a DataStore subclass:
 *   class PostDataStore extends AppDataStore {
 *       use \Taphra\Traits\Timestamps;
 *   }
 *
 * Configuration (set on the DataStore class):
 *   protected $createdAtColumn = 'created_at';   // column name
 *   protected $updatedAtColumn = 'updated_at';   // column name
 *   protected $timestampFormat = 'datetime';      // 'datetime' | 'unix'
 *
 * The format 'datetime' produces 'Y-m-d H:i:s'; 'unix' produces a Unix integer.
 */
trait Timestamps
{
    /** Column that stores the creation time. Set to null to disable. */
    protected $createdAtColumn = 'created_at';

    /** Column that stores the last-update time. Set to null to disable. */
    protected $updatedAtColumn = 'updated_at';

    /**
     * Timestamp format.
     *   'datetime' → 'Y-m-d H:i:s'
     *   'unix'     → Unix timestamp integer
     */
    protected $timestampFormat = 'datetime';

    /**
     * Inject timestamps into data before every save().
     * This overrides DataStore::beforeSave().
     *
     * @param  mixed $data
     * @return bool  Always true (allows save to proceed).
     */
    public function beforeSave(mixed $data): bool
    {
        $now = $this->currentTimestamp();

        // updated_at: set on every save
        if ($this->updatedAtColumn) {
            $this->activeRecord[$this->updatedAtColumn] = $now;
        }

        // created_at: set only on INSERT (insertWhenSave is true)
        if ($this->createdAtColumn && $this->insertWhenSave) {
            $this->activeRecord[$this->createdAtColumn] = $now;
        }

        return true;
    }

    // -------------------------------------------------------------------------
    // Helper
    // -------------------------------------------------------------------------

    private function currentTimestamp(): string|int
    {
        if ($this->timestampFormat === 'unix') {
            return time();
        }
        return date('Y-m-d H:i:s');
    }
}
