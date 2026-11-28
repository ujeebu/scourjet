<?php
namespace App\Test\Eval;

/**
 * The regression check of the learned recipes (full tier): RecipeEval on a /tmp copy of run 3's
 * snapshot, its saved detail pages and its stored rows standing in for the reading LLM. Metrics:
 *
 * - recipes.held_out_precision (higher), recipes.held_out_wrong (lower): the recipes' values on
 *   the held-out pages against the stored values;
 * - recipes.llm_calls_saved (higher), recipes.spot_mismatched (lower): a live pass with spot
 *   checks every tenth recipe page;
 * - recipes.induced, recipes.layouts (both ways): any move is a change to review;
 * - recipes.record_pages (higher): fewer pages would quietly measure less.
 */
final class RecipeCheck
{
    /** @return array{metrics: array<string, array{value: int|float|null, better: string, tolerance: int}>, details: array<string,mixed>} */
    public static function run(string $root): array
    {
        $tmp = sys_get_temp_dir() . '/sj_regression_recipes_' . getmypid();
        try {
            $storage = Run3Snapshot::ensure("$root/storage/benchmarks/scourjet-run3", "$root/storage/scourjet")->copyTo($tmp);
            $in = RecipeEval::load($storage, Run3Snapshot::DATASET);
        } finally {
            PublicSets::removeTree($tmp);
        }
        $m = RecipeEval::measure($in['schema'], $in['pages'], $in['reads']);
        $metric = static fn(int|float|null $v, string $better): array => ['value' => $v, 'better' => $better, 'tolerance' => 0];
        return ['metrics' => [
            'recipes.held_out_precision' => $metric($m['held_out']['precision'], 'higher'),
            'recipes.held_out_wrong' => $metric($m['held_out']['wrong'], 'lower'),
            'recipes.llm_calls_saved' => $metric($m['live']['llm_calls_saved'], 'higher'),
            'recipes.spot_mismatched' => $metric($m['live']['spot_mismatched'], 'lower'),
            'recipes.induced' => $metric($m['induced'], 'both'),
            'recipes.layouts' => $metric($m['layouts'], 'both'),
            'recipes.record_pages' => $metric($m['record_pages'], 'higher'),
        ], 'details' => $m];
    }

    /** The report's section: the totals, and per layout its pages, the pages its recipe read and how many of its values agree. */
    public static function section(array $d): string
    {
        $h = (array) ($d['held_out'] ?? []);
        $l = (array) ($d['live'] ?? []);
        $md = "## Learned recipes on run 3's saved detail pages\n\n"
            . sprintf("%d detail pages, %d layouts with more than the learning pages, %d recipes induced.\n\n", $d['record_pages'] ?? 0, $d['layouts'] ?? 0, $d['induced'] ?? 0)
            . sprintf("Held out: %d pages read by a recipe, %d values, %d agree with the stored value, %d wrong (precision %s, recall %s).\n\n",
                $h['compared_pages'] ?? 0, $h['recipe_values'] ?? 0, $h['agreeing'] ?? 0, $h['wrong'] ?? 0, var_export($h['precision'] ?? null, true), var_export($h['recall'] ?? null, true))
            . sprintf("Live (spot check every 10th): %d LLM calls, %d saved, %d spot checks, %d mismatched.\n\n", $l['llm_calls'] ?? 0, $l['llm_calls_saved'] ?? 0, $l['spot_checks'] ?? 0, $l['spot_mismatched'] ?? 0)
            . "| layout | pages | recipe pages | recipe values | agreeing |\n|---|---|---|---|---|\n";
        foreach ((array) ($d['by_layout'] ?? []) as $layout => $r) {
            if (($r['pages'] ?? 0) > 1) {
                $md .= sprintf("| %s | %d | %d | %d | %d |\n", $layout, $r['pages'], $r['recipe_pages'], $r['recipe_values'], $r['agreeing']);
            }
        }
        return $md . "\n";
    }
}
