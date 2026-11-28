<?php
namespace App\Test\Eval\Audit;

/**
 * Scores an audit (bin/audit-score.php, and the regression suite's `audit` check): the
 * operator's verdict per cell (correct, wrong-value, wrong-entity, wrong-column, unsure) gives
 * the precision of the values kept, per column, fill path and host, each with its Wilson 95%
 * interval; and how well the LLM's pre-check agrees with the operator, so a later audit can lean
 * on it where it agrees well.
 *
 * Unsure cells and cells with no label count nowhere. A wrong value is worse than a missing
 * one: precision is what is gated.
 *
 * values() scores the labelled cells against the values a version of the engine keeps (the
 * stored rows, or a replay's): a labelled cell whose value it still keeps counts as labelled; a
 * value it no longer keeps counts nowhere (dropped: not wrong, and no longer right either); a
 * different value is unlabelled.
 */
final class AuditScore
{
    public const LABELS = ['correct', 'wrong-value', 'wrong-entity', 'wrong-column', 'unsure'];
    /** The operator's label each pre-check verdict stands for. */
    public const PRECHECK_AS = ['yes' => 'correct', 'no-wrong-value' => 'wrong-value', 'no-wrong-entity' => 'wrong-entity',
        'no-wrong-column' => 'wrong-column'];
    private const Z = 1.959964;

    /**
     * @param list<array{cell: array, precheck: ?array}> $items audit.json's items
     * @param array<string, string> $labels cell id => label
     */
    public static function score(array $items, array $labels): array
    {
        $groups = ['overall' => [], 'by_column' => [], 'by_path' => [], 'by_host' => [], 'by_column_path' => []];
        $counts = array_fill_keys(self::LABELS, 0);
        $wrong = [];
        foreach ($items as $it) {
            $c = $it['cell'];
            $label = $labels[$c['id']] ?? null;
            if (!in_array($label, self::LABELS, true)) { continue; }
            $counts[$label]++;
            if ($label === 'unsure') { continue; }
            $ok = $label === 'correct';
            foreach (['overall' => 'all', 'by_column' => $c['column'], 'by_path' => $c['path'], 'by_host' => $c['host'] ?: '?',
                'by_column_path' => $c['column'] . ' × ' . $c['path']] as $g => $key) {
                $groups[$g][$key] ??= ['correct' => 0, 'wrong' => 0];
                $groups[$g][$key][$ok ? 'correct' : 'wrong']++;
            }
            if (!$ok) {
                $wrong[] = ['id' => $c['id'], 'label' => $label, 'column' => $c['column'], 'path' => $c['path'], 'host' => $c['host'],
                    'entity' => $c['entity'], 'value' => $c['value'], 'precheck' => $it['precheck']['verdict'] ?? null];
            }
        }
        $out = ['labels' => $counts, 'labelled' => array_sum($counts)];
        foreach ($groups as $g => $list) {
            ksort($list);
            $out[$g] = array_map(static fn(array $n): array => $n + self::precision($n['correct'], $n['wrong']), $list);
        }
        $out['overall'] = $out['overall']['all'] ?? ['correct' => 0, 'wrong' => 0] + self::precision(0, 0);
        return $out + ['wrong' => $wrong, 'precheck' => self::agreement($items, $labels)];
    }

    /**
     * Precision with its Wilson 95% interval; null when nothing was judged.
     *
     * @return array{precision: ?float, low: ?float, high: ?float, n: int}
     */
    public static function precision(int $correct, int $wrong): array
    {
        $n = $correct + $wrong;
        if ($n === 0) { return ['precision' => null, 'low' => null, 'high' => null, 'n' => 0]; }
        [$low, $high] = self::wilson($correct, $n);
        return ['precision' => $correct / $n, 'low' => $low, 'high' => $high, 'n' => $n];
    }

    /** @return array{0: float, 1: float} the Wilson score interval at 95% for $k successes in $n */
    public static function wilson(int $k, int $n): array
    {
        $p = $k / $n;
        $z2 = self::Z * self::Z;
        $den = 1 + $z2 / $n;
        $center = ($p + $z2 / (2 * $n)) / $den;
        $half = self::Z * sqrt($p * (1 - $p) / $n + $z2 / (4 * $n * $n)) / $den;
        return [max(0.0, $center - $half), min(1.0, $center + $half)];
    }

    /**
     * The pre-check against the operator, on the cells both judged (operator unsure and pre-check
     * cant-tell aside): the verdicts that agree exactly; right/wrong agreement; of the cells the
     * pre-check passed, the share the operator found correct (how far a `yes` can be trusted);
     * of the cells the operator found wrong, the share the pre-check flagged. Per column too.
     * The pre-check's cant-tell cells are counted apart, on cells the operator found correct and wrong.
     */
    public static function agreement(array $items, array $labels): array
    {
        $all = ['overall' => self::emptyAgreement(), 'by_column' => []];
        $cantTell = ['on_correct' => 0, 'on_wrong' => 0];
        foreach ($items as $it) {
            $label = $labels[$it['cell']['id']] ?? null;
            $v = $it['precheck']['verdict'] ?? null;
            if (!in_array($label, self::LABELS, true) || $label === 'unsure' || $v === null) { continue; }
            if (!isset(self::PRECHECK_AS[$v])) { $cantTell[$label === 'correct' ? 'on_correct' : 'on_wrong']++; continue; }
            $col = $it['cell']['column'];
            $all['by_column'][$col] = self::tally($all['by_column'][$col] ?? self::emptyAgreement(), $v, $label);
            $all['overall'] = self::tally($all['overall'], $v, $label);
        }
        $finish = static function (array $a): array {
            $m = $a['confusion'];
            $rate = static fn(int $k, int $n): ?float => $n > 0 ? $k / $n : null;
            return $a + [
                'exact_agreement' => $rate($a['exact'], $a['n']),
                'binary_agreement' => $rate($m['yes/correct'] + $m['no/wrong'], $a['n']),
                'yes_precision' => $rate($m['yes/correct'], $m['yes/correct'] + $m['yes/wrong']),
                'wrong_flagged' => $rate($m['no/wrong'], $m['no/wrong'] + $m['yes/wrong']),
            ];
        };
        ksort($all['by_column']);
        return ['overall' => $finish($all['overall']), 'by_column' => array_map($finish, $all['by_column']), 'cant_tell' => $cantTell];
    }

    private static function tally(array $a, string $verdict, string $label): array
    {
        $a['n']++;
        $a['exact'] += self::PRECHECK_AS[$verdict] === $label ? 1 : 0;
        $a['confusion'][($verdict === 'yes' ? 'yes' : 'no') . '/' . ($label === 'correct' ? 'correct' : 'wrong')]++;
        return $a;
    }

    private static function emptyAgreement(): array
    {
        return ['n' => 0, 'exact' => 0, 'confusion' => ['yes/correct' => 0, 'yes/wrong' => 0, 'no/correct' => 0, 'no/wrong' => 0]];
    }

    /**
     * The labelled cells against the values an engine version keeps: per column, the precision
     * of the labelled values it still keeps, and how many it keeps, dropped or changed. For a
     * replay to call with its own rows' values; the regression suite calls it with the stored ones.
     *
     * @param callable(array $cell): ?string $valueOf the value the version keeps for the cell's entity and column, or null
     * @return array{by_column: array<string, array>, overall: array}
     */
    public static function values(array $items, array $labels, callable $valueOf): array
    {
        $by = [];
        $all = ['correct' => 0, 'wrong' => 0, 'dropped' => 0, 'changed' => 0];
        foreach ($items as $it) {
            $c = $it['cell'];
            $label = $labels[$c['id']] ?? null;
            if (!in_array($label, self::LABELS, true) || $label === 'unsure') { continue; }
            $by[$c['column']] ??= ['correct' => 0, 'wrong' => 0, 'dropped' => 0, 'changed' => 0];
            $now = $valueOf($c);
            $k = match (true) {
                $now === null || trim($now) === '' => 'dropped',
                trim($now) !== $c['value'] => 'changed',
                $label === 'correct' => 'correct',
                default => 'wrong',
            };
            $by[$c['column']][$k]++;
            $all[$k]++;
        }
        ksort($by);
        $with = static fn(array $n): array => $n + self::precision($n['correct'], $n['wrong']);
        return ['by_column' => array_map($with, $by), 'overall' => $with($all)];
    }
}
