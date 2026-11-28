<?php
/**
 * Engine v2's planning log (App\Lib\Engine\Log, harvester.yml engine.planning_log), read: a month's lines counted, or
 * exported as JSON lines for training later. Read only: the log is never changed.
 *
 *   php bin/planning-log.php stats [--month=YYYY-MM] [--json]
 *       lines per event type, per source (own, customer) and both, the actions run and planned per tool, the labels per type
 *   php bin/planning-log.php export --month=YYYY-MM --source=own|customer --out=FILE [--type=TYPE]
 *       the month's lines of that source (and type) to FILE, one JSON object a line; FILE must not exist
 *
 * --storage=DIR reads another storage (default SCOURJET_STORAGE, else storage/scourjet); the month defaults to this one (UTC).
 * Exit 0 when done, 1 when the export failed, 2 on a usage error.
 */
require __DIR__ . '/../vendor/autoload.php';
\App\Lib\Production\EnvFile::loadOrExit('bin/planning-log.php');   // SCOURJET_ENV_FILE, when set

use App\Lib\Engine\Log\EventFields;
use App\Lib\Engine\Log\EventReader;

$usage = "usage: php bin/planning-log.php stats [--month=YYYY-MM] [--json] [--storage=DIR]\n"
    . "       php bin/planning-log.php export --month=YYYY-MM --source=own|customer --out=FILE [--type=TYPE] [--storage=DIR]\n";
$cmd = (string) ($argv[1] ?? '');
$opt = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--(month|source|out|type|storage)=(.+)$/', $a, $m) === 1) { $opt[$m[1]] = $m[2]; continue; }
    if ($a === '--json') { $opt['json'] = true; continue; }
    fwrite(STDERR, "unexpected argument: $a\n" . $usage);
    exit(2);
}
$month = (string) ($opt['month'] ?? gmdate('Y-m'));
if (!in_array($cmd, ['stats', 'export'], true) || !EventReader::validMonth($month)) {
    fwrite(STDERR, $usage);
    exit(2);
}
$storage = (string) ($opt['storage'] ?? (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__) . '/storage/scourjet'));
$reader = new EventReader($storage);

if ($cmd === 'stats') {
    $s = $reader->stats($month);
    if (!empty($opt['json'])) {
        echo json_encode(['month' => $month] + $s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
        exit(0);
    }
    $list = static fn(array $counts): string => $counts === [] ? 'none'
        : implode(', ', array_map(static fn($k, $v): string => ($k === '' ? '(none)' : $k) . ' ' . $v, array_keys($counts), $counts));
    printf("Planning log of %s: %d lines in %d day files%s\n", $month, $s['lines'], $s['files'], $s['bad'] > 0 ? ", {$s['bad']} unreadable" : '');
    echo '  by type: ', $list($s['by_type']), "\n";
    echo '  by source: ', $list($s['by_source']), "\n";
    foreach ($s['by_type_source'] as $type => $bySource) { echo "    $type: ", $list($bySource), "\n"; }
    echo '  actions run by tool: ', $list($s['actions_by_tool']), "\n";
    echo '  actions planned by tool: ', $list($s['planned_by_tool']), "\n";
    echo '  labels by type: ', $list($s['labels_by_type']), "\n";
    exit(0);
}

$source = (string) ($opt['source'] ?? '');
$out = (string) ($opt['out'] ?? '');
if (!in_array($source, [EventFields::OWN, EventFields::CUSTOMER], true) || $out === '' || !isset($opt['month'])) {
    fwrite(STDERR, $usage);
    exit(2);
}
if (file_exists($out)) {
    fwrite(STDERR, "$out exists: choose another file\n");
    exit(2);
}
try {
    $n = $reader->export($month, $source, $out, isset($opt['type']) ? (string) $opt['type'] : null);
} catch (\Throwable $e) {
    fwrite(STDERR, 'bin/planning-log.php: ' . $e->getMessage() . "\n");
    exit(1);
}
printf("%d %s lines of %s written to %s\n", $n, $source, $month, $out);
exit(0);
