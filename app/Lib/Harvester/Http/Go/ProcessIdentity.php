<?php
namespace App\Lib\Harvester\Http\Go;

/**
 * A process as the ledger names a reservation's owner: its pid and its start time (/proc/<pid>/stat, field 22, in clock
 * ticks since boot), so a pid the system gave to a new process is not taken for the owner still alive.
 */
final class ProcessIdentity
{
    /** This process. @return array{pid: int, start: int} */
    public static function self(): array
    {
        $pid = (int) getmypid();
        return ['pid' => $pid, 'start' => self::startOf($pid) ?? 0];
    }

    /** The start time of $pid (null: no such process, or no /proc). */
    public static function startOf(int $pid): ?int
    {
        if ($pid <= 0) { return null; }
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if (!is_string($stat) || $stat === '') { return null; }
        // The command name (field 2) is in parentheses and may hold spaces: the fields after its last ')' are plain.
        $rest = substr($stat, (int) strrpos($stat, ')') + 2);
        $f = explode(' ', $rest);
        return isset($f[19]) && is_numeric($f[19]) ? (int) $f[19] : null;
    }

    /** Whether the process $pid that started at $start is still running ($start 0: the pid alone decides). */
    public static function alive(int $pid, int $start): bool
    {
        if ($pid <= 0) { return false; }
        $now = self::startOf($pid);
        if ($now === null) { return \App\Lib\Harvester\Money\SearchMoney::processAlive($pid) && !is_dir('/proc/self'); }
        // The same process, and still running: one that ended and waits to be reaped (a zombie) is gone (SearchMoney::processAlive).
        return ($start === 0 || $now === $start) && \App\Lib\Harvester\Money\SearchMoney::processAlive($pid);
    }
}
