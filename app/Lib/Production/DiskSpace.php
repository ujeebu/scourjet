<?php
namespace App\Lib\Production;

/**
 * The disk a folder is on, as disk_total_space and disk_free_space say: its bytes in all and its bytes free. Null when either
 * cannot be read. HealthCheck's low-disk check and Usage's Storage tab (self-hosted) read it.
 *
 * Test seam: SCOURJET_TEST_DISK="<free MB>/<total MB>" stands in for the disk, and "unreadable" for one that cannot be read.
 * Read only when SCOURJET_TESTS=1 is set (the test bootstrap and the tests' own child processes set it) and the app is not
 * in production or staging; otherwise ignored, so no environment can hide a full disk where it matters.
 */
final class DiskSpace
{
    public const TEST_ENV = 'SCOURJET_TEST_DISK';
    public const UNREADABLE = 'unreadable';

    /** @return ?array{free: float, total: float} */
    public static function at(string $dir): ?array
    {
        $seam = (string) getenv(self::TEST_ENV);
        if ($seam !== '' && getenv('SCOURJET_TESTS') === '1' && !AppMode::isProduction()) {
            if ($seam === self::UNREADABLE) { return null; }
            if (preg_match('~^(\d+)/(\d+)$~', $seam, $m) === 1) { return ['free' => (float) $m[1] * 1048576, 'total' => (float) $m[2] * 1048576]; }
        }
        $free = @disk_free_space($dir);
        $total = @disk_total_space($dir);
        return is_float($free) && is_float($total) && $total > 0 && $free >= 0 && $free <= $total ? ['free' => $free, 'total' => $total] : null;
    }
}
