<?php
namespace App\Lib\Local\Container;

use App\Lib\Clock;
use App\Lib\Local\{LocalConfig, Maintenance, StorageFormat};

/**
 * The self-hosted container's start (bin/scourjet-serve.php, the image's default command, under tini), before anything
 * is served:
 *   1. the storage (SCOURJET_STORAGE, /data/storage) is writable by this user, and its format is one this image reads
 *      (StorageFormat: never migrated here; migrations are explicit);
 *   2. the allowlisted environment is written for PHP-FPM (EnvBridge);
 *   3. `scourjet runs:reconcile`: the runs the last stop or a crash left running are marked interrupted, retryable;
 *      `scourjet demo:import`: the bundled demo, once by its version;
 *   4. maintenance that the last stop set (its own note) is turned off; maintenance set by a person or an upgrade stays;
 *   5. the Supervisor: PHP-FPM, nginx, the scheduler.
 * A problem a restart cannot fix (the storage, the environment file) is said in the log and the container waits, unhealthy
 * and serving nothing, until it is stopped: no restart loop.
 */
final class Serve
{
    public const ENV_FILE = '/run/scourjet/env';
    /** The note the stop's maintenance carries, so the next start knows it set it. */
    public const STOP_NOTE = 'set while the container stopped';
    private const PRESTART_SECONDS = 180;

    public static function main(): int
    {
        $root = dirname(__DIR__, 4);
        $log = static function (string $line): void {
            fwrite(STDERR, gmdate('Y-m-d\TH:i:s\Z', Clock::now()) . ' scourjet: ' . $line . "\n");
        };
        $storage = LocalConfig::storage();

        $problem = self::storageProblem($storage) ?? StorageFormat::app()->problem(Clock::now());
        if ($problem === null) {
            try {
                $r = EnvBridge::write(self::ENV_FILE, getenv() ?: []);
                if ($r['skipped'] !== []) {
                    $log('left out of the web workers\' environment (a value with a line break): ' . implode(', ', $r['skipped']));
                }
            } catch (\RuntimeException $e) {
                $problem = 'The environment file for PHP-FPM could not be written in ' . dirname(self::ENV_FILE)
                    . ': it must be a writable tmpfs (compose.yaml mounts one).';
            }
        }
        if ($problem !== null) { return self::refuse($problem, $log); }

        foreach ([['runs:reconcile', '--json'], ['demo:import', '--json']] as $args) {
            self::runCli($root, $args, $log);
        }
        $log(self::clearOwnMaintenance(Maintenance::app(), Clock::now()));

        $sup = new Supervisor(
            [
                'php-fpm' => ['/usr/local/sbin/php-fpm', '--nodaemonize', '--fpm-config', '/usr/local/etc/php-fpm.conf'],
                'nginx' => ['/usr/sbin/nginx', '-e', 'stderr', '-c', '/etc/nginx/nginx.conf'],
            ],
            [PHP_BINARY, $root . '/bin/scourjet-scheduler.php', $storage],
            static function () use ($log): void {
                $m = Maintenance::app();
                if (!$m->status()['on']) {
                    $m->set(true, Clock::now(), self::STOP_NOTE);
                    $log('maintenance on while the container stops');
                }
            },
            static fn(): array => (new Workers($root . '/bin'))->alive(),
            $log,
            ['interval' => self::schedulerInterval((string) getenv('SCOURJET_SCHEDULER_INTERVAL'))],
            // nginx and PHP-FPM stop gracefully on QUIT (finish the requests in flight, within their own timeouts).
            ['nginx' => SIGQUIT, 'php-fpm' => SIGQUIT],
        );
        return $sup->run();
    }

    /** SCOURJET_SCHEDULER_INTERVAL in seconds: empty or not a number, 900; 0 (or off), no scheduler; else at least 60. */
    public static function schedulerInterval(string $value): int
    {
        $v = strtolower(trim($value));
        if ($v === '0' || $v === 'off') { return 0; }
        if ($v === '' || !ctype_digit($v)) { return Supervisor::DEFAULT_INTERVAL; }
        return max(60, (int) $v);
    }

    /** Why $storage cannot be used, in one sentence, or null (it is made, mode 700, when it is missing). */
    public static function storageProblem(string $storage): ?string
    {
        if (!is_dir($storage)) {
            $old = umask(0077);
            @mkdir($storage, 0700, true);
            umask($old);
        }
        $probe = $storage . '/.write-probe-' . bin2hex(random_bytes(4));
        if (is_dir($storage) && @file_put_contents($probe, 'ok') === 2) {
            @unlink($probe);
            return null;
        }
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : -1;
        return 'The storage folder ' . $storage . ' is not writable by this container\'s user (uid ' . $uid . '). The named volume of '
            . 'compose.yaml is made right; a folder of your own must belong to that uid (chown ' . $uid . ':' . $uid . ' on the host).';
    }

    /** Turns off the maintenance the last stop set (its note), never one a person or an upgrade set. @return string what was done */
    public static function clearOwnMaintenance(Maintenance $m, int $now): string
    {
        $st = $m->status();
        if (!$st['on']) { return 'maintenance is off'; }
        if ($st['note'] === self::STOP_NOTE) {
            $m->set(false, $now);
            return 'maintenance off (the last stop had set it)';
        }
        return 'maintenance is on' . ($st['note'] !== '' ? ' (' . $st['note'] . ')' : '') . ': nothing new starts until `scourjet maintenance off`';
    }

    /** Runs `scourjet <args>` before serving, its JSON line logged; bounded, so a stuck step never keeps the app down. */
    private static function runCli(string $root, array $args, callable $log): void
    {
        $p = proc_open([PHP_BINARY, $root . '/bin/scourjet', ...$args], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) { $log($args[0] . ': could not start'); return; }
        stream_set_blocking($pipes[1], false);
        $out = '';
        $exit = null;
        $deadline = Clock::now() + self::PRESTART_SECONDS;
        while ($exit === null) {
            $out .= (string) stream_get_contents($pipes[1]);
            $st = proc_get_status($p);
            if (!$st['running']) { $exit = (int) $st['exitcode']; break; }
            if (Clock::now() >= $deadline) {
                proc_terminate($p, SIGKILL);
                $log($args[0] . ': still running after ' . self::PRESTART_SECONDS . ' seconds, stopped (the lazy reaper finishes it)');
                $exit = -1;
            }
            usleep(100000);
        }
        $out .= (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($p);
        $log($args[0] . ': ' . (trim($out) !== '' ? trim($out) : 'exit ' . $exit));
    }

    /** Says $problem every ten minutes and serves nothing until a stop signal. */
    private static function refuse(string $problem, callable $log): int
    {
        $stop = false;
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT, SIGQUIT] as $sig) {
            pcntl_signal($sig, static function () use (&$stop): void { $stop = true; });
        }
        $next = 0;
        while (!$stop) {
            if (Clock::now() >= $next) {
                $log('not serving: ' . $problem);
                $next = Clock::now() + 600;
            }
            usleep(500000);
        }
        return 0;
    }
}
