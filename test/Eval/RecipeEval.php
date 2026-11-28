<?php
namespace App\Test\Eval;

use App\Lib\Harvester\Knowledge\RulesStore;
use App\Lib\Harvester\Read\LayoutRecipes;
use App\Lib\Harvester\Read\SelectorRecipe;
use App\Lib\Harvester\Reveal\PageLayout;

/**
 * The learned recipes measured offline on a dataset's saved pages (LayoutRecipes, as the page
 * reader runs them), with the reading LLM's reads stood in for by what the stored rows kept from
 * each page: the values of every row whose field sources name the page. Only detail pages count:
 * saved HTML copies whose values belong to one row (a record read). Pages are taken per host and
 * layout in the order they were fetched.
 *
 * Two runs over the same pages:
 * - held out: the recipe learned on a layout's first pages reads every later page of it (no spot
 *   checks), and each value it gives is compared with the stored value of its field
 *   (SelectorRecipe::same): precision (its values that agree), recall (the stored values it
 *   gives too), wrong values (disagreeing, or a value where the store kept none);
 * - live: with spot checks every $spotEvery-th recipe page, as configured: the LLM calls saved
 *   (pages read by a recipe), the spot checks and their mismatches.
 *
 * Nothing is fetched, no LLM is called, and only the rules store in memory is written.
 */
final class RecipeEval
{
    /**
     * @param list<array{url: string, html: string, at: int}> $pages saved HTML copies
     * @param array<string, list<array<string,string>>> $reads url => the entries stored from it
     * @return array{layouts: int, record_pages: int, induced: int, held_out: array<string,int|float|null>, live: array<string,int>,
     *         by_layout: array<string, array<string,mixed>>}
     */
    public static function measure(array $schema, array $pages, array $reads, int $learnPages = 3, int $spotEvery = 10): array
    {
        usort($pages, static fn(array $a, array $b): int => [$a['at'], $a['url']] <=> [$b['at'], $b['url']]);
        $byLayout = [];
        foreach ($pages as $p) {
            if (count($reads[$p['url']] ?? []) === 1) {
                $byLayout[PageLayout::host($p['url']) . RulesStore::layoutOf($p['url'])][] = $p;
            }
        }
        ksort($byLayout);
        $types = \App\Lib\Harvester\Entity\SchemaFields::types($schema);

        $held = ['compared_pages' => 0, 'recipe_values' => 0, 'agreeing' => 0, 'wrong' => 0, 'stored_values' => 0, 'stored_given' => 0];
        $out = [];
        $induced = 0;
        $clock = static fn(): int => 1_700_000_000;
        // Held out: no spot check ever (K beyond any count), so every later page is read by the recipe.
        $static = new LayoutRecipes(new RulesStore(null), $learnPages, PHP_INT_MAX, 3, $clock);
        foreach ($byLayout as $layout => $ps) {
            $row = ['pages' => count($ps), 'recipe_pages' => 0, 'recipe_values' => 0, 'agreeing' => 0, 'rules' => null];
            foreach ($ps as $p) {
                $stored = $reads[$p['url']][0];
                $got = $static->read($p['url'], $p['html'], $schema, 'record');
                if ($got === null) {
                    $static->observe($p['url'], $p['html'], $schema, 'record', [$stored]);
                    continue;
                }
                $row['recipe_pages']++;
                $held['compared_pages']++;
                foreach ($types as $f => $type) {
                    $r = $got[0][$f] ?? null;
                    $s = isset($stored[$f]) && trim((string) $stored[$f]) !== '' ? (string) $stored[$f] : null;
                    $held['stored_values'] += $s !== null ? 1 : 0;
                    if ($r === null) {
                        continue;
                    }
                    $held['recipe_values']++;
                    $row['recipe_values']++;
                    $ok = $s !== null && SelectorRecipe::same($type, $r, $s);
                    $held[$ok ? 'agreeing' : 'wrong']++;
                    $row['agreeing'] += $ok ? 1 : 0;
                    $held['stored_given'] += $ok ? 1 : 0;
                }
            }
            $out[$layout] = $row;
        }
        $induced = (int) $static->stats()['induced'];

        $live = new LayoutRecipes(new RulesStore(null), $learnPages, $spotEvery, 3, $clock);
        $llmCalls = 0;
        foreach ($byLayout as $ps) {
            foreach ($ps as $p) {
                if ($live->read($p['url'], $p['html'], $schema, 'record') === null) {
                    $llmCalls++;
                    $live->observe($p['url'], $p['html'], $schema, 'record', [$reads[$p['url']][0]]);
                }
            }
        }
        $s = $live->stats();
        $recordPages = array_sum(array_map('count', $byLayout));
        return [
            'layouts' => count(array_filter($byLayout, static fn(array $ps): bool => count($ps) > $learnPages)),
            'record_pages' => $recordPages,
            'induced' => $induced,
            'held_out' => $held + [
                'precision' => $held['recipe_values'] > 0 ? round($held['agreeing'] / $held['recipe_values'], 4) : null,
                'recall' => $held['stored_values'] > 0 ? round($held['stored_given'] / $held['stored_values'], 4) : null,
            ],
            'live' => ['llm_calls' => $llmCalls, 'llm_calls_saved' => (int) $s['recipe_reads'], 'spot_checks' => (int) $s['spot_checks'],
                'spot_agreed' => (int) $s['agreed'], 'spot_mismatched' => (int) $s['mismatched'], 'induced' => (int) $s['induced'], 'fallbacks' => (int) $s['fallbacks']],
            'by_layout' => $out,
        ];
    }

    /**
     * A dataset's saved HTML copies and what its stored rows kept from each page, from a storage
     * folder (a /tmp copy).
     *
     * With $withIdentity each page's read also holds its row's identity value (as the LLM reads a
     * detail page's name, which the rows keep from the listing first); the recipe's learning
     * keeps it only where the page shows it (the trace check).
     *
     * @return array{schema: array, pages: list<array{url: string, html: string, at: int}>, reads: array<string, list<array<string,string>>>}
     */
    public static function load(string $storage, string $datasetId, bool $withIdentity = false): array
    {
        $ds = (array) json_decode((string) file_get_contents("$storage/datasets/$datasetId.json"), true);
        $identity = \App\Lib\Harvester\Entity\Normalizer::identityFieldName((array) ($ds['schema'] ?? []));
        $reads = [];
        foreach (glob("$storage/rows/$datasetId/*.json") ?: [] as $f) {
            $row = (array) json_decode((string) file_get_contents($f), true);
            $byUrl = [];
            foreach ((array) ($row['fieldSources'] ?? []) as $field => $srcs) {
                foreach ((array) $srcs as $src) {
                    $url = (string) ($src['url'] ?? '');
                    if ($url !== '' && is_scalar($src['value'] ?? null) && empty($src['flags'])) {
                        $byUrl[$url][(string) $field] ??= (string) $src['value'];
                    }
                }
            }
            foreach ($byUrl as $url => $values) {
                $name = $row['fields'][$identity] ?? null;
                if ($withIdentity && $identity !== null && is_scalar($name) && trim((string) $name) !== '') {
                    $values[$identity] ??= (string) $name;
                }
                $reads[$url][] = $values;
            }
        }
        $pages = [];
        foreach (glob("$storage/cache/$datasetId/*.json.gz") ?: [] as $f) {
            $e = json_decode((string) gzdecode((string) file_get_contents($f)), true);
            if (is_array($e) && str_starts_with((string) ($e['mode'] ?? ''), 'html-text') && is_string($e['body'] ?? null)) {
                $at = (int) ($e['fetched_at'] ?? 0);
                $url = (string) $e['url'];
                if (!isset($pages[$url]) || $pages[$url]['at'] < $at) {
                    $pages[$url] = ['url' => $url, 'html' => $e['body'], 'at' => $at];   // a page saved in two modes: its latest copy
                }
            }
        }
        return ['schema' => (array) ($ds['schema'] ?? []), 'pages' => array_values($pages), 'reads' => $reads];
    }
}
