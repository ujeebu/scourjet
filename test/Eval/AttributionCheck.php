<?php
namespace App\Test\Eval;

/**
 * The regression check of the attribution rules (full tier): every frozen dataset measured
 * offline (AttributionEval) on its saved pages, never fetching one. Metrics:
 *
 * - attribution.false_removals (lower): cells of the reviewed keep list
 *   (test/regression/attribution-keep.json) that would not stay;
 * - attribution.cells_changed, attribution.rows_cut, attribution.tagged_shared,
 *   attribution.tagged_practice (both ways): any move is a change to review;
 * - attribution.pages_judged (higher): fewer pages would quietly measure less.
 */
final class AttributionCheck
{
    /** @return array{metrics: array<string, array{value:int, better:string, tolerance:int}>, details: array<string,mixed>} */
    public static function run(string $root): array
    {
        $tmp = sys_get_temp_dir() . '/sj_regression_attribution_' . getmypid();
        try {
            $keep = AttributionEval::keepList($root);
            $t = ['false_removals' => 0, 'cells_changed' => 0, 'rows_cut' => 0, 'tagged_shared' => 0, 'tagged_practice' => 0, 'pages_judged' => 0];
            $details = [];
            foreach (AttributionEval::datasets($root, $tmp) as $s) {
                $ds = $s['dataset'];
                $m = AttributionEval::measure($ds, $s['rows'], $s['copies'], $keep[$ds->id] ?? []);
                $judged = 0;
                foreach (AttributionEval::urls($s['rows']) as $u) { if (($s['copies'])($u) !== []) { $judged++; } }
                $t['false_removals'] += count($m['false_removals']);
                $t['cells_changed'] += $m['changed'];
                $t['rows_cut'] += $m['cut'];
                $t['tagged_shared'] += $m['tagged'];
                $t['tagged_practice'] += $m['practice'];
                $t['pages_judged'] += $judged;
                $details[$ds->id] = ['name' => $ds->name, 'pages_judged' => $judged, 'changed' => $m['changed'], 'cut' => $m['cut'], 'tagged' => $m['tagged'], 'practice' => $m['practice'],
                    'by_pattern' => $m['by_pattern'], 'false_removals' => $m['false_removals'], 'cells' => array_slice($m['cells'], 0, 10, true)];
            }
        } finally {
            PublicSets::removeTree($tmp);
        }
        $metric = static fn(int $v, string $better): array => ['value' => $v, 'better' => $better, 'tolerance' => 0];
        return ['metrics' => [
            'attribution.false_removals' => $metric($t['false_removals'], 'lower'),
            'attribution.cells_changed' => $metric($t['cells_changed'], 'both'),
            'attribution.rows_cut' => $metric($t['rows_cut'], 'both'),
            'attribution.tagged_shared' => $metric($t['tagged_shared'], 'both'),
            'attribution.tagged_practice' => $metric($t['tagged_practice'], 'both'),
            'attribution.pages_judged' => $metric($t['pages_judged'], 'higher'),
        ], 'details' => ['datasets' => $details]];
    }

    /** The report's section: per dataset, what the rules change, and every false removal. */
    public static function section(array $details): string
    {
        $md = "## Attribution rules on the saved datasets\n\n| dataset | pages judged | cells changed | rows cut | tagged shared | practice | false removals |\n|---|---|---|---|---|---|---|\n";
        foreach ((array) ($details['datasets'] ?? []) as $id => $d) {
            $md .= sprintf("| %s %s | %d | %d | %d | %d | %d | %d |\n", $id, mb_substr((string) $d['name'], 0, 40), $d['pages_judged'], $d['changed'], $d['cut'], $d['tagged'], $d['practice'] ?? 0, count($d['false_removals']));
        }
        foreach ((array) ($details['datasets'] ?? []) as $id => $d) {
            foreach ((array) $d['cells'] as $cell => $c) {
                $md .= sprintf("- %s %s [%s, %s] %s: %s -> %s\n", $id, $cell, $c['reason'], $c['host'], $c['entity'], $c['from'], $c['to']);
            }
            foreach ((array) $d['false_removals'] as $cell) { $md .= "- **false removal** $id $cell\n"; }
        }
        return $md . "\n";
    }
}
