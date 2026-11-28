<?php
/**
 * Writes the starter set of the bundled Ujeebu knowledge: the site guides and recipes of the sites listed in
 * app/Config/recipes/public.txt, cut from app/Config/knowledge/ujeebu (Knowledge\KnowledgeSubset). The open-source
 * export runs it to replace the full library with the starter set (Apache-2.0). It reads and writes files only.
 *
 * Usage: php bin/knowledge-starter.php --out DIR [--list FILE] [--bundle DIR]
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use App\Lib\Harvester\Knowledge\KnowledgeSubset;

$opts = getopt('', ['out:', 'list:', 'bundle:', 'help']);
$out = (string) ($opts['out'] ?? '');
if (isset($opts['help']) || $out === '') {
    fwrite(isset($opts['help']) ? STDOUT : STDERR, "Usage: php bin/knowledge-starter.php --out DIR [--list FILE] [--bundle DIR]\n");
    exit(isset($opts['help']) ? 0 : 2);
}
$list = (string) ($opts['list'] ?? $root . '/app/Config/recipes/public.txt');
$bundle = (string) ($opts['bundle'] ?? $root . '/app/Config/knowledge/ujeebu');
if (realpath($out) !== false && realpath($out) === realpath($bundle)) {
    fwrite(STDERR, "--out is the bundle itself: write the starter set to the export tree, not over the full library\n");
    exit(2);
}
try {
    $n = KnowledgeSubset::write($bundle, KnowledgeSubset::readList($list), $out);
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
printf("%d sites, %d recipes (%d with site search) written to %s\n", $n['sites'], $n['recipes'], $n['with_search'], $out);
