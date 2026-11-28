<?php
namespace Test\Service\Engine;

use App\Lib\Harvester\{CampaignOrchestrator, CostMeter, Discoverer, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Domain\{Dataset, DatasetStatus, PlanStatus, PlanVersion};
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\{ScrapeProvider, SerpProvider};
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Service\EngineRunExecutor;
use App\Lib\Harvester\Store\{ArrayRunRecorder, RowSink};
use App\Lib\Harvester\Validators\ValidatorRegistry;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * The operator's search "Remote PHP jobs that require a master's degree" (5939169d076c12db, run
 * 7b2f0fba290909f2) ran its approved plan's site searches greenhouse.io, lever.co and
 * smartrecruiters.com with company=php: boards that do not exist (404). A stored plan's site search
 * for one entity runs only with a name the request states; the others are searched on the web.
 */
final class SiteSearchEntityRunTest extends TestCase
{
    /** What Ujeebu answered when the run read jobs.lever.co/php (the recipe, then the page's markdown). */
    public const LEVER_404 = 'recipe: lever/listing: Ujeebu /scrape returned HTTP 400: {"error_code":404,"errors":[],"message":"Invalid status code from URL: 404","url":"https://jobs.lever.co/php"}; '
        . 'Ujeebu /markdown returned HTTP 400: {"error_code":404,"errors":[],"message":"Invalid status code from URL: 404","url":"https://jobs.lever.co/php"}';

    /**
     * A board the request names that does not exist answers 404: the site search found nothing.
     * It is no refusal: the host is not reported blocked, not paused for the pass (its other
     * pages are read), and the search is not tried again on the next pass.
     */
    public function test_a_site_search_the_site_answers_404_found_nothing_and_its_host_is_not_blocked(): void
    {
        $k = UjeebuKnowledge::fromDir(UjeebuKnowledge::defaultBundleDir());
        $ds = new Dataset('d1', 'w', 'n', 't', 'Remote PHP jobs at Northwind Labs', [['name' => 'job_title', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            ['mode' => 'search', 'entity_type' => 'remote PHP job'], [], [], ['job_title'], [], DatasetStatus::Draft, []);
        $pv = new PlanVersion('p1', 'd1', 1, 1, ['queries' => ['https://jobs.lever.co/acme'], 'inputs' => [
            ['site' => 'lever.co', 'search' => ['company' => 'northwindlabs']],
        ]], PlanStatus::Approved, [], [], [], null, null);
        $reader = new FakePageReader(fn(string $url, int $n) => str_ends_with($url, '/northwindlabs')
            ? new \RuntimeException(str_replace('/php', '/northwindlabs', self::LEVER_404))
            : FakePageReader::page([['job_title' => "PHP developer {$n}a"], ['job_title' => "PHP developer {$n}b"]]));
        $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
        $events = [];
        $result = $this->executor($reader, $k, $serp)->execute($ds, $pv, function ($stage, $type, string $text) use (&$events): void { $events[] = [(string) $type, $text]; }, fn() => null);

        $this->assertSame(['https://jobs.lever.co/northwindlabs', 'https://jobs.lever.co/acme'], array_column($reader->calls, 'url'), 'the host is not paused: its other page is read in the same pass');
        $diag = $result['sourceDiagnostics'];
        $this->assertNotContains('jobs.lever.co', $diag['blocked'], 'a board that does not exist is not a site that blocked us');
        $this->assertSame(['jobs.lever.co'], $diag['not_found']);
        $this->assertArrayNotHasKey('jobs.lever.co', $diag['last_errors']);
        $this->assertSame([], array_filter($events, static fn(array $e): bool => $e[0] === 'error'), 'no error: the search found nothing');
        $this->assertNotEmpty(array_filter($events, static fn(array $e): bool => $e[0] === 'notice' && str_starts_with($e[1], 'Nothing at https://jobs.lever.co/northwindlabs (the site answered that the address does not exist)')));
    }

    public function test_a_stored_plan_s_board_search_on_a_word_of_the_subject_is_never_called(): void
    {
        $k = UjeebuKnowledge::fromDir(UjeebuKnowledge::defaultBundleDir());
        $sources = ['mode' => 'search', 'entity_type' => 'remote PHP job', 'entity_terms' => ['remote PHP jobs']];
        $ds = new Dataset('d1', 'w', 'n', 't', 'Remote PHP jobs, also at Northwind Labs', [['name' => 'job_title', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            $sources, [], [], ['job_title'], [], DatasetStatus::Draft, []);
        $pv = new PlanVersion('p1', 'd1', 1, 1, ['queries' => [], 'inputs' => [
            ['site' => 'greenhouse.io', 'search' => ['company' => 'php']],
            ['site' => 'lever.co', 'search' => ['company' => 'northwindlabs']],
            ['site' => 'remoteok.com', 'search' => ['tag' => 'php']],
        ]], PlanStatus::Approved, [], [], [], null, null);

        $reader = new FakePageReader(fn(string $url, int $n) => FakePageReader::page([['job_title' => "PHP developer {$n}a"], ['job_title' => "PHP developer {$n}b"]]));
        $serp = new class implements SerpProvider {
            public array $asked = [];
            public function search(string $query, array $opts = []): array { $this->asked[] = $query; return []; }
        };
        $exec = $this->executor($reader, $k, $serp);
        $events = [];
        $exec->execute($ds, $pv, function ($stage, $type, string $text) use (&$events): void { $events[] = $text; }, fn() => null);

        $read = array_column($reader->calls, 'url');
        $this->assertNotContains('https://boards.greenhouse.io/php', $read, 'a board named after the subject is never called');
        $this->assertContains('https://jobs.lever.co/northwindlabs', $read, 'a board the request names is');
        $this->assertContains('https://remoteok.com/remote-php-jobs', $read, 'a topic parameter takes the subject as before');
        $this->assertContains('site:greenhouse.io php', $serp->asked, 'its site is searched on the web instead');
        $this->assertNotEmpty(array_filter($events, static fn(string $m): bool => str_contains($m, 'site search greenhouse.io: company=php names one specific company the request does not name')));
    }

    private function executor(FakePageReader $reader, UjeebuKnowledge $k, SerpProvider $serp): EngineRunExecutor
    {
        return new class($reader, $k, $serp) extends EngineRunExecutor {
            public function __construct(private FakePageReader $reader, private UjeebuKnowledge $k, private SerpProvider $serp) {}
            protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
            {
                $none = new class implements Paginator { public function next(string $u, int $p, ?string $h = null): ?string { return null; } };
                $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
                $disc = new Discoverer($this->serp, $this->reader, $none);
                $disc->useKnowledge($this->k);
                return new CampaignOrchestrator($disc, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge(new FakeLlm(), 'm'),
                    new RowEnricher($scrape, 'off'), new CampaignEvaluator((new FakeLlm())->pushExtract(['diminishing_returns' => true, 'next_queries' => []]), 'm'),
                    $sink, new ArrayRunRecorder(), new CostMeter(), $config);
            }
        };
    }
}
