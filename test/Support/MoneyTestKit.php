<?php
namespace App\Test\Support;

/**
 * What the money tests share: several PHP processes started at once on the same files (the
 * guard, the key ledger, an approval), and the error log of one piece of code read back.
 */
trait MoneyTestKit
{
    /**
     * Starts $n `php <script> <args...>` at once (proc_open, no shell) and waits for them all.
     * Each worker may wait for SJ_TEST_START_AT (a microtime the kit sets a moment ahead) so they
     * begin together. Returns each one's last line of output, in start order; a worker that
     * printed nothing answers `exit <code>: <its error output>`.
     *
     * @param list<scalar> $args
     * @return list<string>
     */
    protected function inParallel(int $n, string $script, array $args): array
    {
        $root = dirname(__DIR__, 2);
        $path = str_starts_with($script, '/') ? $script : $root . '/' . $script;
        $startAt = microtime(true) + 0.4;
        putenv('SJ_TEST_START_AT=' . sprintf('%.6F', $startAt));
        $procs = [];
        try {
            for ($i = 0; $i < $n; $i++) {
                $err = tempnam(sys_get_temp_dir(), 'sj_worker_err_');
                $cmd = array_merge([PHP_BINARY, $path], array_map('strval', $args));
                $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $err, 'w']], $pipes, $root);
                if (!is_resource($p)) { throw new \RuntimeException('Could not start ' . $script); }
                fclose($pipes[0]);
                $procs[] = [$p, $pipes[1], $err];
            }
        } finally {
            putenv('SJ_TEST_START_AT');
        }
        $out = [];
        foreach ($procs as [$p, $stdout, $err]) {
            $text = (string) stream_get_contents($stdout);
            fclose($stdout);
            $code = proc_close($p);
            $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), static fn(string $l): bool => $l !== ''));
            $errText = trim((string) @file_get_contents($err));
            @unlink($err);
            $out[] = $lines !== [] ? (string) end($lines) : 'exit ' . $code . ': ' . mb_substr($errText, 0, 2000);
        }
        return $out;
    }

    /** What $fn wrote to the error log (error_log pointed at a file of its own while it runs). */
    protected function captureErrorLog(\Closure $fn): string
    {
        $file = tempnam(sys_get_temp_dir(), 'sj_errlog_');
        $previous = ini_set('error_log', $file);
        try {
            $fn();
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }
        $text = (string) @file_get_contents($file);
        @unlink($file);
        return $text;
    }
}
