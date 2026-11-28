<?php
namespace App\Test\Eval;

/**
 * The regression suite's gate (bin/regression.php): the measured metrics of a tier against the
 * baselines kept in test/regression/baselines.json.
 *
 * A metric is a number with a direction (`higher` or `lower` is better, or `both`: a move either
 * way is a change to review) and a tolerance (how much worse it may get, in its own unit). A
 * metric worse than its baseline by more than the tolerance fails the run; one that is better is
 * reported, and becomes the new baseline only through an explicit update (update()), committed
 * and reviewed. A baseline the run did not measure fails too (a check that silently stopped
 * running is a regression); a metric with no baseline yet is reported as new.
 *
 * A null value (a rate with nothing to divide by) is worse than any number.
 */
final class Baselines
{
    public const OK = 'ok';
    public const WORSE = 'worse';
    public const BETTER = 'better';
    public const MISSING = 'missing';
    public const NEW = 'new';

    /**
     * @param array<string, array{value: float|int|null, better: string, tolerance: float|int}> $baseline
     * @param array<string, array{value: float|int|null, better: string, tolerance: float|int}> $measured
     * @return list<array{metric: string, baseline: float|int|null, now: float|int|null, tolerance: float|int, better: string, status: string}>
     *     in metric order
     */
    public static function compare(array $baseline, array $measured): array
    {
        $out = [];
        $names = array_unique(array_merge(array_keys($baseline), array_keys($measured)));
        sort($names);
        foreach ($names as $name) {
            $b = $baseline[$name] ?? null;
            $m = $measured[$name] ?? null;
            $better = (string) ($b['better'] ?? $m['better'] ?? 'higher');
            $tolerance = $b['tolerance'] ?? $m['tolerance'] ?? 0;
            $status = match (true) {
                $b === null => self::NEW,
                $m === null => self::MISSING,
                default => self::judge($b['value'], $m['value'], $better, (float) $tolerance),
            };
            $out[] = ['metric' => $name, 'baseline' => $b['value'] ?? null, 'now' => $m['value'] ?? null,
                'tolerance' => $tolerance, 'better' => $better, 'status' => $status];
        }
        return $out;
    }

    /** The run fails: a metric got worse beyond its tolerance, or a baseline went unmeasured. */
    public static function failed(array $comparison): bool
    {
        return self::regressions($comparison) !== [];
    }

    /** @return list<string> the metrics worse than their baseline beyond the tolerance, or not measured */
    public static function regressions(array $comparison): array
    {
        $out = [];
        foreach ($comparison as $c) {
            if ($c['status'] === self::WORSE || $c['status'] === self::MISSING) { $out[] = $c['metric']; }
        }
        return $out;
    }

    /**
     * The baselines with the measured values in place of the old ones, with the check's direction
     * and the tolerance kept when it had a baseline. Baselines the run did not measure are kept.
     */
    public static function update(array $baseline, array $measured): array
    {
        foreach ($measured as $name => $m) {
            $old = $baseline[$name] ?? [];
            // The direction is the check's (code); the tolerance is the reviewed one, once there is one.
            $baseline[$name] = ['value' => $m['value'], 'better' => $m['better'], 'tolerance' => $old['tolerance'] ?? $m['tolerance']];
        }
        ksort($baseline);
        return $baseline;
    }

    private static function judge(float|int|null $base, float|int|null $now, string $better, float $tolerance): string
    {
        if ($base === null && $now === null) { return self::OK; }
        if ($now === null) { return self::WORSE; }
        if ($base === null) { return self::BETTER; }
        if ($better === 'both') {
            // Neither way is better (a row count: fewer can be a lost source, more a lost merge).
            return round(abs($now - $base), 9) > $tolerance ? self::WORSE : self::OK;
        }
        // How much worse, in the metric's unit (negative: better). Rounded so float noise never counts.
        $worse = round($better === 'lower' ? $now - $base : $base - $now, 9);
        return match (true) {
            $worse > $tolerance => self::WORSE,
            $worse < 0 => self::BETTER,
            default => self::OK,
        };
    }
}
