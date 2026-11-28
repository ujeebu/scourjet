<?php
/**
 * The Go transport's ledger, from PHP (go/cmd/sjtransport; App\Lib\Harvester\Http\Go):
 *
 *   php bin/go-ledger.php reconcile [--older-than=60]   settles, by PHP's rules, the reservations still open whose pass's
 *                                                       process is gone (GoReconciler::reconcile); the transport runs it
 *                                                       every minute (its -reconcile). Prints one JSON line of counts.
 *   php bin/go-ledger.php summary [--pass=ID]           the ledger's figures: reservations by state, confirmed credits,
 *                                                       unknown liability, charged, sends and calls by state
 *   php bin/go-ledger.php health                        the transport's health answer
 *
 * The socket is SCOURJET_GO_SOCKET (else /run/scourjet-transport/sjt.sock), the storage SCOURJET_STORAGE. Prints no key
 * and no address. Exit 1 when the transport does not answer, 2 on a usage error.
 */
require __DIR__ . '/../vendor/autoload.php';
\App\Lib\Production\EnvFile::loadOrExit('bin/go-ledger.php');   // SCOURJET_ENV_FILE, when set

use App\Lib\Harvester\Http\Go\{GoReconciler, GoSocket, GoUnavailable};

$cmd = $argv[1] ?? '';
$opt = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--(older-than|pass)=(.*)$/', $a, $m) === 1) { $opt[$m[1]] = $m[2]; continue; }
    fwrite(STDERR, "unknown option {$a}\n");
    exit(2);
}
$socket = GoSocket::fromEnv();
switch ($cmd) {
    case 'reconcile':
        try {
            $n = GoReconciler::fromEnv()->reconcile(max(0.0, (float) ($opt['older-than'] ?? 60)));
        } catch (GoUnavailable $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            exit(1);
        }
        if ($n['settled'] + $n['released'] + $n['skipped'] > 0) { echo json_encode($n), "\n"; }
        exit(0);
    case 'summary':
        $q = isset($opt['pass']) ? '?pass=' . rawurlencode((string) $opt['pass']) : '';
        $s = $socket->json('GET', '/v1/ledger/summary' . $q, null, 15.0);
        if ($s === null) { fwrite(STDERR, "the Go transport did not answer on {$socket->path()}\n"); exit(1); }
        echo json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    case 'health':
        $h = $socket->health();
        if ($h === null) { fwrite(STDERR, "the Go transport did not answer on {$socket->path()}\n"); exit(1); }
        echo json_encode($h, JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    default:
        fwrite(STDERR, "usage: php bin/go-ledger.php reconcile [--older-than=60] | summary [--pass=ID] | health\n");
        exit(2);
}
