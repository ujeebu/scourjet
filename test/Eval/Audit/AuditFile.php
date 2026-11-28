<?php
namespace App\Test\Eval\Audit;

/**
 * The audit's files under storage/benchmarks/audit/<datasetId>/ (git-ignored): audit.json (the
 * sampled cells with their snippets and pre-checks, self-contained for a labelling page) and
 * labels.json (the operator's verdict per cell id).
 */
final class AuditFile
{
    /** audit.json stays small enough for a labelling page to load whole. */
    public const MAX_BYTES = 2 * 1024 * 1024;

    public static function dir(string $root, string $datasetId): string
    {
        return "$root/storage/benchmarks/audit/$datasetId";
    }

    public static function path(string $root, string $datasetId): string
    {
        return self::dir($root, $datasetId) . '/audit.json';
    }

    public static function read(string $file): array
    {
        $a = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($a) || !is_array($a['items'] ?? null)) { throw new \RuntimeException("no audit in $file (bin/audit-sample.php draws one)"); }
        return $a;
    }

    /** Written whole, then moved into place; refused over MAX_BYTES. */
    public static function write(string $file, array $audit): void
    {
        $json = json_encode($audit, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION) . "\n";
        if (strlen($json) > self::MAX_BYTES) {
            throw new \RuntimeException(sprintf('audit.json would be %.1f MB, over the %d MB a labelling page loads: draw fewer cells', strlen($json) / 1048576, self::MAX_BYTES / 1048576));
        }
        @mkdir(dirname($file), 0777, true);
        file_put_contents("$file.tmp", $json);
        rename("$file.tmp", $file);
    }

    /**
     * Labels keyed by cell id, from labels.json ({labels: {...}} or the map itself).
     *
     * @return array<string, string>
     */
    public static function labels(string $file): array
    {
        $l = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($l)) { return []; }
        return array_map('strval', (array) ($l['labels'] ?? $l));
    }

    /**
     * How many cells per column, fill path, host and column × path.
     *
     * @param list<array> $cells
     * @return array{total: int, by_column: array<string,int>, by_path: array<string,int>, by_host: array<string,int>, by_column_path: array<string,int>}
     */
    public static function composition(array $cells): array
    {
        $out = ['total' => count($cells), 'by_column' => [], 'by_path' => [], 'by_host' => [], 'by_column_path' => []];
        foreach ($cells as $c) {
            $out['by_column'][$c['column']] = ($out['by_column'][$c['column']] ?? 0) + 1;
            $out['by_path'][$c['path']] = ($out['by_path'][$c['path']] ?? 0) + 1;
            $out['by_host'][$c['host'] ?: '?'] = ($out['by_host'][$c['host'] ?: '?'] ?? 0) + 1;
            $k = $c['column'] . ' × ' . $c['path'];
            $out['by_column_path'][$k] = ($out['by_column_path'][$k] ?? 0) + 1;
        }
        foreach (['by_column', 'by_path', 'by_column_path'] as $k) { ksort($out[$k]); }
        arsort($out['by_host']);
        return $out;
    }

    /**
     * Command-line arguments: positionals in `_`, `--name value` or `--name=value` for $valued,
     * bare `--name` for $flags.
     *
     * @param list<string> $argv
     * @param list<string> $valued
     * @param list<string> $flags
     * @return array<string, mixed>
     */
    public static function args(array $argv, array $valued, array $flags = []): array
    {
        $out = ['_' => []];
        for ($i = 1; $i < count($argv); $i++) {
            $a = $argv[$i];
            if (!str_starts_with($a, '--')) { $out['_'][] = $a; continue; }
            [$name, $value] = array_pad(explode('=', substr($a, 2), 2), 2, null);
            if (in_array($name, $flags, true)) { $out[$name] = true; continue; }
            if (!in_array($name, $valued, true)) { throw new \InvalidArgumentException("unknown option --$name"); }
            $out[$name] = $value ?? ($argv[++$i] ?? '');
        }
        return $out;
    }
}
