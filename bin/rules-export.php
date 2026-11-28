<?php
/**
 * Writes the learned recipes of the rules store (storage/scourjet/knowledge/rules.json) in
 * Ujeebu's recipe schema (app/Config/knowledge/ujeebu/recipes.json, each entry with its
 * `extract_rules`), for the recipe pipeline. It writes a file only: nothing is uploaded or sent.
 * Only active recipes are written (not dropped, not expired): selectors and site-level metadata,
 * never a page or a value. The store is read, never changed.
 *
 * - `url_pattern`: the layout's path with its generalised segments as placeholders: `{id}` (digits,
 *   a code), `{slug}` (an entity's joined words; `*` in a layout learned before the two were told
 *   apart is written `{slug}` too).
 * - `extract_rules`: the CSS rules, nested in the entity's block when the recipe has one
 *   (`{entity: {selector: <block>, type: obj, children: {field: {selector, type, attribute?}}}}`):
 *   a child is matched inside the block only. `structured_rules`: the fields read at a JSON-LD key
 *   path (`{field: {source: json-ld, path}}`), which CSS rules cannot express.
 *
 * Usage: php bin/rules-export.php --out FILE [--storage DIR]
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use App\Lib\Harvester\Knowledge\RulesStore;

$opts = getopt('', ['out:', 'storage:']);
$out = (string) ($opts['out'] ?? '');
if ($out === '') {
    fwrite(STDERR, "Usage: php bin/rules-export.php --out FILE [--storage DIR]\n");
    exit(2);
}
$storage = (string) ($opts['storage'] ?? (getenv('SCOURJET_STORAGE') ?: $root . '/storage/scourjet'));
// No earlier host knowledge file is named: reading never imports (changes) anything.
$export = (new RulesStore($storage . '/knowledge/rules.json'))->export();
if (file_put_contents($out . '.tmp', json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false || !rename($out . '.tmp', $out)) {
    fwrite(STDERR, "Could not write $out\n");
    exit(1);
}
printf("%d recipe%s written to %s\n", $export['count'], $export['count'] === 1 ? '' : 's', $out);
