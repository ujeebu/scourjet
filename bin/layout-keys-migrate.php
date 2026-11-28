<?php
/**
 * Moves the stored layout keys of the earlier scheme (`*` for every id or slug segment) to the
 * current one (Reveal\PageLayout::of: `{id}`, `{slug}`, sub-page names kept), recomputed from the
 * pages each entry was kept for: the rules store's recipes, layout facts and recipe reads, and
 * the label store's labels (Knowledge\LayoutKeyMigration). An entry with no page to recompute from
 * stays under its old key and is read for every new key that generalises to it.
 *
 * A dry run by default: it lists every change and what is kept, and writes nothing. --write
 * applies them, only when they are at most --max (200), and leaves markers: a second run finds
 * nothing to do.
 *
 * Usage: php bin/layout-keys-migrate.php [--storage DIR] [--write] [--max 200]
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use App\Lib\Harvester\Knowledge\LayoutKeyMigration;

$opts = getopt('', ['storage:', 'write', 'max:']);
$storage = rtrim((string) ($opts['storage'] ?? (getenv('SCOURJET_STORAGE') ?: $root . '/storage/scourjet')), '/');
$max = max(0, (int) ($opts['max'] ?? 200));
$migration = new LayoutKeyMigration($storage);

$plan = $migration->run(false);
if ($plan['done_before']) {
    echo "Already migrated (layout keys v" . LayoutKeyMigration::VERSION . "): nothing to do.\n";
    exit(0);
}
foreach ($plan['changes'] as $c) { echo "  change: $c\n"; }
foreach ($plan['kept'] as $k) { echo "  $k\n"; }
$n = count($plan['changes']);
if (!isset($opts['write'])) {
    printf("Dry run: %d change%s, %d kept under their old key, in %s. Nothing written; --write applies them.\n", $n, $n === 1 ? '' : 's', count($plan['kept']), $storage);
    exit(0);
}
if ($n > $max) {
    fwrite(STDERR, sprintf("%d changes, more than --max %d: nothing written.\n", $n, $max));
    exit(1);
}
$done = $migration->run(true);
printf("Written: %d change%s, %d kept under their old key, in %s.\n", count($done['changes']), count($done['changes']) === 1 ? '' : 's', count($done['kept']), $storage);
