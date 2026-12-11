<?php
/**
 * Background pass-end worker: the end-of-pass filters of one pass (RunService::runPassEndJob), started by a Stop or a Pause
 * once its request has billed, debited and folded the pass, or by the fold of a pass whose own process died in its pass end.
 * It takes the pass's pass-end mark, runs the filters (the row-kind net's AI among them) under the pass's guard, debits
 * their AI apart, settles the pass's key entry, and marks the pass end done. One that dies is run again once it is gone.
 * With `fold`: the fold alone of a pass whose pass end is done, which a web request found unfolded and handed here
 * (RunService::foldHandedOff: its duplicate check, its debit, its decision), unless it was folded meanwhile.
 *
 * Keys come from the environment (the spawning process forwards it); never hardcode secrets here.
 *
 * Usage: php bin/scourjet-pass-end.php <runId> <storageDir> [fold]
 */
require __DIR__ . '/../vendor/autoload.php';

use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Llm\TaphraLlm;
use App\Lib\Harvester\Service\RunServiceFactory;

$runId      = $argv[1] ?? '';
$storageDir = $argv[2] ?? '';
if ($runId === '' || $storageDir === '') {
    fwrite(STDERR, "usage: php bin/scourjet-pass-end.php <runId> <storageDir>\n");
    exit(1);
}

$global = HarvesterConfig::fromFile(__DIR__ . '/../app/Config/harvester.yml');
ini_set('memory_limit', $global->workerMemoryLimit());
// Hosted: ScourJet's AI key and no other key in this process (the filters read no page: no account key is needed).
// Self-hosted: the install's Settings and its AI in force (Settings\SelfHostedBoot).
if (\App\Lib\Account\Edition::isHosted()) {
    \App\Lib\Edition\ProcessEnv::apply(\App\Lib\Edition\Extensions::keys()->serverEnvironment());
} else {
    \App\Lib\Settings\SelfHostedBoot::apply($storageDir);
}
\App\Lib\Harvester\HarvesterFactory::configureAi($global);

// Its own passes are never run here: a pass a fold decides to start goes to its own worker (SpawnRunDispatcher).
// No meter of its own: the pass end counts its AI under the pass's meter and a probe (RunCoordinator::passEndAi).
$svc = RunServiceFactory::fileBacked($storageDir, new TaphraLlm(\App\Lib\Harvester\Llm\Models::fast(), null, 'planner'), null, null);
try {
    if (($argv[3] ?? '') === 'fold') {
        try {
            $svc->foldHandedOff($runId);
        } catch (\Throwable $e) {
            // Its claim goes: the next page hands the fold on again.
            try { $svc->foldHandOffFailed($runId); } catch (\Throwable) {}
            throw $e;
        }
        fwrite(STDOUT, "pass {$runId}: folded\n");
        exit(0);
    }
    $svc->runPassEndJob($runId);
    fwrite(STDOUT, "pass {$runId}: its end-of-pass filters ran\n");
} catch (\Throwable $e) {
    // Its pass end stays pending: run again once this process is gone (RunCoordinator::retryPassEnd).
    fwrite(STDERR, "pass {$runId}: its end-of-pass filters failed: " . $e::class . ': ' . $e->getMessage() . "\n");
    exit(1);
}
