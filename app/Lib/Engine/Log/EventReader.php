<?php

declare(strict_types=1);

namespace App\Lib\Engine\Log;

/**
 * Reads the planning log of a storage (PlanningEvents): a month's lines, counted (per event type, per source, per tool), or
 * exported as JSON lines for training later, of one source and optionally one type. A day's file may be gzipped
 * (events-<day>.jsonl.gz); a torn line (a writer killed mid-line) is counted as bad and skipped. Read only: it never
 * changes the log.
 */
final class EventReader
{
    public function __construct(private readonly string $storageDir) {}

    public static function validMonth(string $month): bool
    {
        return preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/', $month) === 1;
    }

    /** @return list<string> the month's day files, oldest first */
    public function files(string $month): array
    {
        if (!self::validMonth($month)) { return []; }
        $dir = PlanningEvents::dirIn($this->storageDir) . '/' . $month;
        $gz = glob($dir . '/events-*.jsonl.gz') ?: [];
        // A day being gzipped has both files for a moment: its .gz is whole once it exists (written, then renamed).
        $plain = array_filter(glob($dir . '/events-*.jsonl') ?: [], static fn(string $f): bool => !is_file($f . '.gz'));
        $files = [...$plain, ...$gz];
        usort($files, static fn(string $a, string $b): int => strcmp(basename($a), basename($b)));
        return array_values($files);
    }

    /**
     * Each line of the month, decoded (null for a line that is not a log line).
     *
     * @return \Generator<int, ?array<string, mixed>>
     */
    public function lines(string $month): \Generator
    {
        foreach ($this->files($month) as $f) {
            $h = str_ends_with($f, '.gz') ? @gzopen($f, 'rb') : @fopen($f, 'rb');
            if ($h === false) { continue; }
            try {
                while (($raw = str_ends_with($f, '.gz') ? gzgets($h) : fgets($h)) !== false) {
                    $raw = trim($raw);
                    if ($raw === '') { continue; }
                    $l = json_decode($raw, true);
                    yield is_array($l) && isset($l['type'], $l['source']) ? $l : null;
                }
            } finally {
                str_ends_with($f, '.gz') ? gzclose($h) : fclose($h);
            }
        }
    }

    /**
     * The month's lines counted: in all, per type, per source, per type and source, the actions run per tool and the actions
     * planned per tool, and the lines that could not be read.
     *
     * @return array{files: int, lines: int, bad: int, by_type: array<string, int>, by_source: array<string, int>,
     *   by_type_source: array<string, array<string, int>>, actions_by_tool: array<string, int>, planned_by_tool: array<string, int>,
     *   labels_by_type: array<string, int>}
     */
    public function stats(string $month): array
    {
        $out = ['files' => count($this->files($month)), 'lines' => 0, 'bad' => 0, 'by_type' => [], 'by_source' => [], 'by_type_source' => [],
            'actions_by_tool' => [], 'planned_by_tool' => [], 'labels_by_type' => []];
        foreach ($this->lines($month) as $l) {
            if ($l === null) { $out['bad']++; continue; }
            $out['lines']++;
            $type = (string) $l['type'];
            $source = (string) $l['source'];
            $out['by_type'][$type] = ($out['by_type'][$type] ?? 0) + 1;
            $out['by_source'][$source] = ($out['by_source'][$source] ?? 0) + 1;
            $out['by_type_source'][$type][$source] = ($out['by_type_source'][$type][$source] ?? 0) + 1;
            if ($type === 'action') {
                $tool = (string) ($l['tool'] ?? '');
                $out['actions_by_tool'][$tool] = ($out['actions_by_tool'][$tool] ?? 0) + 1;
            } elseif ($type === 'plan') {
                foreach ((array) ($l['actions'] ?? []) as $a) {
                    $tool = is_array($a) ? (string) ($a['tool'] ?? '') : '';
                    $out['planned_by_tool'][$tool] = ($out['planned_by_tool'][$tool] ?? 0) + 1;
                }
            } elseif ($type === 'label') {
                $t = (string) ($l['label_type'] ?? '');
                $out['labels_by_type'][$t] = ($out['labels_by_type'][$t] ?? 0) + 1;
            }
        }
        foreach (['by_type', 'by_source', 'actions_by_tool', 'planned_by_tool', 'labels_by_type'] as $k) { ksort($out[$k]); }
        ksort($out['by_type_source']);
        foreach ($out['by_type_source'] as &$bySource) { ksort($bySource); }
        unset($bySource);
        return $out;
    }

    /**
     * The month's lines of one source (and one type, when given) written to $out as JSON lines, as they are in the log.
     * Written whole: to a temporary file beside it, then renamed. Returns the lines written.
     */
    public function export(string $month, string $source, string $out, ?string $type = null): int
    {
        $tmp = $out . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $h = @fopen($tmp, 'xb');
        if ($h === false) { throw new \RuntimeException('cannot write ' . $tmp); }
        $n = 0;
        try {
            foreach ($this->lines($month) as $l) {
                if ($l === null || $l['source'] !== $source || ($type !== null && $l['type'] !== $type)) { continue; }
                $line = json_encode($l, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
                if (fwrite($h, $line) !== strlen($line)) { throw new \RuntimeException('cannot write ' . $tmp); }
                $n++;
            }
        } catch (\Throwable $e) {
            fclose($h);
            @unlink($tmp);
            throw $e;
        }
        fclose($h);
        if (!@rename($tmp, $out)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot write ' . $out);
        }
        return $n;
    }
}
