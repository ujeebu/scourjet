<?php
/**
 * The app on a real php -S server for a first look planned again from the plan card (test/Http/FirstLookBrowserTest): the app's
 * own router and pipeline, with a RunService on the test's storage (SCOURJET_STORAGE, laid out as RunServiceFactory::fileBacked
 * lays it out, so the searches the test seeded are this server's) whose planning runs in the request and is scripted, as its
 * passes and its AI are, from files the test writes there:
 *
 *   reading.json  the request's reading, when one is made (a choice the person made on the card plans with no reading again)
 *   kinds.json    the row-kind net's verdicts by a row's name: [its kind, "yes" | "no" | "unsure"] (a row not named: "yes")
 *   passes.json   the rows each pass of a search writes, by the session's pass number: [[name, website, what it does, open source]]
 *
 * The setup and the plan are drafted from the reading as a planner would (the request's columns, one search). Nothing else is
 * faked: the plan card, the first look, the row checks and the marks are the app's. No network.
 *
 *   php -S 127.0.0.1:0 -t app/Static test/Support/look-replan-router.php
 */
if (php_sapi_name() === 'cli-server') {
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($path !== '/' && is_file(__DIR__ . '/../../app/Static' . $path)) { return false; }
}
// A request a browser test sent with X-Sj-Test-Delay (ms, at most 10 s) is answered that much later (its spinner shows).
$late = min(10000, max(0, (int) ($_SERVER['HTTP_X_SJ_TEST_DELAY'] ?? 0)));
if ($late > 0) { usleep($late * 1000); }
require_once __DIR__ . '/../../vendor/autoload.php';

use App\Lib\Credits\CreditsService;
use App\Lib\Harvester\Domain\{Dataset, PlanVersion, RunStage, Template};
use App\Lib\Harvester\Port\Default\{CoverageScorer, HeuristicFeasibilityEstimator, PricingCostEstimator, RuleSourceClassifier};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FileCostRepository, FileDatasetRepository, FileFrontierRepository, FilePlanVersionRepository, FileRunEventRepository, FileRunRepository, FileSteeringProfileRepository};
use App\Lib\Harvester\Service\{ConfigTemplateStore, InlineSearchStarter, PageCacheService, PlanDrafter, RunExecutor, RunServiceFactory, RunServiceProvider, UnderstoodSynthesizer};
use App\Lib\Harvester\Understanding\{Assignment, AssignmentReader, Understander};
use App\Lib\Settings\SettingsStore;

$storage = (string) getenv('SCOURJET_STORAGE');
$file = static fn(string $name): array => (array) (json_decode((string) @file_get_contents($storage . '/' . $name), true) ?: []);

// The reading's and the row-kind net's AI, from the files.
$llm = new class($file) implements \App\Lib\Harvester\Llm\Llm {
    public function __construct(private readonly \Closure $file) {}
    public function complete(array $messages, array $opts = []): string { return ''; }
    public function extract(array $schema, array $messages, array $opts = []): array
    {
        if (!isset($schema['properties']['verdicts'])) { return ($this->file)('reading.json'); }
        $kinds = ($this->file)('kinds.json');
        $user = (string) (end($messages)['content'] ?? '');
        $rows = preg_match('/^ROWS: (.*)$/m', $user, $m) === 1 ? (array) json_decode($m[1], true) : [];
        $verdicts = [];
        foreach ($rows as $r) {
            $name = (string) ($r['data']['name'] ?? '');
            [$kind, $same] = $kinds[$name] ?? ['web data collection tool', 'yes'];
            $verdicts[] = ['index' => (int) $r['index'], 'row_kind' => $kind, 'same_kind' => $same, 'quote' => (string) ($r['data']['what_it_does'] ?? $name),
                'confidence' => 0.95, 'meets' => $same === 'no' ? 'no' : 'yes', 'qualifier_quote' => (string) ($r['data']['what_it_does'] ?? $name)];
        }
        return ['verdicts' => $verdicts];
    }
};
$synthesizer = new class implements UnderstoodSynthesizer {
    public function synthesize(string $prompt, ?Template $hint, array $requiredColumns = [], ?string $location = null): array { return self::setup($prompt, []); }
    public function synthesizeUnderstood(string $prompt, ?Template $hint, array $requiredColumns, Assignment $assignment, ?string $location = null): array
    {
        return self::setup($prompt, $assignment->applyToSources(['search_terms' => ['tools that build tables from the web', 'Exa Websets alternatives']]));
    }
    private static function setup(string $prompt, array $sources): array
    {
        return ['name' => 'Tablewise providers', 'objective' => $prompt, 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true],
            ['name' => 'website', 'type' => 'string'], ['name' => 'what_it_does', 'type' => 'string'], ['name' => 'open_source', 'type' => 'string']],
            'sources' => ['mode' => 'search'] + $sources, 'providers' => [], 'dedupKey' => ['name'], 'budget' => []];
    }
};
$drafter = new class implements PlanDrafter {
    public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array
    {
        return ['queries' => (array) ($d->sources['search_terms'] ?? ['web data tools']), 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => [],
            'entity_type' => (string) ($d->sources['entity_type'] ?? '')] + (isset($d->sources['understanding']) ? ['understanding' => $d->sources['understanding']] : []);
    }
};
$executor = new class($file) implements RunExecutor {
    public function __construct(private readonly \Closure $file) {}
    public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
    {
        $rows = (array) (($this->file)('passes.json')[(int) ($d->search['passes'] ?? 0)] ?? []);
        $onEvent(RunStage::Discover, 'progress', 'Reading producthunt.com page 1: ' . count($rows) . ' new', 12.0, []);
        foreach ($rows as $r) { $onRow(['name' => $r[0], 'website' => $r[1], 'what_it_does' => $r[2], 'open_source' => $r[3]], ['url' => 'https://' . $r[1] . '/', 'host' => $r[1]]); }
        return ['credits' => 12.0, 'stopReason' => 'target_reached'];
    }
};
$svc = null;
$svc = RunServiceFactory::compose(
    templates: new ConfigTemplateStore(),
    datasets: new FileDatasetRepository($storage . '/datasets'),
    plans: new FilePlanVersionRepository($storage . '/plans'),
    runs: new FileRunRepository($storage . '/runs'),
    runEvents: new FileRunEventRepository($storage . '/events'),
    rows: new \App\Lib\Harvester\Repository\RowStores($storage . '/rows'),
    drafter: $drafter,
    feasibility: new HeuristicFeasibilityEstimator(),
    cost: new PricingCostEstimator(),
    scorer: new CoverageScorer(),
    classifier: new RuleSourceClassifier(),
    executor: $executor,
    costRepo: new FileCostRepository($storage . '/cost'),
    steering: new FileSteeringProfileRepository($storage . '/steering'),
    cancellation: new FileCancellationStore($storage . '/cancel'),
    synthesizer: $synthesizer,
    lockDir: $storage . '/locks',
    credits: new CreditsService(null, null, $storage),
    frontiers: new FileFrontierRepository($storage . '/frontier'),
    pageCache: new PageCacheService($storage . '/cache'),
    settings: new SettingsStore($storage),
    searchStarter: new InlineSearchStarter(static function () use (&$svc) { return $svc; }),
    labels: new \App\Lib\Harvester\Feedback\LabelStore($storage . '/labels'),
    understander: new Understander(new AssignmentReader($llm, 'm')),
    kindCheck: new \App\Lib\Harvester\Judge\KindCheck($llm),
);
RunServiceProvider::set($svc);

require __DIR__ . '/../../app/Static/router.php';
