<?php
/**
 * Which engine runs a search (Engine\EngineChoice): v1, the default, or v2. A search records its own choice in its
 * sources (`engine`); one that records none runs the install's default (harvester.yml engine.default).
 *
 *   php bin/engine-choice.php <search id>          the engine the search runs, and why
 *   php bin/engine-choice.php <search id> v1|v2    record the search's own choice (its next plan and pass use it)
 *
 * A search planned by v1 and switched to v2 runs v1's plan on v2's action loop; draft its plan again (Find more, or a
 * new plan) for v2's own source plan. SCOURJET_STORAGE picks the storage directory (default storage/scourjet).
 * Exit 2 on a usage error, 1 when the search does not exist.
 */
require __DIR__ . '/../vendor/autoload.php';
\App\Lib\Production\EnvFile::loadOrExit('bin/engine-choice.php');   // SCOURJET_ENV_FILE, when set

use App\Lib\Engine\EngineChoice;
use App\Lib\Harvester\Service\RunServiceFactory;

$id = (string) ($argv[1] ?? '');
$set = $argv[2] ?? null;
if ($id === '' || ($set !== null && EngineChoice::valid($set) === null)) {
    fwrite(STDERR, "usage: php bin/engine-choice.php <search id> [v1|v2]\n");
    exit(2);
}
$storage = getenv('SCOURJET_STORAGE') ?: dirname(__DIR__) . '/storage/scourjet';
$svc = RunServiceFactory::fileBacked($storage, null, null, false);
try {
    $ds = $svc->getDataset($id);
} catch (\Throwable $e) {
    fwrite(STDERR, "no search $id in $storage\n");
    exit(1);
}
if ($set !== null) {
    $engine = (string) EngineChoice::valid($set);
    $ds = $svc->patchDataset($id, static fn(\App\Lib\Harvester\Domain\Dataset $d): array => ['sources' => ['engine' => $engine] + $d->sources]);
}
$own = EngineChoice::valid($ds->sources['engine'] ?? null);
$forced = getenv(EngineChoice::ENV);
$why = is_string($forced) && trim($forced) !== '' ? ' (forced by ' . EngineChoice::ENV . ' in this process)' : ($own !== null ? " (the search's own choice)" : ' (the install default)');
echo $id . ': ' . EngineChoice::of($ds->sources) . $why . "\n";
exit(0);
