<?php
namespace App\Lib\Local\Container;

/**
 * The background PHP workers alive in this process table: passes (bin/scourjet-run.php), planners (bin/scourjet-plan.php)
 * and pass ends (bin/scourjet-pass-end.php), found through /proc as RunCoordinator finds a pass's worker (so the container
 * keeps one process namespace). Only the scripts of one bin directory count (the container's /app/bin): a test, or another
 * install's workers on the same host, are never listed. A zombie has an empty command line, so it is never listed either.
 *
 * Kinds: `pass`, `plan`, `pass-end`, and `record` (a pass worker recording its own failure: `scourjet-run.php
 * --record-failure`, which is let finish).
 */
final class Workers
{
    public const PASS = 'pass';
    public const PLAN = 'plan';
    public const PASS_END = 'pass-end';
    public const RECORD = 'record';

    private const SCRIPTS = ['scourjet-run.php' => self::PASS, 'scourjet-plan.php' => self::PLAN, 'scourjet-pass-end.php' => self::PASS_END];

    public function __construct(private readonly string $binDir, private readonly string $proc = '/proc') {}

    /** @return list<array{pid: int, kind: string}> */
    public function alive(): array
    {
        $out = [];
        $self = getmypid();
        foreach (glob($this->proc . '/[0-9]*/cmdline') ?: [] as $f) {
            $pid = (int) basename(dirname($f));
            if ($pid <= 1 || $pid === $self) { continue; }
            $c = @file_get_contents($f);
            if (!is_string($c) || $c === '') { continue; }
            $kind = $this->kindOf($c);
            if ($kind !== null) { $out[] = ['pid' => $pid, 'kind' => $kind]; }
        }
        usort($out, static fn(array $a, array $b): int => $a['pid'] <=> $b['pid']);
        return $out;
    }

    /** @return array<string, int> kind => how many are alive (every kind named, 0 when none) */
    public function counts(): array
    {
        $n = [self::PASS => 0, self::PLAN => 0, self::PASS_END => 0, self::RECORD => 0];
        foreach ($this->alive() as $w) { $n[$w['kind']]++; }
        return $n;
    }

    /**
     * The kind of worker a command line ($cmdline: /proc/<pid>/cmdline, NUL-separated) is, or null: an argument that is
     * exactly <binDir>/<worker script>, as the app starts them (`php <bin>/scourjet-run.php <run id> <storage>`).
     */
    public function kindOf(string $cmdline): ?string
    {
        $args = explode("\0", rtrim($cmdline, "\0"));
        $bin = rtrim($this->binDir, '/') . '/';
        foreach ($args as $i => $a) {
            if (!str_starts_with($a, $bin)) { continue; }
            $kind = self::SCRIPTS[substr($a, strlen($bin))] ?? null;
            if ($kind === null) { continue; }
            return $kind === self::PASS && ($args[$i + 1] ?? '') === '--record-failure' ? self::RECORD : $kind;
        }
        return null;
    }
}
