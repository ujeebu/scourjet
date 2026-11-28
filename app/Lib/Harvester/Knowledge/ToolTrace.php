<?php
namespace App\Lib\Harvester\Knowledge;

use App\Lib\Harvester\Repository\File\AtomicFile;

/**
 * Each pass's tool trace, machine-readable, for the evaluation (bin/tool-eval.php) and offline
 * analysis (bin/tool-knowledge.php): one JSON line per pass in tool-trace.jsonl beside the rules
 * store (storage/scourjet/knowledge), with the pass's run id, its kind of row, what each tool
 * did and came to (Knowledge\ToolOutcomes::ofPass), and, with the tool policy on, its decisions and
 * their reasons (Discovery\ToolPolicy::trace). Counts and tool names only: no row, no value.
 *
 * Written on every pass, with the policy on or off, so a pass with it off is measured the same way.
 * The file keeps its newest lines under MAX_BYTES; a write that fails never fails the pass. A rules
 * store kept in memory (tests) keeps its trace in memory too.
 */
final class ToolTrace
{
    public const FILE = 'tool-trace.jsonl';
    public const MAX_BYTES = 4_000_000;

    /** @var array<string, list<array<string,mixed>>> traces of stores with no file, by store */
    private static array $memory = [];

    /** The trace file of a rules store (null: in memory). */
    public static function fileOf(RulesStore $rules): ?string
    {
        $f = $rules->file();
        return $f === null ? null : dirname($f) . '/' . self::FILE;
    }

    /** @param array<string,mixed> $line */
    public static function write(RulesStore $rules, array $line): void
    {
        $file = self::fileOf($rules);
        if ($file === null) {
            self::$memory[spl_object_hash($rules)][] = $line;
            return;
        }
        try {
            $json = json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if (!is_string($json)) { return; }
            $h = @fopen($file . '.lock', 'ce');
            if ($h === false || !flock($h, LOCK_EX)) { if ($h !== false) { fclose($h); } return; }
            try {
                $old = is_file($file) ? (string) file_get_contents($file) : '';
                if (strlen($old) + strlen($json) + 1 > self::MAX_BYTES) {
                    // Keep the newest lines: the oldest go first.
                    $old = substr($old, (int) (strlen($old) / 2));
                    $old = (string) substr($old, (int) strpos($old, "\n") + 1);
                }
                AtomicFile::write($file, $old . $json . "\n");
            } finally {
                flock($h, LOCK_UN);
                fclose($h);
            }
        } catch (\Throwable $e) {
            error_log('SJ tool trace not written: ' . $e->getMessage());
        }
    }

    /** Every pass's trace line, oldest first. @return list<array<string,mixed>> */
    public static function read(RulesStore $rules): array
    {
        $file = self::fileOf($rules);
        if ($file === null) { return self::$memory[spl_object_hash($rules)] ?? []; }
        return self::readFile($file);
    }

    /** @return list<array<string,mixed>> */
    public static function readFile(string $file): array
    {
        $out = [];
        foreach (is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $l) {
            $j = json_decode($l, true);
            if (is_array($j)) { $out[] = $j; }
        }
        return $out;
    }

    /** The trace of one run (null: none). */
    public static function ofRun(RulesStore $rules, string $runId): ?array
    {
        foreach (array_reverse(self::read($rules)) as $l) {
            if (($l['run'] ?? null) === $runId) { return $l; }
        }
        return null;
    }
}
