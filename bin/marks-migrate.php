<?php
/**
 * Migrates the keep/cut marks saved before reason codes existed, in place (Feedback\MarkMigration):
 * each user-marked row gets the reason code its free text maps to, and each mark becomes a label
 * in its workspace's label store. Running it again changes nothing.
 *
 * Usage: php bin/marks-migrate.php [--storage DIR] [--write]     (without --write: counts only)
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$opts = getopt('', ['storage:', 'write']);
$storage = (string) ($opts['storage'] ?? (getenv('SCOURJET_STORAGE') ?: $root . '/storage/scourjet'));
if (!is_dir($storage . '/datasets')) {
    fwrite(STDERR, "No datasets in $storage\n");
    exit(2);
}
$write = isset($opts['write']);
$r = \App\Lib\Harvester\Feedback\MarkMigration::run($storage, $write);
printf("%s: %d rows %s a reason code, %d labels %s.\n", $storage, $r['rows'], $write ? 'given' : 'would get',
    $r['labels'], $write ? 'appended' : 'would be appended');
