<?php

namespace Test\Service;

use App\Lib\Harvester\Service\RunServiceFactory;

use App\Lib\Harvester\Domain\{WorkspaceContext, Dataset, PlanVersion, RunStage};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRunRepository, FileRunEventRepository, FileRowRepository, FileCostRepository};
use App\Lib\Harvester\Port\Default\{HeuristicFeasibilityEstimator, PricingCostEstimator, CoverageScorer, RuleSourceClassifier};
use App\Lib\Harvester\Service\{RunService, RunEventStream, TemplateStore, PlanDrafter, RunExecutor};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Domain\Template;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for RunEventStream::frames() — network-free, no HTTP.
 */
final class RunEventStreamTest extends TestCase
{
    private string $dir;
    private RunService $svc;
    private string $runId;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_stream_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);

        $this->svc = $this->buildService();
        $this->runId = $this->setupCompletedRun();
    }

    protected function tearDown(): void
    {
        // Clean up temp dir
        $this->rmdir($this->dir);
    }

    private function rmdir(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $path . DIRECTORY_SEPARATOR . $entry;
            is_dir($full) ? $this->rmdir($full) : unlink($full);
        }
        rmdir($path);
    }

    private function buildService(): RunService
    {
        $llm = new FakeLlm();
        $llm->pushExtract([
            'summary'          => 'test summary',
            'blanket_guidance' => 'guidance',
            'pattern_rules'    => [],
            'row_marks'        => [],
        ]);

        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array {
                $onEvent(RunStage::Search,  'progress', 'searching',  3.0, ['provider' => 'serp']);
                $onEvent(RunStage::Extract, 'done',     'extracted',  1.5, ['provider' => 'ujeebu']);
                $onRow(['name' => 'Dr Test', 'phone' => '+212522000001'], ['host' => 'test.ma', 'url' => 'https://test.ma']);
                return ['credits' => 0.5];
            }
        };

        $templates = new class implements TemplateStore {
            public function all(): array { return [new Template('leads', 'Leads', [['name' => 'name'], ['name' => 'phone']], ['test.ma'])]; }
            public function get(string $k): ?Template { return $k === 'leads' ? $this->all()[0] : null; }
        };

        $drafter = new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ""): array {
                return ['queries' => ['dentists'], 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []];
            }
        };

        return RunServiceFactory::compose(
            templates: $templates,
            datasets: new FileDatasetRepository($this->dir . '/ds'),
            plans: new FilePlanVersionRepository($this->dir . '/pv'),
            drafter: $drafter,
            feasibility: new HeuristicFeasibilityEstimator(),
            cost: new PricingCostEstimator(1.0),
            runs: new FileRunRepository($this->dir . '/runs'),
            runEvents: new FileRunEventRepository($this->dir . '/events'),
            rows: new FileRowRepository($this->dir . '/rows'),
            scorer: new CoverageScorer(),
            classifier: new RuleSourceClassifier(),
            executor: $exec,
            costRepo: new FileCostRepository($this->dir . '/cost'),
        );
    }

    private function setupCompletedRun(): string
    {
        $svc = $this->svc;

        $ds = $svc->createDataset(WorkspaceContext::default(), 'leads', 'dentists test');
        $plan = $svc->draftPlan($ds->id);
        $svc->approvePlan($plan->id);
        $run = $svc->startRun($ds->id);

        return $run->id;
    }

    public function test_frames_yields_events_then_done(): void
    {
        $frames = iterator_to_array(RunEventStream::frames($this->svc, $this->runId, 0, 5, 0));

        $this->assertNotEmpty($frames, 'Expected at least one frame');

        // Every frame is a valid JSON string
        foreach ($frames as $frame) {
            $this->assertIsString($frame);
            $decoded = json_decode($frame, true);
            $this->assertIsArray($decoded, "Frame is not valid JSON: {$frame}");
        }

        // Decode all frames
        $decoded = array_map(fn($f) => json_decode($f, true), $frames);

        // The last frame must be type=done with a terminal status
        $last = $decoded[array_key_last($decoded)];
        $this->assertSame('done', $last['type'], 'Last frame must be type=done');
        $this->assertContains($last['status'], ['complete', 'halted', 'failed'], 'Done status must be terminal');

        // All frames except the last must be type=runevent with ascending numeric seq
        $runEvents = array_slice($decoded, 0, -1);
        $this->assertNotEmpty($runEvents, 'Expected at least one runevent frame');

        $prevSeq = -1;
        foreach ($runEvents as $i => $ev) {
            $this->assertSame('runevent', $ev['type'], "Frame {$i} must be type=runevent");
            $this->assertIsInt($ev['seq'], "Frame {$i} seq must be int");
            $this->assertGreaterThan($prevSeq, $ev['seq'], "Frame {$i} seq must be ascending");
            $prevSeq = $ev['seq'];
        }
    }

    public function test_sentinel_minus_one_includes_first_event_seq_zero(): void
    {
        // Regression: seqs are 0-based and the generator yields seq > sinceSeq.
        // With the -1 sentinel (the "seen nothing yet" value used on first
        // connect), the very first event (seq 0) MUST be delivered. A sinceSeq
        // of 0 would silently drop it.
        $frames  = iterator_to_array(RunEventStream::frames($this->svc, $this->runId, -1, 5, 0));
        $decoded = array_map(fn($f) => json_decode($f, true), $frames);

        $seqs = array_values(array_filter(
            array_map(fn($d) => $d['type'] === 'runevent' ? $d['seq'] : null, $decoded),
            fn($s) => $s !== null
        ));
        $this->assertContains(0, $seqs, 'First event (seq 0) must be delivered with the -1 sentinel');
    }

    public function test_since_seq_skips_seen(): void
    {
        // Using a very high sinceSeq means no events will pass the filter
        $frames = iterator_to_array(RunEventStream::frames($this->svc, $this->runId, 99999, 5, 0));

        $this->assertCount(1, $frames, 'Should yield exactly one frame when all events are skipped');

        $decoded = json_decode($frames[0], true);
        $this->assertSame('done', $decoded['type'], 'The only frame must be type=done');
        $this->assertContains($decoded['status'], ['complete', 'halted', 'failed']);
    }
}
