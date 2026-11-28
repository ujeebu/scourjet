<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{DataApis, DataApiTool};
use App\Lib\Engine\Plan\{Arsenal, SourcePlanDrafter};
use App\Lib\Engine\Run\{ActionLoop, ActionModel, PlanPriors, StopRules};
use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Test\Engine\Run\LoopRig;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * The operator's tenders request end to end, offline (the parked data_apis): a faked planner answer becomes the plan (TED first,
 * the web actions kept), and engine v2's action loop reads TED's recorded answers as the plan's first action, each notice a
 * candidate row through the pass's usual checks (the page pipeline), the plan's web searches after it. Search 52a7da2e03f4deb1
 * kept no row from TED's JavaScript pages; its free API gives the rows with their buyer, deadline, value and link.
 */
final class DataApiPassTest extends TestCase
{
    use CommittedSwitches;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->parked([DataApis::SWITCH]);
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    /** The plan the faked planner answer makes (DataApiPlanTest::ANSWER). @return array<string, mixed> */
    private static function plan(): array
    {
        $root = dirname(__DIR__, 3);
        $k = UjeebuKnowledge::fromDir($root . '/app/Config/knowledge/ujeebu');
        $arsenal = new Arsenal($k, ToolCatalog::fromParts($k, ToolCatalog::curatedFile()), null, null, ProviderCatalog::fromFile($root . '/app/Config/providers.yml'));
        $llm = new class implements \App\Lib\Harvester\Llm\Llm {
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array { return DataApiPlanTest::ANSWER; }
        };
        $fallback = new class implements \App\Lib\Harvester\Service\PlanDrafter {
            public function draft(\App\Lib\Harvester\Domain\Dataset $d, ?\App\Lib\Harvester\Domain\PlanVersion $previous = null, string $hints = ''): array { return []; }
        };
        return (new SourcePlanDrafter($llm, 'm', $fallback, $arsenal))->draft(DataApiPlanTest::tenders());
    }

    /**
     * The pass of the plan on a made-up web (each search finds nothing) and TED's tapes: its roots as the orchestrator joins them.
     *
     * @param array<string, mixed> $budget
     * @return array{0: LoopRig, 1: ActionLoop, 2: TapeTransport, 3: \ArrayObject, 4: DataApiTool}
     */
    private function pass(array $body, array $budget = []): array
    {
        $rig = LoopRig::make([], [], $budget, null, DataApiToolTest::TENDERS);
        $http = new TapeTransport();
        $tool = DataApiTool::forPass($body, $http, $rig->config->schema(), ['serp_lang' => 'en'], $rig->meter, null, static function (float $s): void {});
        $roots = array_map(static fn(string $q): Cursor => Cursor::forInput(new DiscoveryInput('query', $q), [], Cursor::FROM_PLAN), $body['queries']);
        $rig->frontier->syncRoots([...$roots, ...$tool->roots()]);
        $rig->stepper->useDataApis($tool);
        $seen = new \ArrayObject();
        $rig->stepper->onPage(static function (array $candidates, array $meta) use ($seen): void { if (($meta['source'] ?? '') === 'data_api') { foreach ($candidates as $c) { $seen[] = $c; } } });
        $loop = new ActionLoop(new ActionModel(PlanPriors::fromPlanBody($body)), new StopRules());
        $loop->run($rig->parts());
        return [$rig, $loop, $http, $seen, $tool];
    }

    public function test_the_tenders_plan_reads_ted_first_and_keeps_its_notices_with_buyer_deadline_value_and_link(): void
    {
        $body = self::plan();
        [$rig, $loop, $http, $seen, $tool] = $this->pass($body);

        $this->assertCount(2, $http->requests, 'TED\'s two pages, as recorded');
        $this->assertSame(61, $tool->trace()['ted']['records']);
        $rows = array_values($rig->rows->rows);
        // TED publishes a changed procedure as a new notice: 5 of the 61 repeat a procedure's title, buyer and values, and the usual
        // duplicate check merges them into its row (54 titles and buyers; two of those apart by their values).
        $this->assertCount(56, $rows, '56 rows where the web pages gave none');
        $fill = [];
        foreach (['tender_title', 'buyer', 'estimated_value', 'deadline', 'link'] as $col) {
            $fill[$col] = count(array_filter($rows, static fn($r): bool => trim((string) ($r->fields[$col] ?? '')) !== ''));
        }
        $this->assertSame(['tender_title' => 56, 'buyer' => 56, 'estimated_value' => 38, 'deadline' => 56, 'link' => 56], $fill, 'a value only where the notice states one');
        $late = array_filter($rows, static fn($r): bool => (string) $r->fields['deadline'] < '2027-02-01');
        $this->assertSame([], array_values(array_map(static fn($r): string => (string) $r->fields['tender_title'], $late)), 'every deadline on or after 1 February 2027');
        $this->assertSame(56, count(array_unique(array_map(static fn($r): string => (string) $r->fields['link'], $rows))));
        $this->assertStringStartsWith('https://ted.europa.eu/en/notice/-/detail/', (string) $rows[0]->fields['link']);

        // Its family is the API's, tried first by the plan's rank; the web searches ran after it.
        $fams = array_column($loop->trace()['families'], null, 'family');
        $this->assertSame('api', $fams['api:ted']['type']);
        $this->assertGreaterThanOrEqual(56, $fams['api:ted']['rows'], 'its rows, new and merged');
        $this->assertArrayHasKey('search:search', $fams, 'the plan\'s web searches still run');
        // Each candidate's values are its record's, the record its source.
        $this->assertCount(61, $seen);
        foreach ($seen as $c) {
            $this->assertSame('data_api', $c['provenance']['source']);
            $this->assertSame($c['provenance']['record_id'], $c['provenance']['record']['id']);
            $this->assertSame($c['data']['link'], $c['provenance']['url']);
        }
    }

    public function test_a_pass_with_a_row_target_reads_one_page_and_stops_there(): void
    {
        // keep_accepted_rows (on as committed) would store the rest of that page too (KeepAcceptedRowsTest): off here.
        $this->parked([DataApis::SWITCH], ['keep_accepted_rows']);
        [$rig, , $http] = $this->pass(self::plan(), ['target_rows' => 30]);
        $this->assertCount(1, $http->requests, 'the first page holds the 30 rows wanted');
        $this->assertCount(30, $rig->rows->rows);
    }

    public function test_off_the_plan_s_data_api_is_never_asked(): void
    {
        $body = self::plan();
        $this->parked([], [DataApis::SWITCH]);
        $this->assertNull(DataApiTool::forPass($body, new TapeTransport(), [], []), 'switching it off stops a plan\'s data API');
        $rig = LoopRig::make([], [], [], null, DataApiToolTest::TENDERS);
        $this->parked([DataApis::SWITCH]);
        $api = DataApiTool::cursor(DataApis::installed()->get('ted'), DataApiToolTest::FILTERS);
        $rig->frontier->add($api);
        $this->parked([], [DataApis::SWITCH]);
        $this->assertFalse($rig->stepper->eligible($api), 'a data API action left in the frontier waits: no tool reads it');
    }
}
