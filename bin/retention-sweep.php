<?php
/**
 * The retention sweep (Service\Retention\RetentionSweep) now, whatever its daily stamp: what the privacy notice says goes by
 * itself is deleted (saved pages past cache.delete_after_days, AI recordings past llm.retention_days, share links expired or
 * revoked, every file a deleted search left). The scheduler runs it once a day on its own; this is for an operator.
 *
 *   php bin/retention-sweep.php [--dry-run] [--json] [--storage=DIR]
 *
 * --dry-run deletes nothing and says what would go. Counts and bytes only, never a name or content. --storage=DIR sweeps
 * another storage (default SCOURJET_STORAGE, else storage/scourjet). Exit 0 when done, 2 on a usage error.
 */
require __DIR__ . '/../vendor/autoload.php';
\App\Lib\Production\EnvFile::loadOrExit('bin/retention-sweep.php');   // SCOURJET_ENV_FILE, when set

use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Service\Retention\RetentionSweep;

$usage = "usage: php bin/retention-sweep.php [--dry-run] [--json] [--storage=DIR]\n";
$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--storage=(.+)$/', $a, $m) === 1) { $opt['storage'] = $m[1]; continue; }
    if ($a === '--dry-run' || $a === '--json') { $opt[substr($a, 2)] = true; continue; }
    fwrite(STDERR, "unexpected argument: $a\n" . $usage);
    exit(2);
}
$storage = rtrim((string) ($opt['storage'] ?? (getenv('SCOURJET_STORAGE') ?: __DIR__ . '/../storage/scourjet')), '/');
if (!is_dir($storage . '/datasets')) {
    fwrite(STDERR, "no storage at $storage (no datasets/ folder)\n" . $usage);
    exit(2);
}
$dry = !empty($opt['dry-run']);
$r = RetentionSweep::inStorage($storage, HarvesterConfig::fromFile(__DIR__ . '/../app/Config/harvester.yml'))->run($dry);
fwrite(STDOUT, !empty($opt['json']) ? json_encode(['dry_run' => $dry] + $r, JSON_PRETTY_PRINT) . "\n" : RetentionSweep::said($r, $dry) . "\n");
exit(0);
