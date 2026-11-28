<?php

declare(strict_types=1);

namespace App\Lib\Engine\Memory;

use App\Lib\Engine\Run\RowValue;

/**
 * The source memory's numbers, wherever they are kept (FileSourceMemory's JSON file, PgSourceMap's table): for one kind of
 * row, "place|language" => family => its numbers summed over runs (runs, steps, pages, settled, paid, kept rows, their
 * value, cost, how often and when it was left, the day it was last seen, and its judged sample rows: judged, and of them
 * judged_wrong). What the action model's priors and the deciding model's lines are read from, and how a pass's trace is
 * added, the same for both stores.
 */
final class SourceNumbers
{
    /**
     * Family => prior for a search at $here: this place and language first; the kind's other places and languages count
     * when this one has nothing for a family that means the same elsewhere (a search type, a site's own search, an answer
     * engine; never one host's pages).
     *
     * @param array<string, mixed> $byScope "place|language" => family => numbers
     * @return array<string, array{rows: float, cost: float, value: float}>
     */
    public static function priors(array $byScope, string $here): array
    {
        $out = [];
        foreach ((array) ($byScope[$here] ?? []) as $fam => $n) {
            if (is_array($n) && (float) ($n['cost'] ?? 0) > 0.0) { $out[(string) $fam] = self::prior($n); }
        }
        foreach ($byScope as $scope => $fams) {
            if ($scope === $here || !is_array($fams)) { continue; }
            foreach ($fams as $fam => $n) {
                if (isset($out[$fam]) || !is_array($n) || (float) ($n['cost'] ?? 0) <= 0.0 || !self::portable((string) $fam)) { continue; }
                $out[(string) $fam] = self::prior($n);
            }
        }
        return $out;
    }

    /**
     * Plain lines for the deciding model, this place and language first, then the cheapest a useful row.
     *
     * @param array<string, mixed> $byScope
     * @return list<string>
     */
    public static function lines(array $byScope, string $here, int $max): array
    {
        $rows = [];
        foreach ($byScope as $scope => $fams) {
            foreach ((array) $fams as $fam => $n) {
                if (!is_array($n) || (int) ($n['steps'] ?? 0) === 0) { continue; }
                $rows[] = ['fam' => (string) $fam, 'scope' => (string) $scope, 'here' => $scope === $here] + $n;
            }
        }
        usort($rows, static fn(array $a, array $b): int => [$b['here'], self::rate($b), $a['fam']] <=> [$a['here'], self::rate($a), $b['fam']]);
        $out = [];
        foreach (array_slice($rows, 0, $max) as $r) {
            [$place, $lang] = array_pad(explode('|', $r['scope'], 2), 2, '');
            $where = trim(($place !== '' ? $place : 'any place') . ($lang !== '' ? ', ' . $lang : ''));
            $kept = (int) ($r['rows'] ?? 0);
            // How full its rows were, when it was measured (an entry from before values were kept says nothing of it).
            $fill = isset($r['value']) && $kept > 0 ? sprintf('; its rows fill %d%% of the wanted columns', (int) round(100 * (float) $r['value'] / $kept)) : '';
            // What its judged samples showed, when it was checked (source_samples).
            $judged = (int) ($r['judged'] ?? 0);
            $sample = $judged > 0 ? sprintf('; %d of %d sampled rows were another kind', (int) ($r['judged_wrong'] ?? 0), $judged) : '';
            $out[] = sprintf('%s (%s): %d kept rows for %d credits over %d runs%s%s%s', $r['fam'], $where, $kept, (int) round((float) ($r['cost'] ?? 0)),
                (int) ($r['runs'] ?? 0), $fill, $sample, (int) ($r['left'] ?? 0) > 0 ? '; left as unproductive ' . (int) $r['left'] . 'x, last ' . (string) ($r['left_at'] ?? '') : '');
        }
        return $out;
    }

    /**
     * A family's numbers after one more pass: $n as kept, plus the pass's $f (a family of ActionLoop::trace), plus its judged
     * sample when one was checked ($sample: SourceSamples::trace's source), on day $today.
     *
     * @param array<string, mixed> $n @param array<string, mixed> $f @param ?array<string, mixed> $sample
     * @return array<string, mixed>
     */
    public static function added(array $n, array $f, string $today, ?array $sample = null): array
    {
        $n['runs'] = (int) ($n['runs'] ?? 0) + 1;
        foreach (['steps', 'pages', 'settled', 'paid'] as $k) { $n[$k] = (int) ($n[$k] ?? 0) + (int) ($f[$k] ?? 0); }
        // The rows' worth beside the rows (an entry from before values were kept: its rows at the default fill).
        $n['value'] = round(self::value($n) + (float) ($f['value'] ?? RowValue::unread((float) ($f['rows'] ?? 0))), 2);
        $n['rows'] = (int) ($n['rows'] ?? 0) + (int) ($f['rows'] ?? 0);
        $n['cost'] = round((float) ($n['cost'] ?? 0) + (float) ($f['cost'] ?? 0), 2);
        if (($f['left'] ?? null) !== null) {
            $n['left'] = (int) ($n['left'] ?? 0) + 1;
            $n['left_at'] = $today;
        }
        $answered = $sample !== null ? (int) ($sample['right'] ?? 0) + (int) ($sample['wrong'] ?? 0) + (int) ($sample['unsure'] ?? 0) : 0;
        if ($answered > 0) {
            $n['judged'] = (int) ($n['judged'] ?? 0) + $answered;
            $n['judged_wrong'] = (int) ($n['judged_wrong'] ?? 0) + (int) ($sample['wrong'] ?? 0);
        }
        $n['at'] = $today;
        return $n;
    }

    /** @param array<string, mixed> $trace @return array<string, array<string, mixed>> family => its judged sample in the trace */
    public static function samplesOf(array $trace): array
    {
        $out = [];
        foreach ((array) ($trace['samples']['sources'] ?? []) as $s) {
            if (is_array($s) && is_string($s['family'] ?? null)) { $out[$s['family']] = $s; }
        }
        return $out;
    }

    /**
     * A family's prior: its kept rows, cost and useful rows; a family whose judged samples showed rows of another kind is
     * worth the share of them that was right.
     *
     * @param array<string, mixed> $n @return array{rows: float, cost: float, value: float}
     */
    private static function prior(array $n): array
    {
        $judged = (int) ($n['judged'] ?? 0);
        $right = $judged > 0 ? max(0.0, 1.0 - (int) ($n['judged_wrong'] ?? 0) / $judged) : 1.0;
        return ['rows' => (float) ($n['rows'] ?? 0), 'cost' => (float) $n['cost'], 'value' => self::value($n) * $right];
    }

    /** A family's kept rows' worth: as recorded, else (an entry from before values were kept) each row at the default fill. */
    public static function value(array $n): float
    {
        return isset($n['value']) ? (float) $n['value'] : RowValue::unread((float) ($n['rows'] ?? 0));
    }

    /** A family that means the same in another place: a search type or a site's own search, not one host's pages. */
    private static function portable(string $fam): bool
    {
        return str_starts_with($fam, 'search:') || str_starts_with($fam, 'site:') || str_starts_with($fam, 'answer:');
    }

    /** Useful rows per credit: what the action model ranks by. */
    private static function rate(array $n): float
    {
        return (float) ($n['cost'] ?? 0) > 0 ? self::value($n) / (float) $n['cost'] : 0.0;
    }
}
