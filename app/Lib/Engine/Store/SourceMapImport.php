<?php

declare(strict_types=1);

namespace App\Lib\Engine\Store;

use App\Lib\Clock;
use App\Lib\Engine\Memory\FileSourceMemory;
use App\Lib\Engine\Run\Family;
use PDO;

/**
 * Copies the file memory (FileSourceMemory: the install's knowledge/source-memory.json, and each hosted workspace's
 * knowledge/workspaces/<scope>/source-memory.json) into the source map (source_map), read-only on the files. A family the
 * map holds already is left as it is (its numbers may have grown since), so a second run changes nothing.
 */
final class SourceMapImport
{
    /** @return array{files: int, families: int, kept: int, skipped: int} kept: already in the map; skipped: not a family's numbers */
    public static function run(string $storageDir, PDO $db, bool $dryRun = false): array
    {
        $out = ['files' => 0, 'families' => 0, 'kept' => 0, 'skipped' => 0];
        $base = rtrim($storageDir, '/') . '/knowledge';
        $files = ['' => $base . '/' . FileSourceMemory::FILE];
        foreach (glob($base . '/workspaces/*/' . FileSourceMemory::FILE) ?: [] as $f) { $files[basename(dirname($f))] = $f; }
        $cols = ['scope', 'kind', 'place', 'lang', 'family', 'source_type', 'host', 'runs', 'steps', 'pages', 'settled', 'paid', 'rows_kept', 'value', 'cost',
            'judged', 'judged_wrong', 'left_count', 'left_at', 'seen_at', 'updated_at'];
        $insert = $db->prepare('INSERT INTO source_map (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')
            ON CONFLICT (scope, kind, place, lang, family) DO NOTHING');
        foreach ($files as $scope => $file) {
            if (!is_file($file)) { continue; }
            $data = json_decode((string) file_get_contents($file), true);
            if (!is_array($data)) { $out['skipped']++; continue; }
            $out['files']++;
            if (!$dryRun) { $db->beginTransaction(); }
            try {
                foreach ($data as $kind => $byScope) {
                    foreach ((array) $byScope as $where => $fams) {
                        [$place, $lang] = array_pad(explode('|', (string) $where, 2), 2, '');
                        foreach ((array) $fams as $fam => $n) {
                            if (!is_array($n) || (string) $fam === '' || !is_numeric($n['cost'] ?? null)) { $out['skipped']++; continue; }
                            $out['families']++;
                            if ($dryRun) { continue; }
                            $insert->execute([(string) $scope, mb_substr((string) $kind, 0, 160), mb_substr($place, 0, 120), mb_substr($lang, 0, 16), mb_substr((string) $fam, 0, 300),
                                Family::typeOfKey((string) $fam), str_starts_with((string) $fam, 'page:') || str_starts_with((string) $fam, 'site:') ? mb_substr(substr((string) $fam, 5), 0, 255) : '',
                                (int) ($n['runs'] ?? 0), (int) ($n['steps'] ?? 0), (int) ($n['pages'] ?? 0), (int) ($n['settled'] ?? 0), (int) ($n['paid'] ?? 0),
                                (int) ($n['rows'] ?? 0), isset($n['value']) ? (float) $n['value'] : null, (float) $n['cost'], (int) ($n['judged'] ?? 0),
                                (int) ($n['judged_wrong'] ?? 0), (int) ($n['left'] ?? 0), isset($n['left_at']) ? (string) $n['left_at'] : null,
                                (string) ($n['at'] ?? gmdate('Y-m-d', Clock::now())), Clock::now()]);
                            if ($insert->rowCount() === 0) { $out['kept']++; }
                        }
                    }
                }
                if (!$dryRun) { $db->commit(); }
            } catch (\Throwable $e) {
                if ($db->inTransaction()) { $db->rollBack(); }
                throw $e;
            }
        }
        return $out;
    }
}
