<?php
namespace App\Lib\Harvester\Knowledge;

use App\Lib\Harvester\Repository\File\AtomicFile;

/**
 * A copy of the bundled Ujeebu knowledge (sites.json, recipes.json, swagger.json) cut down to a list of sites: the
 * starter set the open-source tree ships (app/Config/recipes/public.txt, Apache-2.0), while the full library stays
 * with the hosted knowledge network. Each listed site keeps its guide and every recipe of its domain; the feed counts
 * are recomputed, so the copy reads as UjeebuKnowledge reads the full one.
 */
final class KnowledgeSubset
{
    public const LICENCE = 'Apache-2.0';

    /**
     * The site domains of a list file: one per line, lower-cased; blank lines and # comments skipped.
     *
     * @return list<string>
     */
    public static function readList(string $file): array
    {
        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new \RuntimeException("Cannot read the site list {$file}");
        }
        $domains = [];
        foreach ($lines as $line) {
            $line = strtolower(trim((string) preg_replace('/#.*$/', '', $line)));
            if ($line !== '') {
                $domains[$line] = true;
            }
        }
        return array_keys($domains);
    }

    /**
     * Writes the subset of $bundleDir's knowledge for $domains to $outDir. Refuses a domain the bundle has no guide or
     * recipe for, so a typo or a site that left the feed is seen, not silently dropped.
     *
     * @param list<string> $domains
     * @return array{sites:int,recipes:int,with_search:int}
     */
    public static function write(string $bundleDir, array $domains, string $outDir): array
    {
        $bundleDir = rtrim($bundleDir, '/');
        $sites = AtomicFile::readJson($bundleDir . '/sites.json');
        $recipes = AtomicFile::readJson($bundleDir . '/recipes.json');
        $swagger = AtomicFile::readJson($bundleDir . '/swagger.json');
        $meta = is_file($bundleDir . '/meta.json') ? AtomicFile::readJson($bundleDir . '/meta.json') : [];
        if (!is_array($sites['sites'] ?? null) || !is_array($recipes['recipes'] ?? null)) {
            throw new \RuntimeException("Knowledge copy {$bundleDir} is not in the expected format");
        }
        $keep = array_fill_keys(array_map('strtolower', $domains), true);

        $siteRows = array_values(array_filter($sites['sites'], fn($s) => is_array($s) && isset($keep[strtolower((string) ($s['domain'] ?? ''))])));
        $recipeRows = array_values(array_filter($recipes['recipes'], fn($r) => is_array($r) && isset($keep[strtolower((string) ($r['domain'] ?? ''))])));
        $found = [];
        foreach ([...$siteRows, ...$recipeRows] as $row) {
            $found[strtolower((string) $row['domain'])] = true;
        }
        $missing = array_keys(array_diff_key($keep, $found));
        if ($missing !== []) {
            throw new \RuntimeException('Not in the bundled knowledge: ' . implode(', ', $missing));
        }

        $withSearch = count(array_filter($siteRows, fn(array $s) => is_array($s['search'] ?? null)));
        $sites['sites'] = $siteRows;
        $sites['count'] = count($siteRows);
        $sites['with_recipe'] = count(array_filter($siteRows, fn(array $s) => !empty($s['recipes']) || !empty($s['recipe'])));
        $sites['with_search'] = $withSearch;
        $recipes['recipes'] = $recipeRows;
        $recipes['count'] = count($recipeRows);
        $recipes['sites'] = count(array_unique(array_map(fn(array $r) => strtolower((string) $r['domain']), $recipeRows)));
        $recipes['with_search'] = $withSearch;

        $outDir = rtrim($outDir, '/');
        if (!is_dir($outDir) && !@mkdir($outDir, 0775, true) && !is_dir($outDir)) {
            throw new \RuntimeException("Could not create {$outDir}");
        }
        foreach (['sites' => $sites, 'recipes' => $recipes, 'swagger' => $swagger] as $k => $data) {
            AtomicFile::write($outDir . "/{$k}.json", (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        $meta['version'] = (string) ($meta['version'] ?? 'bundle') . '-starter';
        $meta['subset'] = 'starter';
        $meta['licence'] = self::LICENCE;
        $meta['note'] = 'The starter set of site guides and recipes (app/Config/recipes/public.txt), Apache-2.0 (LICENSE-APACHE).';
        AtomicFile::writeJson($outDir . '/meta.json', $meta);

        return ['sites' => count($siteRows), 'recipes' => count($recipeRows), 'with_search' => $withSearch];
    }
}
