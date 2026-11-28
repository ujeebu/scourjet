<?php
namespace App\Test\Support;

/**
 * One temp directory for the whole phpunit run, removed when it ends. Every test builds its fake
 * storage under sys_get_temp_dir(); most remove it in tearDown, but a test that fails halfway, or
 * forgets, left its folder (sj_frontier_<hex>, sj_<hex>, ...) in the machine's temp directory for
 * ever. start() points TMPDIR at a fresh folder of this run (sjr_<hex>, made by this
 * class, so nothing else is ever in it that it did not make or that a test did not make inside
 * it), and finish() removes that folder and all it holds: the run's leftovers go with it, and
 * only these. It never deletes a path it was given: only the folder start() made, found again by
 * its exact path, and never through a link.
 *
 * A folder still there when its test class ends is a leak by that class: leakedBy() says which
 * classes left folders (the run's last line names them), so they can be fixed to clean up in tearDown.
 */
final class TempSweep
{
    private const PREFIX = 'sjr_';   // short: the tests' unix sockets live under it, and a socket path holds at most 107 bytes
    /** Entries the run itself keeps in the folder until it ends (the network guard's own directory). */
    private const OWN = '/^sj-no-network-/';

    private static ?string $root = null;
    /** @var array<string, list<string>> class => the folders it left */
    private static array $leaks = [];
    /** @var list<string> */
    private static array $seen = [];

    public static function start(): string
    {
        if (self::$root !== null) { return self::$root; }
        $env = getenv('TMPDIR');
        $base = rtrim(is_string($env) && $env !== '' ? $env : '/tmp', '/');   // not sys_get_temp_dir(): PHP keeps its first answer
        $root = $base . '/' . self::PREFIX . bin2hex(random_bytes(3));
        if (!mkdir($root, 0700)) { throw new \RuntimeException("the test run cannot make its temp folder $root"); }
        self::$root = $root;
        putenv('TMPDIR=' . $root);
        $_ENV['TMPDIR'] = $root;
        if (sys_get_temp_dir() !== $root) {
            // PHP read the temp directory before this ran: the folder is not where tests will build. Sweep nothing; say so.
            @rmdir($root);
            self::$root = null;
            throw new \RuntimeException('sys_get_temp_dir() was read before the test run could move it; the temp sweep cannot work.');
        }
        register_shutdown_function([self::class, 'finish']);
        return $root;
    }

    public static function root(): ?string { return self::$root; }

    /** A test class ended: the folders it left (those not there when the previous class ended). */
    public static function classEnded(string $class): void
    {
        if (self::$root === null) { return; }
        $now = array_values(array_filter(scandir(self::$root) ?: [], static fn(string $e): bool => $e !== '.' && $e !== '..' && !preg_match(self::OWN, $e)));
        $new = array_values(array_diff($now, self::$seen));
        if ($new !== []) { self::$leaks[$class] = $new; }
        self::$seen = $now;
    }

    /** @return array<string, list<string>> */
    public static function leakedBy(): array { return self::$leaks; }

    /** Removes the run's folder (start()'s, and nothing else). Safe to call twice. */
    public static function finish(): void
    {
        $root = self::$root;
        if ($root === null) { return; }
        self::$root = null;
        if (!preg_match('#/' . self::PREFIX . '[a-f0-9]{6}$#', $root) || is_link($root) || !is_dir($root)) { return; }
        self::clear($root);
    }

    /** Empties and removes $dir, never following a link. $dir is always under the run's own folder. */
    private static function clear(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') { continue; }
            $p = $dir . '/' . $item;
            if (is_dir($p) && !is_link($p)) {
                @chmod($p, 0700);   // a test that made a folder unreadable on purpose
                self::clear($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($dir);
    }
}
