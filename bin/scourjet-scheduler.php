<?php
/**
 * Scheduler: start the search of every dataset whose schedule is due (ScheduledRuns). Meant to be invoked
 * frequently by cron (e.g. every 15 min). Idempotent — a dataset fires at most once per
 * schedule slot (ScheduleEvaluator) and never while a run is already active.
 *
 * Usage: php bin/scourjet-scheduler.php <storageDir>
 * Env:   same provider/LLM keys as the run worker — they're forwarded to spawned workers.
 */
require __DIR__ . '/../vendor/autoload.php';
\App\Lib\Production\EnvFile::loadOrExit('bin/scourjet-scheduler.php');   // SCOURJET_ENV_FILE, when set

use App\Lib\Harvester\Llm\TaphraLlm;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Harvester\Service\ScheduledRuns;

$storageDir = $argv[1] ?? '';
if ($storageDir === '') {
    fwrite(STDERR, "usage: php bin/scourjet-scheduler.php <storageDir>\n");
    exit(1);
}

// Self-hosted maintenance (scourjet maintenance on, during an upgrade or a backup): nothing is dispatched, nothing written.
if (!\App\Lib\Account\Edition::isHosted() && (new \App\Lib\Local\Maintenance(\App\Lib\Local\LocalConfig::metaDir($storageDir)))->isOn()) {
    fwrite(STDOUT, "scheduler: maintenance is on, nothing dispatched\n");
    exit(0);
}

// Runs read the synced knowledge from UjeebuKnowledge::defaultStorageDir() (SCOURJET_STORAGE, else
// the default storage). Without SCOURJET_STORAGE this storage dir becomes it, for this process and
// the workers it spawns, so the sync below writes where the runs read.
if ((string) getenv('SCOURJET_STORAGE') === '') {
    putenv('SCOURJET_STORAGE=' . $storageDir);
}

// Daily Ujeebu knowledge sync (KnowledgeSync::daily): the stamp records the last *attempt*, so a failing feed is retried
// tomorrow rather than on every scheduler tick; a failed sync never replaces the good copy. The full feed is for installs
// with a Ujeebu key (KnowledgeSync::allowedFor): without one, a self-hosted install keeps the starter set it ships with.
try {
    $sync = \App\Lib\Harvester\Knowledge\KnowledgeSync::daily(
        \App\Lib\Harvester\Knowledge\UjeebuKnowledge::defaultStorageDir(),
        new \App\Lib\Harvester\Http\CurlHttpTransport(30, 10), // per-feed cap: a slow feed must not stall a scheduler tick
        __DIR__ . '/../app/Config/knowledge/ujeebu',
        \App\Lib\Harvester\Knowledge\KnowledgeSync::allowedFor($storageDir)
    );
    if ($sync !== null) {
        fwrite($sync['ok'] ? STDOUT : STDERR, $sync['line'] . "\n");
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "knowledge sync failed: {$e->getMessage()}\n");
}

// Daily model-list refresh for the Settings pickers (Anthropic, OpenAI, Ollama), with the keys the
// workspaces saved plus the environment's. Like the knowledge sync, the stamp records the last
// attempt; a failing provider keeps its last good list.
$modelStamp = rtrim($storageDir, '/') . '/models-last-attempt';
if (time() - (int) @file_get_contents($modelStamp) >= 23 * 3600) {
    @file_put_contents($modelStamp, (string) time());
    try {
        $settingsStore = new \App\Lib\Settings\SettingsStore($storageDir);
        $workspaces = [];
        foreach (glob(rtrim($storageDir, '/') . '/settings/*.json') ?: [] as $f) {
            $workspaces[] = $settingsStore->get(basename($f, '.json'));
        }
        $catalog = new \App\Lib\Settings\ModelCatalog($storageDir, new \App\Lib\Harvester\Http\CurlHttpTransport(10, 5));
        foreach ($catalog->refreshAll(\App\Lib\Settings\ModelCatalog::credentialsAcross($workspaces, getenv())) as $provider => $ok) {
            fwrite($ok ? STDOUT : STDERR, $ok ? "model list refreshed: {$provider}\n" : "model list refresh failed (previous list kept): {$provider}\n");
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, "model list refresh failed: {$e->getMessage()}\n");
    }
}

// Daily: the content check's logs kept only as long as decision 15 says (PolicyRetention: allowed checks and the verdict cache
// 30 days, refused and reviewed text 12 months, severe signals until closed). Its own stamp, the last attempt.
$policyStamp = \App\Lib\Harvester\Policy\ContentPolicy::storageDir() . '/pruned-last-attempt';
if (is_dir(dirname($policyStamp)) && \App\Lib\Clock::now() - (int) @file_get_contents($policyStamp) >= 23 * 3600) {
    @file_put_contents($policyStamp, (string) \App\Lib\Clock::now());
    try {
        $gone = \App\Lib\Harvester\Policy\PolicyRetention::app()->prune();
        if (array_sum($gone) > 0) { fwrite(STDOUT, 'content check logs pruned: ' . json_encode($gone) . "\n"); }
    } catch (\Throwable $e) {
        fwrite(STDERR, 'content check log prune failed: ' . $e::class . "\n");
    }
}

// Daily: what the privacy notice says goes by itself is deleted, in every search, whether or not it runs again (RetentionSweep:
// saved pages cache.delete_after_days after they were read, AI recordings past llm.retention_days, share links once expired or
// revoked, and every file a deleted search left). Its own stamp, the last attempt; before the meter, so it measures what is left.
try {
    $retained = \App\Lib\Harvester\Service\Retention\RetentionSweep::inStorage($storageDir,
        \App\Lib\Harvester\HarvesterConfig::fromFile(__DIR__ . '/../app/Config/harvester.yml'))->daily();
    if ($retained !== null) { fwrite(STDOUT, \App\Lib\Harvester\Service\Retention\RetentionSweep::said($retained) . "\n"); }
} catch (\Throwable $e) {
    fwrite(STDERR, 'retention sweep failed: ' . $e::class . ': ' . $e->getMessage() . "\n");
}

// Daily: every search's storage measured again for Usage, Storage (StorageMeter::daily, its own stamp, the last attempt), since
// saved pages and recordings expire with no run (a run's end measures its own search).
try {
    $measured = \App\Lib\Harvester\Service\Usage\StorageMeter::inStorage($storageDir,
        \App\Lib\Harvester\HarvesterConfig::fromFile(__DIR__ . '/../app/Config/harvester.yml'))->daily(\App\Lib\Clock::now());
    if ($measured !== null) { fwrite(STDOUT, "storage measured: {$measured} search(es)\n"); }
} catch (\Throwable $e) {
    fwrite(STDERR, 'storage meter refresh failed: ' . $e::class . ': ' . $e->getMessage() . "\n");
}

$global = \App\Lib\Harvester\HarvesterConfig::fromFile(__DIR__ . '/../app/Config/harvester.yml');
// Self-hosted: the install's Settings and its AI in force for the passes it starts and its own calls (Settings\SelfHostedBoot).
if (!\App\Lib\Account\Edition::isHosted()) { \App\Lib\Settings\SelfHostedBoot::apply($storageDir); }
\App\Lib\Harvester\HarvesterFactory::configureAi($global);

// No meter of its own: every AI call the scheduler's services make is counted where it is made (a pass start's marks: an
// action's probe); one counted nowhere is said in the error log (Llm\Unmetered). MeteredAiCallsTest holds this.
$llm = new TaphraLlm(\App\Lib\Harvester\Llm\Models::fast(), null, 'planner');
// Dispatcher mode (null): startRun() spawns a detached worker per due dataset.
$svc = RunServiceFactory::fileBacked($storageDir, $llm, null, null);

// The edition's own jobs (Edition\ScheduledJob: hosted, the billing outbox's retries, the key ledger's reaped passes and its
// sweep), each said in its own lines; one that fails does not stop the next. Self-hosted: none.
foreach (\App\Lib\Edition\Extensions::jobs() as $job) {
    try {
        $job->run($svc, static function (string $line, bool $failure): void { fwrite($failure ? STDERR : STDOUT, $line . "\n"); });
    } catch (\Throwable $e) {
        fwrite(STDERR, $job->name() . ' failed: ' . $e::class . "\n");
    }
}

// The data APIs' terms (the parked data_api_terms): every search's values past the expiry their API's terms set are cleared,
// a one-off search's too (Engine\DataApi\ValueExpiry; a search whose rows' next expiry has not come reads no row).
if (\App\Lib\Engine\DataApi\ValueExpiry::on()) {
    foreach (glob(rtrim($storageDir, '/') . '/datasets/*.json') ?: [] as $file) {
        $id = basename($file, '.json');
        try {
            $n = $svc->expireValues($id);
            if ($n > 0) { fwrite(STDOUT, "data API terms: {$n} row(s) of {$id} had values past their expiry cleared\n"); }
        } catch (\Throwable $e) {
            fwrite(STDERR, "value expiry failed for {$id}: " . $e::class . "\n");
        }
    }
}

$scheduled = new ScheduledRuns($svc);
$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

// With the parked refresh_core on, the Go scheduler fires the schedules (go/internal/schedule) while it is alive: it asked for
// them within the last ten minutes (bin/scourjet-refresh.php schedules). Then this loop leaves them to it; else it fires them.
$goOwns = \App\Lib\Harvester\Refresh\RefreshScheduling::goOwnsSchedules(rtrim($storageDir, '/') . '/refresh');
if ($goOwns) { fwrite(STDOUT, "schedules: the Go scheduler fires them (refresh_core on, it asked within 10 minutes)\n"); }

$fired = 0; $checked = 0;
foreach ($goOwns ? [] : (glob(rtrim($storageDir, '/') . '/datasets/*.json') ?: []) as $file) {
    $id = basename($file, '.json');
    try {
        $result = $scheduled->startIfDue($id, $now);
    } catch (\Throwable $e) {
        fwrite(STDERR, "schedule start failed for {$id}: {$e->getMessage()}\n");
        continue;
    }
    if ($result === 'disabled') {
        continue;
    }
    $checked++;
    if ($result === 'started') {
        $fired++;
        fwrite(STDOUT, "scheduled search started: {$id}\n");
    } elseif ($result === 'llm_budget') {
        fwrite(STDOUT, "schedule skipped for {$id}: monthly LLM budget reached\n");
    }
}
// Searches waiting for a slot (harvester.yml worker.max_passes_per_*): started while slots are free.
try {
    $queuedStarted = $svc->searchLoop()?->startQueuedSearches() ?? 0;
    if ($queuedStarted > 0) { fwrite(STDOUT, "queued searches started: {$queuedStarted}\n"); }
} catch (\Throwable $e) {
    fwrite(STDERR, "starting queued searches failed: {$e->getMessage()}\n");
}
fwrite(STDOUT, "scheduler: checked {$checked} enabled dataset(s), fired {$fired}\n");
