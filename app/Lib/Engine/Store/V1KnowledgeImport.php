<?php

declare(strict_types=1);

namespace App\Lib\Engine\Store;

use App\Lib\Clock;
use PDO;

/**
 * Brings what v1 learned per site (storage/scourjet/knowledge/rules.json, read only) into the
 * knowledge store. Idempotent: host facts are replaced, extractors upserted by layout key, and the
 * source rows marked source_type 'v1' recomputed from v1's figures, so a second run changes nothing.
 *
 * Not imported: productive_terms, productive_subjects, search_types, tools, layout-level facts.
 */
final class V1KnowledgeImport
{
    public const SOURCE_TYPE = 'v1';
    public const NOT_IMPORTED = ['productive_terms', 'productive_subjects', 'search_types', 'tools', 'layout facts'];

    private const MAX_KIND = 120;
    private const MAX_KEY = 255;

    /** @return array{hosts: int, extractors: int, source_rows: int, skipped: int} */
    public static function run(string $rulesJsonPath, KnowledgeStore $k, bool $dryRun = false): array
    {
        $raw = is_file($rulesJsonPath) ? file_get_contents($rulesJsonPath) : false;
        $all = $raw === false ? null : json_decode($raw, true);
        if (!is_array($all) || !is_array($all['hosts'] ?? null)) {
            throw new \RuntimeException('cannot read v1 knowledge (not JSON, or no hosts) at ' . $rulesJsonPath);
        }
        $now = Clock::now();
        $skipped = 0;
        $facts = $extractors = $stats = [];

        foreach ((array) ($all['hosts'] ?? []) as $host => $h) {
            $host = (string) $host;
            if (!is_array($h) || strlen($host) > self::MAX_KEY) {
                $skipped++;
                continue;
            }
            if (is_array($h['facts'] ?? null) && $h['facts'] !== []) {
                $facts[$host] = $h['facts'];
            }
            foreach ((array) ($h['layouts'] ?? []) as $layout => $l) {
                foreach ((array) (is_array($l) ? ($l['recipes'] ?? []) : []) as $mode => $rule) {
                    $key = $host . '|' . $layout . '|' . $mode;
                    $meta = is_array($rule) && is_array($rule['meta'] ?? null) ? $rule['meta'] : [];
                    $expired = (int) ($meta['expires_at'] ?? 0) < $now || !empty($meta['dropped_at']);
                    if (!is_array($rule) || $expired || strlen($key) > self::MAX_KEY) {
                        $skipped++;
                        continue;
                    }
                    $extractors[$key] = [
                        'host' => $host,
                        'program' => $rule,
                        'score' => (float) ($meta['confidence'] ?? 0),
                        'checked_at' => (int) ($meta['last_verified'] ?? 0),
                    ];
                }
            }
        }

        foreach ((array) ($all['productive'] ?? []) as $kind => $byHost) {
            foreach ((array) $byHost as $host => $entries) {
                if (!is_array($entries) || strlen((string) $kind) > self::MAX_KIND || strlen((string) $host) > self::MAX_KEY) {
                    $skipped++;
                    continue;
                }
                $row = ['kind' => (string) $kind, 'place' => '', 'lang' => '', 'source_type' => self::SOURCE_TYPE, 'host' => (string) $host,
                    'rows_found' => 0, 'rows_verified' => 0];
                foreach ($entries as $e) {
                    if (!is_array($e)) {
                        throw new \RuntimeException('malformed v1 knowledge: productive entry of ' . $kind . ' on ' . $host . ' is not an object');
                    }
                    $row['rows_found'] += (int) ($e['rows'] ?? 0);
                    $row['rows_verified'] += (int) ($e['confirmed'] ?? 0);
                    foreach (['searches', 'pages', 'credits'] as $c) {
                        $row[$c] = ($row[$c] ?? 0) + (int) ($e[$c] ?? 0);
                    }
                    $row['ai_usd'] = ($row['ai_usd'] ?? 0) + (float) ($e['ai_usd'] ?? 0);
                }
                $stats[] = $row;
            }
        }

        if (!$dryRun) {
            $db = $k->connection();
            $db->beginTransaction();
            try {
                foreach ($facts as $host => $f) {
                    $k->putHostFacts((string) $host, $f);
                }
                foreach ($extractors as $key => $x) {
                    $k->putExtractor((string) $key, $x['host'], $x['program'], $x['score'], $x['checked_at']);
                }
                $db->prepare('DELETE FROM source_stats WHERE source_type = ?')->execute([self::SOURCE_TYPE]);
                foreach ($stats as $row) {
                    $k->addSourceStats($row);
                }
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        }

        return ['hosts' => count($facts), 'extractors' => count($extractors), 'source_rows' => count($stats), 'skipped' => $skipped];
    }
}
