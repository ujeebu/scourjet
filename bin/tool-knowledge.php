<?php
/**
 * The tool knowledge base, offline: what the engine can reach and what each tool gave. Reads only
 * (no network, no AI), and writes nothing but the rules file --into names.
 *
 *   php bin/tool-knowledge.php                          the inventory: every tool, what it returns, costs, and how the engine uses it
 *   php bin/tool-knowledge.php --outcomes[=STORAGE]     the learned outcomes (the rules store's `tools`): per tool and kind of row
 *   php bin/tool-knowledge.php --backfill=STORAGE [--into=RULES_FILE]   what each tool gave the searches a storage holds, from their frontiers
 *                                                       and rows (read only); --into notes them in that rules file (an evaluation storage's), one pass a search
 *   php bin/tool-knowledge.php --trace[=STORAGE] [--run=ID]   the passes' tool traces (knowledge/tool-trace.jsonl)
 *   php bin/tool-knowledge.php --policy --entity-type="remote PHP job" [--request="..."] [--queries="a|b|c"]
 *        [--columns=name:type,...] [--location=US] [--target=25] [--outcomes-from=STORAGE]
 *                                                       the tool policy's decisions for an assignment, as a pass would take them (no call made)
 *   --json                                              JSON instead of tables
 *
 * STORAGE defaults to SCOURJET_STORAGE, else storage/scourjet; the site guides are this install's
 * synced copy (else the bundle).
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use App\Lib\Harvester\Discovery\{DiscoveryInput, ToolPolicy};
use App\Lib\Harvester\Knowledge\{RulesStore, ToolBackfill, ToolCatalog, ToolOutcomes, ToolTrace, UjeebuKnowledge};

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (!str_starts_with($a, '--')) { continue; }
    [$k, $v] = array_pad(explode('=', substr($a, 2), 2), 2, true);
    $opt[$k] = $v;
}
$json = isset($opt['json']);
$storage = static fn($v): string => is_string($v) && $v !== '' ? rtrim($v, '/') : rtrim((string) (getenv('SCOURJET_STORAGE') ?: "$root/storage/scourjet"), '/');
$catalog = ToolCatalog::installed();
$out = static function (mixed $data, callable $table) use ($json): void {
    if ($json) { echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n"; return; }
    $table($data);
};
$row = static fn(array $cells): string => '| ' . implode(' | ', array_map(static fn($c): string => str_replace('|', '/', (string) $c), $cells)) . " |\n";

// Read-only on a rules file: a copy of the store's data, never the store itself (RulesStore would take its lock and import).
$readRules = static function (string $dir): array {
    $f = "$dir/knowledge/rules.json";
    $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($j) ? (array) ($j['tools'] ?? []) : [];
};

if (isset($opt['outcomes'])) {
    $o = $readRules($storage($opt['outcomes']));
    $out($o, static function (array $o) use ($row): void {
        echo $row(['tool', 'kind of row', 'passes', 'calls', 'rows', 'kept', 'wrong since', 'cut', 'precision (right share)', 'credits', 'right per 100 credits', 'kept per 100 credits', 'right per minute', 'last used']);
        echo $row(array_fill(0, 14, '---'));
        foreach ($o as $tool => $byKind) {
            foreach ((array) $byKind as $kind => $c) {
                $s = ToolOutcomes::stats($o, (string) $tool, (string) $kind, 1);
                echo $row([$tool, $kind, $s['passes'], $s['calls'], $s['rows'], $s['kept'], $s['wrong'], $s['cut'], $s['precision'] ?? '', round($s['credits']),
                    $s['correct_per_100_credits'] ?? '', $s['kept_per_100_credits'] ?? '', $s['correct_per_minute'] ?? '', $c['at'] ?? '']);
            }
        }
    });
    exit(0);
}

if (isset($opt['backfill'])) {
    $b = ToolBackfill::fromStorage($storage($opt['backfill']), $catalog);
    if (is_string($opt['into'] ?? null) && $opt['into'] !== '') {
        // Seeds a rules store (a file named on purpose, e.g. an evaluation storage's) with what the searches gave, one pass per search.
        $into = new RulesStore($opt['into']);
        foreach ($b['by_dataset'] as $d) { $into->noteToolOutcomes((string) ($d['kind'] ?? ''), $d['tools']); }
        fwrite(STDERR, 'Noted ' . count($b['by_dataset']) . " searches' tools in {$opt['into']}\n");
    }
    $out($b, static function (array $b) use ($row): void {
        echo "Searches read: {$b['datasets']} (their frontiers and rows; seconds and AI dollars are not in them)\n\n";
        echo $row(['tool', 'kind of row', 'searches', 'calls', 'pages', 'entities', 'rows', 'kept', 'cut', 'precision', 'credits', 'kept per 100 credits']);
        echo $row(array_fill(0, 12, '---'));
        $lines = [];
        foreach ($b['outcomes'] as $tool => $byKind) {
            foreach ($byKind as $kind => $c) {
                $lines[] = [$tool, $kind, $c['passes'], $c['calls'], $c['pages'], $c['entities'], $c['rows'], $c['kept'], $c['cut'],
                    $c['rows'] > 0 ? round($c['kept'] / $c['rows'], 3) : '', round((float) $c['credits']), $c['credits'] > 0 ? round($c['kept'] / $c['credits'] * 100, 2) : ''];
            }
        }
        usort($lines, static fn($x, $y) => [$x[1], -$x[7]] <=> [$y[1], -$y[7]]);
        foreach ($lines as $l) { echo $row($l); }
    });
    exit(0);
}

if (isset($opt['trace'])) {
    $lines = ToolTrace::readFile($storage($opt['trace']) . '/knowledge/' . ToolTrace::FILE);
    if (is_string($opt['run'] ?? null)) { $lines = array_values(array_filter($lines, static fn(array $l): bool => ($l['run'] ?? null) === $opt['run'])); }
    $out($lines, static function (array $lines) use ($row): void {
        foreach ($lines as $l) {
            echo "## run {$l['run']} (" . ($l['kind'] ?? 'no kind') . ', tool policy ' . (!empty($l['tool_policy']) ? 'on' : 'off') . ", {$l['credits']} credits, \${$l['llm_usd']})\n";
            echo $row(['tool', 'calls', 'pages', 'entities', 'rows', 'kept', 'cut', 'credits', 'AI $', 'seconds']);
            echo $row(array_fill(0, 10, '---'));
            foreach ((array) ($l['tools'] ?? []) as $t => $c) { echo $row([$t, $c['calls'], $c['pages'], $c['entities'], $c['rows'], $c['kept'], $c['cut'], $c['credits'], $c['ai_usd'], $c['seconds']]); }
            foreach ((array) ($l['policy']['decisions'] ?? []) as $d) { echo "- {$d['action']} {$d['tool']}" . ($d['inputs'] ? " ({$d['inputs']})" : '') . ": {$d['why']}\n"; }
            echo "\n";
        }
    });
    exit(0);
}

if (isset($opt['policy'])) {
    $sources = ['entity_type' => (string) ($opt['entity-type'] ?? '')];
    if (is_string($opt['entity-terms'] ?? null)) { $sources['entity_terms'] = array_values(array_filter(explode('|', $opt['entity-terms']))); }
    if (is_string($opt['location'] ?? null)) { $sources['serp_location'] = $opt['location']; }
    if (is_string($opt['subject'] ?? null)) { $sources['terms'] = [['language' => 'en', 'subject' => array_values(array_filter(explode('|', $opt['subject'])))]]; }
    if (is_string($opt['search-type'] ?? null)) { $sources['serp_search_type'] = $opt['search-type']; }
    $schema = [];
    foreach (array_filter(explode(',', (string) ($opt['columns'] ?? ''))) as $c) {
        [$n, $t] = array_pad(explode(':', $c, 2), 2, 'string');
        $schema[] = ['name' => trim($n), 'type' => trim($t)];
    }
    $request = (string) ($opt['request'] ?? $sources['entity_type']);
    $queries = array_values(array_filter(explode('|', (string) ($opt['queries'] ?? $request))));
    $outcomes = isset($opt['outcomes-from']) ? $readRules($storage($opt['outcomes-from'])) : [];
    $kind = $catalog->kindOf($sources, $schema);
    $p = new ToolPolicy($catalog, $outcomes, $request, $sources, ['target_rows' => (int) ($opt['target'] ?? 25)], $kind, false, $schema);
    $inputs = $p->plan(array_map(static fn(string $q): DiscoveryInput => new DiscoveryInput('query', $q), $queries));
    $data = ['kind' => $kind, 'matches' => $catalog->matches($sources, $schema), 'notices' => $p->notices(), 'inputs' => array_map(static fn(DiscoveryInput $i): array => ['kind' => $i->kind, 'value' => $i->value, 'params' => $i->params, 'added' => $p->added($i)], $inputs), 'trace' => $p->trace()];
    $out($data, static function (array $d) use ($row): void {
        echo 'Kind of row: ' . ($d['kind'] ?? 'none') . "\n";
        foreach ($d['matches'] as $m) { echo "Matches: {$m['source']} ({$m['what']}, score {$m['score']}, by {$m['by']}, columns fit {$m['fit']})\n"; }
        foreach ($d['notices'] as $n) { echo "Notice: $n\n"; }
        echo "\n" . $row(['tool', 'action', 'inputs', 'precision', 'kept a call', 'credits a call', 'value (kept per 100 credits)', 'data', 'why']);
        echo $row(array_fill(0, 9, '---'));
        foreach ($d['trace']['decisions'] as $x) {
            $s = $x['score'];
            echo $row([$x['tool'], $x['action'], $x['inputs'], $s['precision'], $s['kept_per_call'], $s['credits'], $s['value'], $s['data'] ? 'learned' : 'prior', $x['why']]);
        }
        echo "\nThe pass's first inputs:\n";
        foreach (array_slice($d['inputs'], 0, 12) as $i) { echo '- ' . ($i['added'] ? '[policy] ' : '') . $i['kind'] . ' ' . mb_substr($i['value'], 0, 100) . ($i['params'] ? ' ' . json_encode($i['params'], JSON_UNESCAPED_SLASHES) : '') . "\n"; }
    });
    exit(0);
}

// The inventory.
$inv = $catalog->inventory();
$k = $catalog->knowledge();
$out(['knowledge' => $k?->version(), 'synced_at' => $k?->syncedAt()] + $inv, static function (array $inv) use ($row, $k): void {
    echo 'Site guides: ' . ($k?->version() ?? 'none') . ($k?->syncedAt() ? ' (synced ' . $k->syncedAt() . ')' : '') . "\n\n";
    echo $row(['tool', 'endpoint', 'returns', 'kind of result', 'credits', 'seconds', 'engine use', 'how / why not']);
    echo $row(array_fill(0, 8, '---'));
    foreach ($inv['tools'] as $t) {
        $u = $t['engine_use'];
        echo $row([$t['id'], $t['endpoint'] . ($t['params'] ? ' ' . json_encode($t['params'], JSON_UNESCAPED_SLASHES) : ''), $t['returns'], (string) ($t['result']['what'] ?? ''),
            $t['credits'] ?? (isset($t['credits_per_page']) ? $t['credits_per_page'] . ' a page' : ''), $t['seconds'] ?? '',
            ($u['status'] ?? '') . ($t['editions'] ? ' (' . implode(', ', $t['editions']) . ')' : '') . (($t['needs'] ?? null) !== null ? ' (needs ' . $t['needs'] . ')' : ''),
            trim((string) ($u['how'] ?? '') . ' ' . (string) ($u['when'] ?? '') . ' ' . (string) ($u['why_not'] ?? ''))]);
    }
    echo "\nRecipes by category (page types):\n";
    foreach ($inv['recipes'] as $c => $types) { echo "- $c: " . implode(', ', array_map(static fn($t, $n) => "$n $t", array_keys($types), $types)) . "\n"; }
    echo "\nSite searches by category: " . implode(', ', array_map(static fn($c, $n) => "$c $n", array_keys($inv['site_searches']), $inv['site_searches'])) . "\n";
    echo 'Site statuses: ' . implode(', ', array_map(static fn($s, $n) => "$s $n", array_keys($inv['statuses']), $inv['statuses'])) . "\n";
});
