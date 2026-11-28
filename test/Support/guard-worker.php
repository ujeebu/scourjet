<?php
/**
 * A test worker on one search's spend guard: 200 times, reserves a random worst cost (0 to 4,200
 * credits), waits 0 to 3 ms (a step in flight), then settles a random actual cost not above it.
 * Prints `settled <credits> refused <steps>`. Used by SpendGuardProcessesTest and the money gate
 * harness (other processes drawing on the same guard as a pass).
 *
 *   php test/Support/guard-worker.php <guard file> <seed> [phase]
 */
require __DIR__ . '/../bootstrap.php';

use App\Lib\Harvester\Money\SpendGuard;

[$file, $seed] = [(string) ($argv[1] ?? ''), (int) ($argv[2] ?? 1)];
$phase = (string) ($argv[3] ?? 'pass:1');
if ($file === '') { fwrite(STDERR, "usage: guard-worker.php <guard file> <seed> [phase]\n"); exit(2); }
mt_srand($seed * 7919 + getmypid());
$at = (float) (getenv('SJ_TEST_START_AT') ?: 0);   // the kit's moment: the workers begin together
while ($at > 0 && microtime(true) < $at) { usleep(500); }
$g = new SpendGuard($file);
$settled = 0;
$refused = 0;
for ($i = 0; $i < 200; $i++) {
    $worst = mt_rand(0, 4200);
    $t = $g->reserve(mt_rand(0, 1) ? 'page' : 'ai', $worst, $phase);
    if ($t === null) { $refused++; continue; }
    usleep(mt_rand(0, 3000));
    $actual = mt_rand(0, $worst);
    $g->settle($t, $actual);
    $settled += $actual;
}
echo "settled {$settled} refused {$refused}\n";
