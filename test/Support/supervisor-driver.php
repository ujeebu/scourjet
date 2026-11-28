<?php
/**
 * Runs App\Lib\Local\Container\Supervisor with stand-in services, for SupervisorTest: `php supervisor-driver.php <config.json>`.
 * The config: services (name => argv), tick (argv or null), limits, stopSignals, events (a file: "quiesce" is appended to it
 * when the supervisor quiesces), bin (the workers' bin directory, under the test's own folder). Its log goes to stderr.
 */
require __DIR__ . '/../../vendor/autoload.php';

use App\Lib\Local\Container\{Supervisor, Workers};

$c = json_decode((string) file_get_contents($argv[1]), true);
$events = (string) $c['events'];
$sup = new Supervisor(
    $c['services'],
    $c['tick'] ?? null,
    static function () use ($events): void { file_put_contents($events, "quiesce\n", FILE_APPEND); },
    static fn(): array => (new Workers((string) $c['bin']))->alive(),
    static function (string $line): void { fwrite(STDERR, $line . "\n"); },
    $c['limits'] ?? [],
    array_map('intval', $c['stopSignals'] ?? []),
);
exit($sup->run());
