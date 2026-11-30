<?php
/**
 * The app on a real php -S server for the steering browser test (test/Http/SteeringClarityBrowserTest): the app's own
 * router and pipeline, with a RunService on the test's storage (SCOURJET_STORAGE) whose AI reads a steering note the way
 * the interpreter answers it (its guidance is the note), whose passes are left queued for the test to run (no worker
 * process is started), and that reads no page; with an assistant.json in the storage, the engine's assistant scripted
 * from it (ScriptedAssistant); else, with a plan-assistant.json, the plan-and-data assistant (Assist\PlanDataAssistant) over
 * this AI, which answers its call (the schema has answer_kind) with that file. Everything else is the app as it runs.
 *
 * A message after a run (the steer reading's call: its schema has handling) is answered with the storage's steer-reading.json
 * (SteerAsk; none: a change read as it is when change-reading.json is there, else a note).
 * A change in words (the change interpreter's call: its schema has searches_drop) is answered with the storage's
 * change-reading.json: the reading itself, or, when it holds by_change, the reading kept there under the change's words
 * (none kept: no answer). With a change-down file in the storage the AI does not answer it (RuntimeException). A request
 * carrying X-Sj-Test-Status: 5xx gets that status and nothing else.
 *
 *   php -S 127.0.0.1:0 -t app/Static test/Support/steer-test-router.php
 */
if (php_sapi_name() === 'cli-server') {
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($path !== '/' && is_file(__DIR__ . '/../../app/Static' . $path)) { return false; }
}
// A request a browser test sent with X-Sj-Test-Delay (ms, at most 10 s) is answered that much later, as a slow server
// (InFlightBrowserTest: what a request on its way holds back, and one given up).
$late = min(10000, max(0, (int) ($_SERVER['HTTP_X_SJ_TEST_DELAY'] ?? 0)));
if ($late > 0) { usleep($late * 1000); }
// A request a browser test sent with X-Sj-Test-Status (a status of 500 to 599) is answered with it, as a server that broke
// (SendEchoBrowserTest: what a failed send leaves on the page).
$broke = (int) ($_SERVER['HTTP_X_SJ_TEST_STATUS'] ?? 0);
if ($broke >= 500 && $broke <= 599) { http_response_code($broke); echo 'Broken on purpose'; return; }
require_once __DIR__ . '/../../vendor/autoload.php';

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Repository\File\FileCancellationStore;
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunServiceFactory, RunServiceProvider};

$storage = (string) getenv('SCOURJET_STORAGE');
$llm = new class($storage) implements \App\Lib\Harvester\Llm\Llm {
    public function __construct(private readonly string $storage) {}
    public function complete(array $messages, array $opts = []): string { return ''; }
    public function extract(array $schema, array $messages, array $opts = []): array
    {
        $user = (string) (end($messages)['content'] ?? '');
        if (isset($schema['properties']['searches_drop'])) { return $this->reading($user); }
        if (isset($schema['properties']['handling'])) { return $this->steerReading($user); }
        if (isset($schema['properties']['answer_kind'])) {
            $answer = json_decode((string) @file_get_contents($this->storage . '/plan-assistant.json'), true);
            return is_array($answer) ? $answer : throw new \RuntimeException('no answer');
        }
        $note = preg_match('/BLANKET GUIDANCE: (.*)/', $user, $m) ? trim($m[1]) : '';
        return ['guidance' => $note, 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []];
    }

    /**
     * The test's reading of a message after a run (Steering\SteerReader, its MESSAGE line): the storage's steer-reading.json (the
     * reading, or by_words: the reading kept under the message's words); else a change read as it is (no question) when the test
     * scripted a change's reading (change-reading.json), else a note, the path a message after a run took before.
     */
    private function steerReading(string $user): array
    {
        $file = json_decode((string) @file_get_contents($this->storage . '/steer-reading.json'), true);
        $words = preg_match('/^MESSAGE: (.*)$/m', $user, $m) === 1 ? trim($m[1]) : '';
        if (is_array($file)) {
            $r = isset($file['by_words']) ? ($file['by_words'][$words] ?? null) : $file;
            if (is_array($r)) { return $r; }
        }
        $change = is_file($this->storage . '/change-reading.json');
        return ['handling' => $change ? 'change' : 'note', 'touches' => $change ? ['what_counts'] : [], 'questions' => [], 'language' => 'en'];
    }

    /** The test's reading of the change the interpreter's message ends with (its CHANGE line). */
    private function reading(string $user): array
    {
        if (is_file($this->storage . '/change-down')) { throw new \RuntimeException('no answer'); }
        $file = json_decode((string) @file_get_contents($this->storage . '/change-reading.json'), true);
        if (!is_array($file)) { throw new \RuntimeException('no answer'); }
        if (!isset($file['by_change'])) { return $file; }
        $words = preg_match('/^CHANGE: (.*)$/m', $user, $m) === 1 ? trim($m[1]) : '';
        return is_array($file['by_change'][$words] ?? null) ? $file['by_change'][$words] : throw new \RuntimeException('no answer');
    }
};
$dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
$exec = new class implements RunExecutor {
    public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
};
// The row-kind net on this AI too (it answers it with no verdict): a change applied after a run judges the rows found so far again.
RunServiceProvider::set(RunServiceFactory::fileBacked($storage, $llm, $exec, $dispatcher, new FileCancellationStore($storage . '/cancel'),
    kindCheck: new \App\Lib\Harvester\Judge\KindCheck($llm, 'test-model')));
// The engine's assistant, scripted, where the test wrote its replies (test/Support/ScriptedAssistant.php); else none.
if (is_file($storage . '/assistant.json')) {
    \App\Lib\Harvester\Service\AssistantProvider::set(new \App\Test\Support\ScriptedAssistant($storage . '/assistant.json'));
} elseif (is_file($storage . '/plan-assistant.json')) {
    \App\Lib\Harvester\Service\AssistantProvider::set(\App\Lib\Harvester\Assist\PlanDataAssistant::of(RunServiceProvider::resolve()));
}

require __DIR__ . '/../../app/Static/router.php';
