<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion, Template, WorkspaceContext};
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmReplay, LlmTape, LlmCall, LlmAnswer, TaphraLlm};
use App\Lib\Harvester\Port\Default\{CoverageScorer, HeuristicFeasibilityEstimator, PricingCostEstimator, RuleSourceClassifier};
use App\Lib\Harvester\Repository\File\{FileCostRepository, FileDatasetRepository, FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository, FileSteeringProfileRepository};
use App\Lib\Harvester\Steering\FeedbackInterpreter;
use App\Lib\Harvester\Service\{PlanDrafter, RunExecutor, RunServiceFactory, TemplateStore};
use PHPUnit\Framework\TestCase;
use Taphra\Ai\{AI, ProviderInterface};

/**
 * A pass records every LLM call it makes to <storage>/llm-log/<dataset>/<run>.jsonl.gz, and only
 * for the time it runs; a replay's tape, already in place, is never replaced by a recorder.
 */
final class LlmRecordingWiringTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_llmwire_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $p = new class implements ProviderInterface {
            public function complete(array $messages, array $options = []): array { return ['content' => '{"ok":true}', 'usage' => ['input_tokens' => 5, 'output_tokens' => 2]]; }
            public function stream(array $messages, array $options = []): \Generator { yield ''; }
            public function embed($input, array $options = []) { return []; }
            public function getName(): string { return 'scripted'; }
            public function withOutputSchema(array $schema): ProviderInterface { return $this; }
            public function withTools(array $tools): ProviderInterface { return $this; }
        };
        AI::configure(['default_provider' => 'anthropic', 'providers' => ['anthropic' => ['api_key' => '', 'model' => 'x']]]);
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['anthropic' => $p]);
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
        AI::reset();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** One pass whose engine asks the LLM once; the service and the run. A row cut before it, when $marked. */
    private function pass(bool $marked = false, ?string $llmLogDir = null): array
    {
        $exec = new class implements RunExecutor {
            public ?LlmTape $tapeDuring = null;
            public function execute(Dataset $d, PlanVersion $plan, callable $onEvent, callable $onRow): array
            {
                $this->tapeDuring = ActiveLlmTape::get();
                (new TaphraLlm('model-a', null, 'judge'))->extract(['type' => 'object'], [['role' => 'user', 'content' => 'is this a dentist?']]);
                return ['credits' => 0.0];
            }
        };
        $templates = new class implements TemplateStore {
            public function all(): array { return [new Template('leads', 'Leads', [['name' => 'name'], ['name' => 'phone']], [])]; }
            public function get(string $k): ?Template { return $k === 'leads' ? $this->all()[0] : null; }
        };
        $drafter = new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array
            {
                return ['queries' => ['dentists rabat'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []];
            }
        };
        $svc = RunServiceFactory::compose(templates: $templates, datasets: new FileDatasetRepository("{$this->dir}/ds"), plans: new FilePlanVersionRepository("{$this->dir}/pv"),
            drafter: $drafter, feasibility: new HeuristicFeasibilityEstimator(), cost: new PricingCostEstimator(1.0), runs: new FileRunRepository("{$this->dir}/runs"),
            runEvents: new FileRunEventRepository("{$this->dir}/events"), rows: new FileRowRepository("{$this->dir}/rows"), scorer: new CoverageScorer(),
            classifier: new RuleSourceClassifier(), executor: $exec, costRepo: new FileCostRepository("{$this->dir}/cost"), llmLogDir: $llmLogDir ?? "{$this->dir}/llm-log",
            feedbackInterpreter: new FeedbackInterpreter(new TaphraLlm('model-a'), 'model-a'), steering: new FileSteeringProfileRepository("{$this->dir}/steering"));
        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'dentists rabat');
        $svc->approvePlan($svc->draftPlan($ds->id)->id);
        if ($marked) {
            (new FileRowRepository("{$this->dir}/rows"))->save(new DatasetRow('row1', $ds->id, 1, ['name' => 'A blog post', 'phone' => ''], ['host' => 'x.test', 'url' => 'https://x.test/'],
                [], 10, 'cut', 'not a dentist', 'k1'));
        }
        $run = $svc->startRun($ds->id);
        return [$exec, $ds, $run, $svc];
    }

    public function test_a_pass_records_its_llm_calls_under_its_dataset_and_run(): void
    {
        [$exec, $ds, $run] = $this->pass();
        $file = "{$this->dir}/llm-log/{$ds->id}/{$run->id}.jsonl.gz";
        $this->assertFileExists($file);
        $entries = LlmReplay::read($file);
        $this->assertCount(1, $entries);
        $this->assertSame('judge', $entries[0]['purpose']);
        $this->assertSame(['ok' => true], $entries[0]['answer']['parsed']);
        $this->assertNotNull($exec->tapeDuring);
        $this->assertNull(ActiveLlmTape::get(), 'the recorder is put away after the pass');
    }

    public function test_the_marks_interpreted_when_a_run_starts_are_recorded_with_the_run(): void
    {
        $logged = ini_set('error_log', '/dev/null');
        try {
            [, $ds, $run] = $this->pass(true);
        } finally {
            ini_set('error_log', (string) $logged);
        }
        $entries = LlmReplay::read("{$this->dir}/llm-log/{$ds->id}/{$run->id}.jsonl.gz");
        $this->assertSame(['FeedbackInterpreter', 'anonymous'], array_column($entries, 'caller'), 'the interpretation, then the pass');
    }

    public function test_clear_rows_and_delete_remove_the_datasets_recordings(): void
    {
        [, $ds, , $svc] = $this->pass();
        $this->assertDirectoryExists("{$this->dir}/llm-log/{$ds->id}");
        $svc->clearRows($ds->id);
        $this->assertDirectoryDoesNotExist("{$this->dir}/llm-log/{$ds->id}", 'Clear rows: the recorded runs are gone with the rows');

        [, $ds2, , $svc2] = $this->pass();
        $this->assertDirectoryExists("{$this->dir}/llm-log/{$ds2->id}");
        $svc2->deleteDataset($ds2->id);
        $this->assertDirectoryDoesNotExist("{$this->dir}/llm-log/{$ds2->id}", 'Delete: the recorded runs are gone with the dataset');
    }

    public function test_a_recording_that_cannot_be_written_is_said_once_and_flagged_on_the_run(): void
    {
        // The recordings' folder is a file: nothing can be written there.
        file_put_contents("{$this->dir}/not-a-dir", 'x');
        $log = tempnam(sys_get_temp_dir(), 'sj_errlog');
        $logged = ini_set('error_log', $log);
        try {
            [, $ds, $run, $svc] = $this->pass(false, "{$this->dir}/not-a-dir");
        } finally {
            ini_set('error_log', (string) $logged);
        }
        $said = array_values(array_filter(file($log, FILE_IGNORE_NEW_LINES) ?: [], static fn(string $l): bool => str_contains($l, 'LLM recording')));
        @unlink($log);
        $this->assertCount(1, $said, 'said once, on the first failure');
        $run = $svc->getRun($run->id);
        $this->assertTrue($run->summary['recording_incomplete'] ?? false);
        $notices = array_filter($svc->runEvents($run->id), static fn($e): bool => str_contains($e->message, 'recording'));
        $this->assertNotEmpty($notices, 'Activity says the recording is incomplete');
    }

    public function test_a_replay_tape_in_place_is_kept_and_nothing_is_recorded(): void
    {
        $replay = new class implements LlmTape {
            public int $calls = 0;
            public function play(LlmCall $call, callable $live): LlmAnswer { $this->calls++; return new LlmAnswer('{}', ['replayed' => true], 1, 1, true); }
        };
        ActiveLlmTape::swap($replay);
        [$exec] = $this->pass();
        $this->assertSame($replay, $exec->tapeDuring);
        $this->assertSame(1, $replay->calls);
        $this->assertSame([], glob("{$this->dir}/llm-log/*/*") ?: []);
        $this->assertSame($replay, ActiveLlmTape::get());
    }
}
