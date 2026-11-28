<?php
/**
 * Background run worker: executes a single queued run identified by its runId.
 *
 * Keys come from the environment (the spawning process must export them);
 * never hardcode secrets here — this file is tracked in git.
 *
 * Usage: php bin/scourjet-run.php <runId> <storageDir>
 *
 * The worker runs under harvester.yml worker.memory_limit (default 512M). A fatal error (out of
 * memory above all) fails the run with a plain reason through WorkerFailure: the shutdown
 * handler starts this script again as
 *   php bin/scourjet-run.php --record-failure <runId> <storageDir> <reason> [<page url>]
 * which notes the page in the search's frontier and fails the run (RunService::failRun).
 */
require __DIR__ . '/../vendor/autoload.php';

use App\Lib\Harvester\Llm\TaphraLlm;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Harvester\Service\WorkerFailure;

if (($argv[1] ?? '') === '--record-failure') {
    // A worker of this run died of a fatal error: record it (no provider keys needed).
    [, , $runId, $storageDir, $reason] = array_pad($argv, 5, '');
    $url = $argv[5] ?? '';
    if ($runId === '' || $storageDir === '') { exit(1); }
    try {
        WorkerFailure::record(RunServiceFactory::fileBacked($storageDir, null, null, false), $runId, $reason, $url);
        fwrite(STDERR, "run {$runId} failed: {$reason}" . ($url !== '' ? " reading {$url}" : '') . "\n");
    } catch (\Throwable $e) {
        fwrite(STDERR, "run {$runId}: could not record the failure: {$e->getMessage()}\n");
        exit(1);
    }
    exit(0);
}

$runId      = $argv[1] ?? '';
$storageDir = $argv[2] ?? '';

if ($runId === '' || $storageDir === '') {
    fwrite(STDERR, "usage: php bin/scourjet-run.php <runId> <storageDir>\n");
    exit(1);
}

$global = HarvesterConfig::fromFile(__DIR__ . '/../app/Config/harvester.yml');
ini_set('memory_limit', $global->workerMemoryLimit());
// A fatal error from here on (out of memory) fails the run with a plain reason, not a silent stop.
WorkerFailure::guard($runId, $storageDir, __FILE__);
// A stop by a signal (a cancel's or a reap's TERM, a service stop) is said in the run log before the worker dies of it.
WorkerFailure::onSignals($runId);

// Self-hosted: the install's Settings (with the environment as the fallback) put in this process's environment, and its AI in
// force (Settings\SelfHostedBoot): a run needs the AI and a way to read pages (Settings\ProviderSetup::missing), whichever
// providers give them. Hosted: ScourJet's AI key and no other key in this process. The run's own account key is read from
// the vault beside this storage when the pass builds its providers (never from the environment), and a run whose account
// has no key stops here.
$missing = null;
if (\App\Lib\Account\Edition::isHosted()) {
    \App\Lib\Edition\ProcessEnv::apply(\App\Lib\Edition\Extensions::keys()->serverEnvironment());
    // The edition's key for this run's account (KeyResolver::workerKeyMissing: hosted, the vault beside this storage).
    $missing = \App\Lib\Edition\Extensions::keys()->workerKeyMissing($storageDir, 'run', $runId)
        ?? (!getenv('ANTHROPIC_API_KEY') ? 'required env var ANTHROPIC_API_KEY is not set' : null);
} else {
    $setup = \App\Lib\Settings\SelfHostedBoot::apply($storageDir);
    $missing = $setup->missing() !== [] ? implode(' ', $setup->missing()) : null;
}
if ($missing !== null) {
    fwrite(STDERR, "bin/scourjet-run.php: {$missing}\n");
    // Don't leave the run Queued: fail it, so its search stops (worker_died) and offers Retry.
    try {
        RunServiceFactory::fileBacked($storageDir, null, null, false)->failRun($runId, 'missing_env');
    } catch (\Throwable $e) {
        fwrite(STDERR, "run {$runId}: could not record the failure: {$e->getMessage()}\n");
    }
    exit(1);
}

\App\Lib\Harvester\HarvesterFactory::configureAi($global);

// No meter of its own: every AI call this worker's services make is counted where it is made (a pass's meter, a pass end's
// or an action's probe); one counted nowhere is said in the error log (Llm\Unmetered). MeteredAiCallsTest holds this.
$llm = new TaphraLlm(\App\Lib\Harvester\Llm\Models::fast(), null, 'planner');

// Worker executes this run inline. Keep the default SpawnRunDispatcher: when this run is a pass of a
// search, SearchLoop::afterPass starts the next pass as its own worker process (so pause/stop can
// find and kill it by run id) instead of running it inside this one.
$svc = RunServiceFactory::fileBacked($storageDir, $llm, null, null);

try {
    $run = $svc->executeRun($runId);
    fwrite(STDOUT, "run {$runId} finished with status: {$run->status->value}\n");
} catch (\Throwable $e) {
    fwrite(STDERR, "run {$runId} failed: {$e->getMessage()}\n");
    // A run that threw before finalizing would otherwise sit Running until the stale reaper.
    try { $svc->failRun($runId, 'worker_error'); } catch (\Throwable) {}
    exit(1);
}
