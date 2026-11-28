<?php
/**
 * Background planning worker for a prompt-created search: synthesizes the dataset config,
 * drafts and approves the plan, then begins pass 1 (RunService::planAndBegin).
 *
 * Keys come from the environment (the spawning process must export them);
 * never hardcode secrets here — this file is tracked in git.
 *
 * Usage: php bin/scourjet-plan.php <datasetId> <storageDir>
 */
require __DIR__ . '/../vendor/autoload.php';

use App\Lib\Harvester\Llm\TaphraLlm;
use App\Lib\Harvester\Service\RunServiceFactory;

$datasetId  = $argv[1] ?? '';
$storageDir = $argv[2] ?? '';

if ($datasetId === '' || $storageDir === '') {
    fwrite(STDERR, "usage: php bin/scourjet-plan.php <datasetId> <storageDir>\n");
    exit(1);
}

// Self-hosted: the install's Settings (with the environment as the fallback) put in this process's environment, and its AI in
// force (Settings\SelfHostedBoot): planning needs the AI and a way to read pages (Settings\ProviderSetup::missing), whichever
// providers give them. Hosted: ScourJet's AI key only in the environment; the account's ScourJet key stays in the vault
// beside this storage (the pass reads it there), and a search whose account has none stops here.
$missing = null;
if (\App\Lib\Account\Edition::isHosted()) {
    \App\Lib\Edition\ProcessEnv::apply(\App\Lib\Edition\Extensions::keys()->serverEnvironment());
    if (($why = \App\Lib\Edition\Extensions::keys()->workerKeyMissing($storageDir, 'dataset', $datasetId)) !== null) { $missing = [$why, 'planning_failed']; }
    elseif (!getenv('ANTHROPIC_API_KEY')) { $missing = ['required env var ANTHROPIC_API_KEY is not set', 'llm_unavailable']; }
} else {
    $lacks = \App\Lib\Settings\SelfHostedBoot::apply($storageDir)->missing();
    if ($lacks !== []) { $missing = [implode(' ', $lacks), 'missing_env']; }
}
if ($missing !== null) {
    fwrite(STDERR, "bin/scourjet-plan.php: {$missing[0]}\n");
    // Don't leave the search stuck in `planning`: record the failure so the UI offers Retry.
    try {
        RunServiceFactory::fileBacked($storageDir, null, null, false)->failPlanning($datasetId, $missing[1]);
    } catch (\Throwable $e) {
        fwrite(STDERR, "dataset {$datasetId}: could not record planning failure: {$e->getMessage()}\n");
    }
    exit(1);
}

$global = \App\Lib\Harvester\HarvesterConfig::fromFile(__DIR__ . '/../app/Config/harvester.yml');
\App\Lib\Harvester\HarvesterFactory::configureAi($global);

// No meter of its own: planning counts its AI with its probe (charged with the first pass); a call counted nowhere is said
// in the error log (Llm\Unmetered). MeteredAiCallsTest holds this.
$llm = new TaphraLlm(\App\Lib\Harvester\Llm\Models::fast(), null, 'planner');

// Keep the default SpawnRunDispatcher: SearchLoop::begin starts pass 1 as its own run worker
// (bin/scourjet-run.php), so pause/stop can find and kill it by run id.
$svc = RunServiceFactory::fileBacked($storageDir, $llm, null, null);

try {
    $svc->planAndBegin($datasetId);
    fwrite(STDOUT, "dataset {$datasetId}: planned, search started\n");
} catch (\Throwable $e) {
    fwrite(STDERR, "dataset {$datasetId}: planning failed: {$e->getMessage()}\n");
    exit(1);
}
