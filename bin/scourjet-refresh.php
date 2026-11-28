<?php
/**
 * Refresh sessions from the command line (App\Lib\Harvester\Refresh; the parked refresh_core): what the Go scheduler calls
 * (go/internal/schedule: its -refresh-cmd), and the operator's look at a dataset's changes.
 *
 *   php bin/scourjet-refresh.php schedules [--storage=DIR]
 *       every dataset whose schedule is on, as one JSON line (RefreshScheduling::schedules): the switch's state, each dataset's
 *       schedule, its last run's start, whether a search of it is active, a refresh's estimate. Each call tells the cron
 *       scheduler that the Go scheduler is alive (RefreshScheduling::HEARTBEAT).
 *   php bin/scourjet-refresh.php start --dataset=ID --occurrence=OCC [--storage=DIR]
 *       the refresh of one schedule occurrence, once (RefreshScheduling::start): one JSON line, its result started, active,
 *       busy, llm_budget or disabled; the same occurrence again answers the same, with "already": true.
 *   php bin/scourjet-refresh.php estimate --dataset=ID [--storage=DIR]
 *       what a refresh of the dataset is expected to cost (from its last runs), one JSON line.
 *   php bin/scourjet-refresh.php changes --dataset=ID [--storage=DIR]
 *       the dataset's latest change set (its counts and rows), pretty JSON; told first if its refresh ended untold.
 *
 * The storage is --storage, else SCOURJET_STORAGE, else storage/scourjet. Prints no key. Exit 0 on an answer, 1 when it
 * failed (one JSON line {"error": ...} on stdout), 2 on a usage error.
 */
require __DIR__ . '/../vendor/autoload.php';
\App\Lib\Production\EnvFile::loadOrExit('bin/scourjet-refresh.php');   // SCOURJET_ENV_FILE, when set

use App\Lib\Harvester\Refresh\{RefreshScheduling, RefreshSessions};
use App\Lib\Harvester\Service\RunServiceFactory;

$cmd = $argv[1] ?? '';
$opt = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--(storage|dataset|occurrence)=(.*)$/', $a, $m) === 1) { $opt[$m[1]] = $m[2]; continue; }
    fwrite(STDERR, "unknown option {$a}\n");
    exit(2);
}
$usage = "usage: php bin/scourjet-refresh.php schedules | start --dataset=ID --occurrence=OCC | estimate --dataset=ID | changes --dataset=ID [--storage=DIR]\n";
if (!in_array($cmd, ['schedules', 'start', 'estimate', 'changes'], true) || ($cmd !== 'schedules' && ($opt['dataset'] ?? '') === '')
    || ($cmd === 'start' && ($opt['occurrence'] ?? '') === '')) {
    fwrite(STDERR, $usage);
    exit(2);
}
$storage = rtrim((string) ($opt['storage'] ?? (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__) . '/storage/scourjet')), '/');
if ((string) getenv('SCOURJET_STORAGE') === '') { putenv('SCOURJET_STORAGE=' . $storage); }   // the workers a start spawns read this storage

$say = static function (array $answer, int $code = 0): never {
    $pretty = !empty($answer['pretty']);
    unset($answer['pretty']);
    echo json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | ($pretty ? JSON_PRETTY_PRINT : 0)), "\n";
    exit($code);
};

try {
    if ($cmd === 'start') {
        // A start spawns the pass worker as the cron scheduler does (the dispatcher), with the AI wired for its planning parts.
        $global = \App\Lib\Harvester\HarvesterConfig::fromFile(__DIR__ . '/../app/Config/harvester.yml');
        if (!\App\Lib\Account\Edition::isHosted()) { \App\Lib\Settings\SelfHostedBoot::apply($storage); }
        \App\Lib\Harvester\HarvesterFactory::configureAi($global);
        $llm = new \App\Lib\Harvester\Llm\TaphraLlm(\App\Lib\Harvester\Llm\Models::fast(), null, 'planner');
        $svc = RunServiceFactory::fileBacked($storage, $llm, null, null);
    } else {
        $svc = RunServiceFactory::fileBacked($storage);
    }
    $scheduling = RefreshScheduling::of($svc);
    if ($scheduling === null) { $say(['error' => 'this service keeps no refresh sessions'], 1); }
    switch ($cmd) {
        case 'schedules':
            $ids = array_map(static fn(string $f): string => basename($f, '.json'), glob($storage . '/datasets/*.json') ?: []);
            $say($scheduling->schedules($ids));
        case 'start':
            $say($scheduling->start((string) $opt['dataset'], (string) $opt['occurrence']));
        case 'estimate':
            $say(RefreshScheduling::estimate($svc, $svc->getDataset((string) $opt['dataset'])));
        case 'changes':
            $id = (string) $opt['dataset'];
            $svc->refresh()?->finish($id);
            $set = $svc->refresh()?->latest($id);
            $say($set === null ? ['dataset' => $id, 'changes' => null, 'on' => RefreshSessions::on()] : $set + ['pretty' => true]);
    }
} catch (\Throwable $e) {
    $say(['error' => $e::class . ': ' . mb_substr($e->getMessage(), 0, 300)], 1);
}
