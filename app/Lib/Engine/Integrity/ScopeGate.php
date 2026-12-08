<?php

declare(strict_types=1);

namespace App\Lib\Engine\Integrity;

use App\Lib\Engine\Thresholds;

/**
 * R4: only a confident "out" backed by a quote is cut. Anything unsure, or never checked, stays in the table, partly
 * confirmed, with its reason (needs_check). No row is dropped silently.
 */
final class ScopeGate
{
    /**
     * @param list<string> $rowIds
     * @param array<string, ScopeVerdict> $verdicts
     * @param float|null $cutAt the confidence an "out" needs to be cut; null reads thresholds.json scope.cut_at
     * @return array{results: list<string>, cut: list<array{0: string, 1: string}>, needs_check: list<array{0: string, 1: string}>}
     */
    public static function sort(array $rowIds, array $verdicts, ?float $cutAt = null): array
    {
        $cutAt ??= (float) Thresholds::get('scope.cut_at');
        $out = ['results' => [], 'cut' => [], 'needs_check' => []];
        foreach ($rowIds as $id) {
            $v = $verdicts[$id] ?? null;
            if ($v === null) {
                $out['needs_check'][] = [$id, 'not checked'];
            } elseif ($v->verdict === 'in') {
                $out['results'][] = $id;
            } elseif ($v->verdict === 'out' && $v->confidence >= $cutAt) {
                if (trim($v->quote) === '') {
                    $out['needs_check'][] = [$id, 'no quote'];
                } else {
                    $out['cut'][] = [$id, $v->reason];
                }
            } else {
                $out['needs_check'][] = [$id, $v->reason];
            }
        }
        return $out;
    }
}
