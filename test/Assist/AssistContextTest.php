<?php
namespace App\Test\Assist;

use App\Lib\Harvester\Assist\AssistContext;
use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, Workbook};
use App\Test\Support\{SearchStates, TestDir};
use PHPUnit\Framework\TestCase;

/**
 * What an answer sees (spec item 17): the search as the page shows it (the plan card's lines, the feed's runs, the newest run's
 * log, the columns, counts and rows, the sites the rows came from), and never more than AssistContext::MAX_CHARS of it.
 */
final class AssistContextTest extends TestCase
{
    private const PREFIX = 'sj_assist_context_';

    private string $dir;
    private RunService $svc;

    protected function setUp(): void
    {
        $this->dir = TestDir::make(self::PREFIX);
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->dir, null, $exec, $dispatcher);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, self::PREFIX);
    }

    private function of(string $id): array
    {
        return (new AssistContext($this->svc))->of($this->svc->getDataset($id), (new Workbook($this->svc))->snapshot($id)['state']);
    }

    public function test_the_context_says_the_plan_the_runs_the_counts_and_the_sources(): void
    {
        $id = SearchStates::done($this->svc, $this->dir, 12, 4, ['cut' => 2, 'queries' => ['bakeries porto', 'padarias porto']]);
        $c = $this->of($id);

        $this->assertSame(['plan', 'runs', 'log', 'columns', 'counts', 'filled', 'rows', 'sources', 'spend'], array_keys($c));
        // What it spent and per row found, as the page says them: a figure asked for is given ready, never the model's arithmetic.
        $state = (new Workbook($this->svc))->snapshot($id)['state'];
        $this->assertSame(array_filter(['so far' => trim((string) $state['spend']['searchText']), 'per row found' => trim((string) $state['perRow'])], 'strlen'), $c['spend']);
        $this->assertArrayHasKey('per row found', $c['spend'], 'a done search with rows and spend has its cost a row');
        $this->assertSame(['name', 'phone', 'website', 'address'], $c['columns']);
        $this->assertSame(['found' => 12, 'complete' => 6, 'kept' => 0, 'cut' => 2, 'runs' => 1], $c['counts'], 'half the rows lack a phone; the cut ones are not found');
        $this->assertSame(['name' => 12, 'phone' => 6, 'website' => 12, 'address' => 12], $c['filled']);
        $this->assertCount(1, $c['runs']);
        $this->assertStringStartsWith('Run 1: done, 12 rows, 6 complete', $c['runs'][0]);
        $this->assertSame(['discover.progress run one line 1', 'discover.progress run one line 2', 'discover.progress run one line 3'], $c['log'], 'the newest run\'s lines, oldest first');
        $this->assertSame('Google Search: "bakeries porto"; Google Search: "padarias porto"', $c['plan']['planned sources'], 'each source with the tool that runs it');
        $this->assertSame('at most 12', $c['plan']['how many rows']);
        $this->assertStringStartsWith('web searches through Ujeebu: ', $c['plan']['tools'], 'the tool named from the catalog and providers.yml');
        $this->assertStringContainsString('AI reads pages and checks rows with ', $c['plan']['reading'], 'how it reads, as configured');
        $this->assertArrayHasKey('request', $c['plan']);
        $this->assertSame(['rows.example: 12 rows'], $c['sources'], 'the found rows only');
        $this->assertCount(12, $c['rows']);
        $this->assertSame(['name', 'phone', 'website', 'address'], array_keys($c['rows'][0]));
        $names = array_column($c['rows'], 'name');
        sort($names);
        $this->assertNotContains('Cut clinic 1', $names, 'a cut row is no found row');
    }

    public function test_the_context_is_bounded(): void
    {
        $id = SearchStates::done($this->svc, $this->dir, 5000, 4, ['logLines' => 300]);
        // The newest rows' cells long (accented words and addresses, which the prompt's JSON writes as they are), and the run's
        // lines too: more than MAX_CHARS of them before it is bounded.
        $repo = new \App\Lib\Harvester\Repository\File\FileRowRepository($this->dir . '/rows');
        foreach (array_slice(array_reverse(Workbook::arrivalOrder($this->svc->rows($id))), 0, AssistContext::ROWS) as $r) {
            $repo->save($r->with(['fields' => array_map(static fn($v): string => $v === '' ? '' : str_repeat('é/', 60), $r->fields)]));
        }
        $events = new \App\Lib\Harvester\Repository\File\FileRunEventRepository($this->dir . '/events');
        $run = $this->svc->runs($id)[0];
        for ($k = 1; $k <= 300; $k++) {
            $events->append(new \App\Lib\Harvester\Domain\RunEvent(bin2hex(random_bytes(8)), $run->id, $events->nextSeq($run->id), gmdate('Y-m-d\\TH:i:s\\Z'),
                \App\Lib\Harvester\Domain\RunStage::Discover, 'progress', 'a long line ' . $k . ' ' . str_repeat('of what it did ', 7), 0.0, []));
        }

        $c = $this->of($id);
        $size = strlen((string) json_encode($c, AssistContext::JSON_FLAGS));
        $this->assertLessThanOrEqual(AssistContext::MAX_CHARS, $size, 'measured as the prompt writes it');
        $this->assertLessThanOrEqual(AssistContext::ROWS, count($c['rows']));
        $this->assertLessThan(AssistContext::ROWS, count($c['rows']), 'the rows went first');
        $this->assertNotSame([], $c['rows']);
        $this->assertGreaterThan(AssistContext::MAX_CHARS - strlen((string) json_encode($c['rows'][0], AssistContext::JSON_FLAGS)) - 2, $size,
            'only the rows it had to drop went: measured with escapes, the accents and slashes would have taken more');
        $this->assertLessThanOrEqual(AssistContext::LOG_LINES, count($c['log']));
        $this->assertStringStartsWith('discover.progress a long line 300 ', end($c['log']), 'the newest lines stay');
        $this->assertSame(5000, $c['counts']['found'], 'the counts are of every row');
        foreach ($c['rows'] as $r) { foreach ($r as $cell) { $this->assertLessThanOrEqual(80, mb_strlen($cell)); } }
        foreach ($c['log'] as $l) { $this->assertLessThanOrEqual(240, mb_strlen($l)); }
    }

    public function test_a_search_with_no_run_has_its_plan_and_nothing_else(): void
    {
        $id = SearchStates::ready($this->svc, $this->dir);
        $c = $this->of($id);
        $this->assertSame([[], [], [], []], [$c['runs'], $c['log'], $c['rows'], $c['sources']]);
        $this->assertSame(['found' => 0, 'complete' => 0, 'kept' => 0, 'cut' => 0, 'runs' => 0], $c['counts']);
        $this->assertSame('Casablanca', $c['plan']['where']);
        $this->assertStringContainsString('pagesjaunes.ma, Google Search: "dentiste casablanca"', $c['plan']['planned sources'], 'a site: search under its site');
        $this->assertStringContainsString('Listing page: dabadoc.com/ma/dentiste/casablanca', $c['plan']['planned sources'], 'a seed with its address');
    }
}
