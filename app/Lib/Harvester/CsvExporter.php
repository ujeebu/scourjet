<?php
namespace App\Lib\Harvester;

use App\DataStores\RowDataStore;

final class CsvExporter
{
    /** The UTF-8 byte-order mark a CSV starts with: Excel then reads it as UTF-8 (accents, Arabic, Japanese), not the local code page. */
    public const BOM = "\xEF\xBB\xBF";

    /**
     * @param list<array{id:mixed,data:array<string,mixed>}> $rows
     * @param list<string> $columns
     */
    public static function write(string $path, array $rows, array $columns): int
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fh = fopen($path, 'w');
        if ($fh === false) {
            throw new \RuntimeException("Cannot write CSV: $path");
        }
        fwrite($fh, self::BOM);
        fputcsv($fh, array_map([CellSafety::class, 'cell'], array_merge(['row_id'], $columns)), ',', '"', '');
        $n = 0;
        foreach ($rows as $row) {
            $data = $row['data'] ?? [];
            $line = [$row['id'] ?? ''];
            foreach ($columns as $col) {
                $line[] = $data[$col] ?? '';
            }
            fputcsv($fh, array_map(static fn($v) => is_string($v) ? CellSafety::cell($v) : $v, $line), ',', '"', '');
            $n++;
        }
        fclose($fh);
        return $n;
    }

    /**
     * Export a job's kept rows from the store. (DB path — verified by the live smoke.)
     *
     * @param list<string> $columns
     */
    public static function exportJob(string $job, string $path, array $columns, bool $includePartials = false): int
    {
        $ds = new RowDataStore();
        $found = $ds->find(['job' => $job], 0, 0, 'score', 'desc');
        $rows = [];
        foreach ($found as $r) {
            $status = (string) ($r['status'] ?? '');
            if ($status === 'excluded' || $status === 'rejected') {
                continue;
            }
            $missing = (string) ($r['missing_fields'] ?? '[]');
            if (!$includePartials && $missing !== '' && $missing !== '[]') {
                continue;
            }
            $data = json_decode((string) ($r['data'] ?? '{}'), true) ?: [];
            $rows[] = ['id' => $r['id'] ?? '', 'data' => $data];
        }
        return self::write($path, $rows, $columns);
    }
}
