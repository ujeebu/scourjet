<?php
namespace App\Lib\Harvester\Repository;

/**
 * The pass workers (bin/scourjet-run.php, scourjet-pass-end.php, scourjet-plan.php) running another release's code over
 * this storage. A worker started before a deploy keeps its release's code to its end, and the passes and pass-ends it
 * starts run from that release too (RunServiceFactory: dirname(__DIR__, 4)). Code from before the rows store writes a
 * converted search's rows as files beside its database, where no read finds them and the next write moves them aside, so
 * bin/rows-db.php convert waits until there are none.
 *
 * Read from /proc ($proc, a test's seam): each PHP process's command line, its working folder for a relative path. They
 * are started `php <script> <id> <storage>` (`<script> --record-failure <id> <storage> ...` for a worker's last word): one
 * whose storage is another folder is another install's (or a test's) and is passed over. One without a storage, or whose
 * paths cannot be placed, counts. Where /proc is not there, nothing is found.
 */
final class OtherReleaseWorkers
{
    /** @var list<string> */
    public const SCRIPTS = ['scourjet-run.php', 'scourjet-pass-end.php', 'scourjet-plan.php'];

    /**
     * @param string $releaseRoot the release this code runs from (its folder holding bin/)
     * @return list<array{pid: int, release: string, command: string}> by pid
     */
    public static function find(string $releaseRoot, string $storage, string $proc = '/proc'): array
    {
        $own = self::real($releaseRoot);
        $store = self::real($storage);
        $self = (int) getmypid();
        $out = [];
        foreach (glob($proc . '/[0-9]*', GLOB_ONLYDIR) ?: [] as $p) {
            $pid = (int) basename($p);
            $raw = @file_get_contents($p . '/cmdline');
            if ($pid === $self || !is_string($raw) || $raw === '') { continue; }
            $args = explode("\0", rtrim($raw, "\0"));
            if (preg_match('/^php/', basename($args[0])) !== 1) { continue; }
            $at = null;
            foreach ($args as $i => $a) {
                if ($i > 0 && in_array(basename($a), self::SCRIPTS, true)) { $at = $i; break; }
            }
            if ($at === null) { continue; }
            $cwd = @readlink($p . '/cwd');
            $abs = static fn(string $path): ?string => str_starts_with($path, '/') ? $path : (is_string($cwd) ? $cwd . '/' . $path : null);
            $rest = array_slice($args, $at + 1);
            if (($rest[0] ?? null) === '--record-failure') { array_shift($rest); }
            $given = isset($rest[1]) && $rest[1] !== '' ? $abs($rest[1]) : null;
            if ($given !== null && self::real($given) !== $store) { continue; }   // another storage's
            $script = $abs($args[$at]);
            $release = $script === null ? '(unknown)' : dirname(self::real($script), 2);
            if ($release === $own) { continue; }
            $out[] = ['pid' => $pid, 'release' => $release, 'command' => mb_substr(implode(' ', $args), 0, 300)];
        }
        usort($out, static fn(array $a, array $b): int => $a['pid'] <=> $b['pid']);
        return $out;
    }

    /** $path with its links resolved, or as given (normalised) when it is gone: an old release removed since. */
    private static function real(string $path): string
    {
        $r = @realpath($path);
        return $r !== false ? $r : rtrim($path, '/');
    }
}
