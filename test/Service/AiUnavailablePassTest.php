<?php

declare(strict_types=1);

namespace App\Test\Service;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{EngineRunExecutor, RunService, RunServiceFactory, SearchCopy};
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Store\{ArrayRunRecorder, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Production\TempDir;
use App\Test\Support\{CommittedSwitches, FakePageReader};
use PHPUnit\Framework\TestCase;
use Taphra\Ai\AiException;

/**
 * A pass whose reads failed on the AI provider (an outage: 529, in either edition) and that found nothing is no pass without
 * progress: end to end on the app's services and a made-up web, it ends halted (ai_unavailable), the search stops saying so,
 * its sources stay open, two such passes in a row never end the search as used up, and it runs again once the provider is back.
 */
final class AiUnavailablePassTest extends TestCase
{
    use CommittedSwitches;

    private string $dir;
    private FakePageReader $reader;
    private bool $down = true;

    protected function setUp(): void
    {
        $this->clearSwitches();
        \App\Lib\Harvester\Llm\AiProviderFailure::reset();
        $this->dir = TempDir::make('sj_aiunavail_');
        $this->reader = new FakePageReader(fn(string $url): array|\Throwable => $this->down
            // What the page reader throws when the AI read of a page failed on the provider (it keeps the cause).
            ? new \RuntimeException('LLM extraction failed after a retry: AI provider error (HTTP 529): Overloaded', 0, new AiException('AI provider error (HTTP 529): Overloaded'))
            : ['fetched' => true] + FakePageReader::page(match ($url) {
                'https://dir.example/tea' => [['name' => 'Alpha Tea', 'city' => 'Bonn'], ['name' => 'Beta Tea', 'city' => 'Kiel']],
                default => [],
            }));
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        TempDir::remove($this->dir, 'sj_aiunavail_');
    }

    /**
     * @param list<string> $seeds the plan's sources
     * @param bool $answered the pass's other AI calls (its evaluator's) are answered, noted as ScourJet's AI client notes them
     * @return array{RunService, string}
     */
    private function ready(array $seeds = ['https://dir.example/tea'], bool $answered = false): array
    {
        $exec = new class($this->reader, $answered) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader, private bool $answered) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
                $pager = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                return new CampaignOrchestrator(new Discoverer($serp, $this->reader, $pager), new RowNormalizer($config, new ValidatorRegistry()),
                    new RowJudge(new FakeLlm(), 'm'), new RowEnricher($scrape, 'off'),
                    new CampaignEvaluator($this->answered ? new class implements \App\Lib\Harvester\Llm\Llm {
                        public function complete(array $messages, array $opts = []): string { \App\Lib\Harvester\Llm\AiProviderFailure::noteServed(); return ''; }
                        public function extract(array $schema, array $messages, array $opts = []): array
                        {
                            \App\Lib\Harvester\Llm\AiProviderFailure::noteServed();
                            return ['diminishing_returns' => true, 'next_queries' => []];
                        }
                    } : (new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), new CostMeter(), $config);
            }
        };
        $svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false, new FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Tea shops with their city', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'city', 'type' => 'string', 'role' => 'contact'],
        ]);
        $svc->patchDataset($ds->id, static fn(\App\Lib\Harvester\Domain\Dataset $d): array => [
            'budget' => array_merge($d->budget, ['max_rows' => 50, 'max_credits' => 2000, 'max_iterations' => 3])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => $seeds], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        return [$svc, $ds->id];
    }

    private static function state(RunService $svc, string $id): SearchState
    {
        return SearchState::fromArray($svc->getDataset($id)->search);
    }

    /** @return array{0:string,1:int,2:?string} the source's state, failures and last error, as stored */
    private static function source(RunService $svc, string $id, string $url = 'https://dir.example/tea'): array
    {
        foreach ($svc->frontier($id)['cursors'] ?? [] as $c) {
            if ($c['value'] === $url) { return [$c['state'], $c['failures'], $c['last_error']]; }
        }
        throw new \RuntimeException('no source');
    }

    public function test_an_outage_after_answered_reads_never_ends_the_search_and_its_sources_stay_open(): void
    {
        $seeds = array_map(static fn(int $i): string => 'https://s' . $i . '.example/list', range(1, 10));
        foreach ([
            // Self-hosted, the account's credit runs out mid-pass (Taphra's client says the provider's 400), or the provider is overloaded.
            'billing' => new AiException('AI provider error (HTTP 400): Your credit balance is too low to access the Anthropic API. Please go to Plans & Billing to upgrade or purchase credits.'),
            'outage' => new AiException('AI provider error (HTTP 529): Overloaded'),
        ] as $what => $cause) {
            \App\Lib\Harvester\Llm\AiProviderFailure::reset();
            TempDir::remove($this->dir, 'sj_aiunavail_');
            $this->dir = TempDir::make('sj_aiunavail_');
            $answered = 0;
            $up = false;
            // The first six reads are answered (their AI calls noted as ScourJet's client notes them); then every read fails.
            $this->reader = new FakePageReader(static function (string $url) use (&$answered, &$up, $cause): array|\Throwable {
                if (!$up && $answered >= 6) {
                    return new \RuntimeException('LLM extraction failed after a retry: ' . $cause->getMessage(), 0, $cause);
                }
                $answered++;
                \App\Lib\Harvester\Llm\AiProviderFailure::noteServed();
                return ['fetched' => true] + FakePageReader::page([['name' => 'Shop A ' . $url, 'city' => 'Bonn'], ['name' => 'Shop B ' . $url, 'city' => 'Kiel']], 'markdown-llm');
            });
            [$svc, $id] = $this->ready($seeds);
            $svc->searchLoop()->begin($id, ['max_passes' => 10]);

            $state = self::state($svc, $id);
            $this->assertCount(12, $svc->rows($id, ['includeCut' => true]), $what . ': the six answered reads gave their rows');
            $this->assertSame(['stopped', 'ai_unavailable'], [$state->status, $state->error], $what . ': stopped saying why, never done');
            foreach ($svc->runs($id) as $run) {
                $this->assertNotSame('unproductive_sources', $run->summary['stopReason'] ?? null, $what . ': no plateau of sources the AI could not read');
            }
            foreach (array_slice($seeds, 6) as $url) {
                $this->assertSame([Cursor::OPEN, 0], array_slice(self::source($svc, $id, $url), 0, 2), $what . ': ' . $url . ' open, nothing counted against it');
            }
            // The provider is back: the search runs again and reads them.
            $up = true;
            $svc->searchLoop()->resume($id);
            $this->assertCount(20, $svc->rows($id, ['includeCut' => true]), $what . ': every source read once the provider is back');
        }
    }

    public function test_a_source_whose_ai_read_always_times_out_ends_blocked_and_the_search_can_end_done(): void
    {
        // The provider serves the search (its good source's read, its evaluator's calls); one source's page always times out.
        $this->reader = new FakePageReader(static function (string $url): array|\Throwable {
            if ($url === 'https://slow.example/list') {
                return new \RuntimeException('LLM extraction failed after a retry: cURL error: Operation timed out after 120001 milliseconds with 0 bytes received', 0,
                    new AiException('cURL error: Operation timed out after 120001 milliseconds with 0 bytes received'));
            }
            \App\Lib\Harvester\Llm\AiProviderFailure::noteServed();   // its AI read answered, as ScourJet's AI client notes it
            return ['fetched' => true] + FakePageReader::page([['name' => 'Alpha Tea', 'city' => 'Bonn'], ['name' => 'Beta Tea', 'city' => 'Kiel']], 'markdown-llm');
        });
        [$svc, $id] = $this->ready(['https://dir.example/tea', 'https://slow.example/list'], true);
        $svc->searchLoop()->begin($id, ['max_passes' => 10]);

        $state = self::state($svc, $id);
        $this->assertSame(['done', 'exhausted', null], [$state->status, $state->stopReason, $state->error], 'it ends as any search whose sources are used up');
        $this->assertSame([Cursor::BLOCKED, Cursor::MAX_FAILURES], array_slice(self::source($svc, $id, 'https://slow.example/list'), 0, 2), 'the page that always fails is blocked');
        foreach ($svc->runs($id) as $run) {
            $this->assertNotSame('ai_unavailable', $run->haltReason, 'never taken for the provider being down');
        }
        $this->assertCount(Cursor::MAX_FAILURES, $svc->runs($id));
    }

    public function test_two_passes_in_a_row_the_ai_provider_could_not_serve_leave_the_search_stopped_and_able_to_run_again(): void
    {
        [$svc, $id] = $this->ready();
        $svc->searchLoop()->begin($id, ['max_passes' => 10]);
        $this->assertCount(1, $svc->runs($id), 'no further pass on its own');
        $state = self::state($svc, $id);
        $this->assertSame(['stopped', 'ai_unavailable'], [$state->status, $state->error], 'stopped, saying why');
        $run = $svc->runs($id)[0];
        $this->assertSame(['halted', 'ai_unavailable', 'ai_unavailable'], [$run->status->value, $run->haltReason, $run->summary['stopReason']], 'never complete, never no_moves');
        $this->assertSame('The AI that reads the pages was not available, so the search stopped', SearchCopy::errorCause($state->error));
        $this->assertSame('Stopped: the AI that reads the pages was not available', SearchCopy::passEnd($run->haltReason, $run->status->value, $run->summary));

        // The second pass in a row: the same, and the search is still not used up.
        $svc->searchLoop()->resume($id);
        $this->assertCount(2, $svc->runs($id));
        $state = self::state($svc, $id);
        $this->assertSame(['stopped', 'ai_unavailable'], [$state->status, $state->error], 'not done, not exhausted');
        $this->assertNull($state->stopReason);
        $this->assertSame([Cursor::OPEN, 0, null], self::source($svc, $id), 'its source open, nothing counted against it');
        $this->assertSame([true, true], array_values(array_map(static fn(array $p): bool => !empty($p['ai_unavailable']), $state->passLog)),
            'both passes marked: no pass without progress for the decision rules');

        // The provider is back: the search runs again and reads its source.
        $this->down = false;
        $svc->searchLoop()->resume($id);
        $this->assertGreaterThanOrEqual(3, count($svc->runs($id)));
        $names = array_map(static fn($r): string => (string) $r->fields['name'], $svc->rows($id, ['includeCut' => true]));
        sort($names);
        $this->assertSame(['Alpha Tea', 'Beta Tea'], $names);
        $this->assertNotSame('ai_unavailable', self::state($svc, $id)->error);
    }
}
