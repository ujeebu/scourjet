<?php
namespace App\Test\Eval\Replay;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Read\Traceability;
use App\Test\Eval\Run3Pairs;

/**
 * A run's scorecard, for bin/replay-run.php's diff: rows kept and cut, the fill of each column,
 * the values kept unverified (their page did not show them), rows merged across hosts, and the
 * passes' new rows, merges, gap-fill fills, pages and credits.
 */
final class Scorecard
{
    /**
     * @param list<DatasetRow> $rows every row, cut ones included
     * @param list<array{name:string}> $schema
     * @param list<array<string,mixed>> $summaries the passes' run summaries
     * @param array{pages?: int, credits?: float} $instead what to report instead of the passes' own
     *        count (a replay: pages read from saved copies counted, credits estimated)
     * @return array<string, mixed>
     */
    public static function of(array $rows, array $schema, array $summaries, array $instead = []): array
    {
        $kept = array_values(array_filter($rows, static fn(DatasetRow $r): bool => $r->reviewState !== 'cut'));
        $fill = [];
        foreach ($schema as $f) { $fill[(string) $f['name']] = 0; }
        $unverified = 0;
        $multi = 0;
        foreach ($kept as $r) {
            foreach (array_keys($fill) as $name) {
                $v = $r->fields[$name] ?? null;
                if ($v !== null && $v !== [] && !(is_string($v) && trim($v) === '')) { $fill[$name]++; }
            }
            foreach ($r->fieldSources as $seen) {
                foreach ((array) $seen as $e) {
                    if (is_array($e) && in_array(Traceability::FLAG, (array) ($e['flags'] ?? []), true)) { $unverified++; }
                }
            }
            $hosts = [];
            foreach (array_merge([$r->source], $r->sources) as $s) {
                $h = is_array($s) ? Run3Pairs::hostOf($s) : '';
                if ($h !== '') { $hosts[$h] = true; }
            }
            if (count($hosts) > 1) { $multi++; }
        }
        $sum = static fn(string $k): int => (int) array_sum(array_map(static fn(array $s): float => (float) ($s[$k] ?? 0), $summaries));
        $last = $summaries === [] ? [] : $summaries[count($summaries) - 1];
        return [
            'rows' => count($kept),
            'cut' => count($rows) - count($kept),
            'fill' => $fill,
            'unverified_values' => $unverified,
            'multi_host_rows' => $multi,
            'passes' => count($summaries),
            'new_rows' => $sum('newRows'),
            'merged' => $sum('merged'),
            'filled' => $sum('filled'),
            'pages' => (int) ($instead['pages'] ?? $sum('pages')),
            'detail_pages' => $sum('detailPages'),
            'credits' => isset($instead['credits']) ? round((float) $instead['credits'], 1) : (float) $sum('credits'),
            'stop' => (string) ($last['stopReason'] ?? ''),
        ];
    }

    /**
     * Each metric of two scorecards side by side (fill per column as fill.<column>).
     *
     * @return list<array{metric:string, original:mixed, replay:mixed, delta:string}>
     */
    public static function diff(array $original, array $replay): array
    {
        $flat = static function (array $s): array {
            $out = [];
            foreach ($s as $k => $v) {
                if (is_array($v)) { foreach ($v as $kk => $vv) { $out["$k.$kk"] = $vv; } } else { $out[$k] = $v; }
            }
            return $out;
        };
        $a = $flat($original);
        $b = $flat($replay);
        $out = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
            $x = $a[$k] ?? null;
            $y = $b[$k] ?? null;
            $delta = is_numeric($x) && is_numeric($y) ? (($d = $y - $x) == 0 ? '=' : sprintf('%+g', $d)) : ($x === $y ? '=' : 'changed');
            $out[] = ['metric' => (string) $k, 'original' => $x, 'replay' => $y, 'delta' => $delta];
        }
        return $out;
    }

    /** The diff as a plain table. */
    public static function table(array $original, array $replay): string
    {
        $rows = self::diff($original, $replay);
        $w = max(array_map(static fn(array $r): int => strlen($r['metric']), $rows)) + 2;
        $out = str_pad('metric', $w) . str_pad('original', 14) . str_pad('replay', 14) . "delta\n";
        foreach ($rows as $r) {
            $out .= str_pad($r['metric'], $w) . str_pad(self::cell($r['original']), 14) . str_pad(self::cell($r['replay']), 14) . $r['delta'] . "\n";
        }
        return $out;
    }

    private static function cell(mixed $v): string
    {
        return match (true) {
            $v === null => '-',
            is_float($v) => (string) round($v, 1),
            is_bool($v) => $v ? 'yes' : 'no',
            default => (string) $v,
        };
    }
}
