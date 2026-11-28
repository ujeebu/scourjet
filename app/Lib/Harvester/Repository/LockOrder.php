<?php
namespace App\Lib\Harvester\Repository;

/**
 * The one lock-order rule a process can check for itself: code holding a dataset's record lock
 * (DatasetRecords) takes no other lock. The search, row and frontier lock owners call
 * beforeTaking() before they lock; a breach throws at once instead of risking a deadlock with
 * another process that takes the locks in the documented order (search, then record).
 */
final class LockOrder
{
    /** How many record-lock sections this process is inside (they nest: a patch updates). */
    private static int $recordHeld = 0;

    /** Run $fn as the holder of a dataset's record lock. */
    public static function underRecordLock(callable $fn): mixed
    {
        self::$recordHeld++;
        try {
            return $fn();
        } finally {
            self::$recordHeld--;
        }
    }

    /** @throws \LogicException when a record lock is held */
    public static function beforeTaking(string $lock): void
    {
        if (self::$recordHeld > 0) {
            throw new \LogicException("Lock order: the {$lock} lock was asked for while a dataset record lock is held.");
        }
    }
}
