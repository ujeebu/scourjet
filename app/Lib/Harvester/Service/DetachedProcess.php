<?php
namespace App\Lib\Harvester\Service;

/** Starts a PHP worker script in the background, stdout/stderr appended to a log file. */
final class DetachedProcess
{
    /**
     * The shell execs the worker, so the process started is the worker itself (`php <bin> <args>`), not a shell waiting
     * for it: its process id is the one returned, the one a pass's scope moves (PassScope).
     *
     * @param list<string>          $args shell-escaped and appended after the script
     * @param array<string, string> $env  merged over this process's environment
     * @param ?string               $php  the PHP binary (null: `php` on the PATH)
     * @return ?int the worker's process id, null when it could not be started
     */
    public static function spawn(string $bin, array $args, string $logFile, array $env = [], ?string $php = null): ?int
    {
        $descriptors = [
            0 => ['pipe', 'r'],              // stdin
            1 => ['file', $logFile, 'a'],    // stdout → log file
            2 => ['file', $logFile, 'a'],    // stderr → same log file
        ];

        $cmd = (PHP_OS_FAMILY === 'Windows' ? '' : 'exec ') . ($php === null ? 'php' : escapeshellarg($php)) . ' ' . escapeshellarg($bin);
        foreach ($args as $a) {
            $cmd .= ' ' . escapeshellarg($a);
        }

        $proc = proc_open($cmd, $descriptors, $pipes, null, \App\Lib\Net\NoNetwork::childEnv(array_merge(getenv() ?: [], $env)));
        if ($proc === false) {
            return null;
        }
        // Close stdin but do NOT proc_close (would block waiting for it)
        fclose($pipes[0]);
        // The process runs detached — we do not wait for it
        $pid = proc_get_status($proc)['pid'] ?? 0;
        return is_int($pid) && $pid > 0 ? $pid : null;
    }
}
