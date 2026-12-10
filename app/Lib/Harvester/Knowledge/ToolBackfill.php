<?php
namespace App\Lib\Harvester\Knowledge;

use App\Lib\Harvester\Campaign\ToolLedger;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Repository\RowStores;

/**
 * What each tool gave the searches a storage already holds, read offline from their own records:
 * each search's frontier (its cursors: the root each came from, its pages, credits, entities and
 * merges) and its rows (the page or search each came from, kept or cut), told to tools the way a
 * pass's ToolLedger tells them. A row the user cut, or kept with a cell marked wrong, counts as
 * kept and wrong (ToolMarks). For the knowledge base's first data and for analysis
 * (bin/tool-knowledge.php --backfill): it reads a storage copy only and writes nothing; seconds
 * and AI dollars are not in those records and stay 0.
 */
final class ToolBackfill
{
    /**
     * @return array{datasets: int, outcomes: array<string, array<string, array<string, mixed>>>, by_dataset: array<string, array{kind: ?string, tools: array}>}
     *   outcomes: tool => kind of row => counts (RulesStore::noteToolOutcomes's shape, one pass per dataset)
     */
    public static function fromStorage(string $storage, ToolCatalog $catalog): array
    {
        $outcomes = [];
        $byDataset = [];
        foreach (glob(rtrim($storage, '/') . '/datasets/*.json') ?: [] as $file) {
            $ds = json_decode((string) file_get_contents($file), true);
            if (!is_array($ds) || !is_string($ds['id'] ?? null)) { continue; }
            $id = $ds['id'];
            $frontier = json_decode((string) @file_get_contents(rtrim($storage, '/') . "/frontier/{$id}.json"), true);
            if (!is_array($frontier) || !is_array($frontier['cursors'] ?? null)) { continue; }
            $sources = (array) ($ds['sources'] ?? []);
            if (trim((string) ($sources['entity_type'] ?? '')) === '') { $sources['entity_type'] = self::planEntityType($storage, $id); }
            $kind = $catalog->kindOf($sources, (array) ($ds['schema'] ?? []));
            $own = strtolower((string) (is_scalar($sources['serp_search_type'] ?? null) && $sources['serp_search_type'] !== '' ? $sources['serp_search_type'] : 'search'));
            $tools = self::ofSearch($frontier['cursors'], self::rows($storage, $id), $own);
            $byDataset[$id] = ['kind' => $kind, 'tools' => $tools];
            foreach ($tools as $tool => $c) {
                $cur = $outcomes[$tool][$kind ?? '_any'] ?? [];
                foreach (RulesStore::TOOL_COUNTS as $k) { $cur[$k] = ($cur[$k] ?? 0) + ($c[$k] ?? 0); }
                $cur['passes'] = ($cur['passes'] ?? 0) + 1;
                $outcomes[$tool][$kind ?? '_any'] = $cur;
            }
        }
        return ['datasets' => count($byDataset), 'outcomes' => $outcomes, 'by_dataset' => $byDataset];
    }

    /**
     * One search's tools from its stored frontier and rows.
     *
     * @param list<array<string,mixed>> $cursors the stored frontier's cursors
     * @param list<array<string,mixed>> $rows the stored rows (source, reviewState)
     * @return array<string, array<string, int|float>>
     */
    public static function ofSearch(array $cursors, array $rows, string $ownType = 'search'): array
    {
        $byId = [];
        foreach ($cursors as $a) {
            if (is_array($a)) { $c = Cursor::fromArray($a); $byId[(string) ($a['id'] ?? $c->id())] = $c; }
        }
        $toolOf = static function (Cursor $c) use ($byId, $ownType): string {
            $root = $c;
            for ($i = 0; $i < 32 && $root->parent !== null && isset($byId[$root->parent]); $i++) { $root = $byId[$root->parent]; }
            return ToolLedger::rootTool($root, $ownType);
        };
        $out = [];
        $pages = [];
        $searches = [];
        $siteLabels = [];   // a site search's label => its tool: its listing's address is built from the guide's template, not stored; its rows carry the label as their query
        foreach ($byId as $c) {
            $tool = $toolOf($c);
            $t = &$out[$tool];
            $t ??= ['calls' => 0, 'pages' => 0, 'rows' => 0, 'kept' => 0, 'cut' => 0, 'entities' => 0, 'credits' => 0.0, 'ai_usd' => 0.0, 'seconds' => 0.0];
            if ($c->parent === null) { $t['calls'] += $c->isQuery() ? min(1, $c->pagesRead) : $c->pagesRead; } else { $t['pages'] += $c->pagesRead; }
            $t['entities'] += $c->newEntities + $c->merged;
            $t['credits'] += $c->credits;
            unset($t);
            if (!$c->isQuery()) { $pages[$c->value] ??= $tool; }
            if ($c->kind === Cursor::SITE_SEARCH && $c->parent === null) { $siteLabels[$c->value] ??= $tool; }
            if ($c->isQuery()) {
                $type = is_string($c->params['search_type'] ?? null) && $c->params['search_type'] !== '' ? $c->params['search_type'] : $ownType;
                if (in_array($type, ['maps', 'jobs'], true)) { $searches[$type . '|' . $c->value] ??= $tool; }
            }
        }
        foreach ($rows as $r) {
            $src = (array) ($r['source'] ?? []);
            $kind = (string) ($src['source'] ?? '');
            $tool = in_array($kind, ['maps', 'jobs'], true) ? ($searches[$kind . '|' . (string) ($src['query'] ?? '')] ?? ('serp:' . $kind))
                : ($pages[(string) ($src['url'] ?? '')] ?? $siteLabels[(string) ($src['query'] ?? '')] ?? null);
            if ($tool === null) { continue; }
            $out[$tool] ??= ['calls' => 0, 'pages' => 0, 'rows' => 0, 'kept' => 0, 'cut' => 0, 'entities' => 0, 'credits' => 0.0, 'ai_usd' => 0.0, 'seconds' => 0.0];
            $out[$tool]['wrong'] ??= 0;
            $out[$tool]['rows']++;
            // A row the user cut (its mark's reason code: the engine's own cuts carry none) was kept at its pass end and
            // found wrong since; so is a kept row with a cell the user marked wrong (ToolMarks).
            $userCut = ($r['reviewState'] ?? '') === 'cut' && is_string($r['reviewCode'] ?? null) && $r['reviewCode'] !== '';
            $wrongCell = array_filter((array) ($r['cellMarks'] ?? []), static fn($m): bool => is_array($m) && in_array($m['code'] ?? '', ToolMarks::CELL_CODES, true)) !== [];
            $out[$tool][($r['reviewState'] ?? '') === 'cut' && !$userCut ? 'cut' : 'kept']++;
            if ($userCut || (($r['reviewState'] ?? '') !== 'cut' && $wrongCell)) { $out[$tool]['wrong']++; }
        }
        ksort($out);
        return $out;
    }

    /**
     * The search's rows where they are kept, its database or its files (RowStores: a read never moves them). A storage with no
     * rows folder has none, and gets none made.
     *
     * @return list<array<string,mixed>>
     */
    private static function rows(string $storage, string $id): array
    {
        $dir = rtrim($storage, '/') . '/rows';
        if (!is_dir($dir)) { return []; }
        return array_map(static fn(DatasetRow $r): array => ['source' => $r->source, 'reviewState' => $r->reviewState, 'reviewCode' => $r->reviewCode,
            'cellMarks' => $r->cellMarks], (new RowStores($dir))->forDataset($id));
    }

    /** The newest plan's entity type of a dataset ('' when none says). */
    private static function planEntityType(string $storage, string $id): string
    {
        $best = '';
        $at = '';
        foreach (glob(rtrim($storage, '/') . "/plans/{$id}/*.json") ?: [] as $f) {
            $p = json_decode((string) file_get_contents($f), true);
            $type = is_array($p) ? trim((string) ($p['body']['entity_type'] ?? '')) : '';
            $when = is_array($p) ? (string) ($p['createdAt'] ?? $p['created_at'] ?? '') : '';
            if ($type !== '' && $when >= $at) { $best = $type; $at = $when; }
        }
        return $best;
    }
}
