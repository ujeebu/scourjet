<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Read\PageInProgress;

/**
 * A run worker that dies of a fatal error (out of memory, an exception nothing caught, a class
 * that changed under it) still fails its run with a plain reason, instead of leaving it running
 * until the stale-run reaper calls it "interrupted". The search then says why in plain words
 * (Service\SearchCopy::errorCause: "An internal error stopped the search while it was reading
 * <host>") with Retry, and the pass end's cuts run on the rows it stored (RunCoordinator::failRun).
 *
 * guard() keeps a little memory in reserve and registers a shutdown handler. On a fatal error the
 * handler lets the reserve go and starts the recorder (the worker script with --record-failure)
 * as its own process, then lets this one end: the dying process may hold a file lock (a row, the
 * frontier) that the recording needs, and it is released when this process exits. The recorder
 * (record()) notes the page the worker was on in the search's frontier (an out-of-memory page is
 * read light by the next pass, then skipped: PageInProgress) and fails the run through
 * RunService::failRun with the reason and the page, so the search stops with a plain-language
 * error and Retry, and the pass's credits and rows so far are folded as for any failed pass.
 */
final class WorkerFailure
{
    /** The run's halt reason (and the search's error) when its worker ran out of memory. */
    public const OUT_OF_MEMORY = 'out_of_memory';
    /** The run's halt reason for any other fatal error. */
    public const WORKER_ERROR = 'worker_error';

    private const RESERVE_BYTES = 2 * 1024 * 1024;

    private static ?string $reserve = null;
    private static bool $guarded = false;

    /**
     * Fail run $runId through $bin --record-failure when this process dies of a fatal error.
     *
     * @param string $bin the worker script (bin/scourjet-run.php)
     */
    public static function guard(string $runId, string $storageDir, string $bin): void
    {
        self::$reserve = str_repeat("\0", self::RESERVE_BYTES);
        if (self::$guarded) { return; }
        self::$guarded = true;
        register_shutdown_function(static function () use ($runId, $storageDir, $bin): void {
            $error = error_get_last();
            $reason = is_array($error) ? self::reasonFor($error) : null;
            if ($reason === null) { return; }
            self::$reserve = null;
            @ini_set('memory_limit', '-1');   // the process is ending: only the recorder is started
            $url = PageInProgress::current() ?? '';
            DetachedProcess::spawn($bin, ['--record-failure', $runId, $storageDir, $reason, $url],
                rtrim($storageDir, '/') . '/' . $runId . '.run.log', [], PHP_BINARY);
        });
    }

    /** The signals that end a worker that onSignals() makes say so. */
    private const SIGNALS = ['SIGTERM' => 15, 'SIGINT' => 2, 'SIGHUP' => 1, 'SIGQUIT' => 3];

    /**
     * A worker of run $runId stopped by a signal (a cancel or a reap's TERM, a session's HUP, a service stop) says so in its
     * run log before it dies: "run <id>: the worker was stopped by signal 15 (SIGTERM), its parent process 1234". (PHP does
     * not tell a handler who sent a TERM: a cancel or a reap says that in its own log, RunCoordinator::killWorker.) It then
     * dies of that same signal, at once and with no shutdown work, as it did before (a run's stop is recorded by whoever
     * stopped it; a reaper takes over a pass whose worker is gone). Before, such a worker died without a word: the
     * 2026-11-24 re-canary's worker vanished mid-pass and what stopped it was found only by elimination. SIGKILL cannot be
     * caught: it still leaves no line. Nothing without the pcntl extension.
     */
    public static function onSignals(string $runId): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals') || !function_exists('posix_kill')) { return; }
        pcntl_async_signals(true);
        foreach (self::SIGNALS as $name => $no) {
            pcntl_signal($no, static function (int $sig) use ($runId, $name): void {
                $parent = function_exists('posix_getppid') ? posix_getppid() : 0;
                @fwrite(STDERR, gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now()) . " run {$runId}: the worker was stopped by signal {$sig} ({$name})"
                    . ($parent > 0 ? ", its parent process {$parent}" : '') . "\n");
                // Die of the signal itself, as with no handler: no shutdown function, no destructor writes after a stop.
                pcntl_signal($sig, SIG_DFL);
                posix_kill(getmypid(), $sig);
            });
        }
    }

    /**
     * The halt reason for a fatal error (null: not a fatal one; the worker ended otherwise).
     *
     * @param array{type?:int, message?:string} $error error_get_last()
     */
    public static function reasonFor(array $error): ?string
    {
        $fatal = [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
        if (!in_array((int) ($error['type'] ?? 0), $fatal, true)) { return null; }
        return str_contains((string) ($error['message'] ?? ''), 'Allowed memory size') ? self::OUT_OF_MEMORY : self::WORKER_ERROR;
    }

    /**
     * Record that run $runId's worker died of $reason while working on page $url ('' when on
     * none): an out-of-memory page goes into the search's frontier, then the run fails.
     */
    public static function record(RunService $runs, string $runId, string $reason, string $url): void
    {
        $reason = in_array($reason, [self::OUT_OF_MEMORY, self::WORKER_ERROR], true) ? $reason : self::WORKER_ERROR;
        $host = $url !== '' ? PageInProgress::host($url) : '';
        // The page it was on, for any fatal error: the search names its host (and an out-of-memory page is read light next time).
        $summary = array_filter(['failed_url' => $url, 'failed_host' => $host], static fn(string $v): bool => $v !== '');
        $runs->failRun($runId, $reason, $summary);
    }
}
