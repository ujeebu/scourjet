<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{DataApis, DataApiTool, Filters};
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmRecorder, LlmReplay};
use App\Test\Engine\Run\LoopRig;
use App\Test\Support\{CommittedSwitches, TestDir};
use PHPUnit\Framework\TestCase;

/**
 * The generic data API tool of a pass (Engine\DataApi\DataApiTool, the parked data_apis), on TED's recorded answers: the plan's data
 * API actions are root actions; each step reads one page of records through the run's recording and hands them to the pipeline as
 * candidates; paging ends with the records; a 429 or a 5xx is tried once more after its backoff, a failure that stays is a notice
 * and the action waits for the next pass; a request the API refuses ends the action with its words. No network: the tapes answer.
 */
final class DataApiToolTest extends TestCase
{
    use CommittedSwitches;

    public const TENDERS = ['objective' => 'Open public tenders for IT services issued by public buyers in EU countries',
        'schema' => [['name' => 'tender_title', 'type' => 'text', 'required' => true, 'role' => 'identity'], ['name' => 'buyer', 'type' => 'text'],
            ['name' => 'estimated_value', 'type' => 'price'], ['name' => 'deadline', 'type' => 'date'], ['name' => 'link', 'type' => 'url']],
        'dedup_key' => ['link']];

    /** The IT tenders' filters as the plan check leaves them (the tapes' request). */
    public const FILTERS = ['classification' => ['72'], 'buyer_country' => ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT',
        'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'], 'deadline' => ['from' => '2027-02-01'], 'notice_type' => ['call_for_tenders']];

    private string $dir = '';
    /** @var list<float> the waits asked */
    private array $slept = [];
    private float $now = 1000.0;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->parked([DataApis::SWITCH]);
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
        if ($this->dir !== '') { TestDir::remove($this->dir, 'sj_dataapi_'); }
        $this->restoreSwitches();
    }

    private static function body(): array
    {
        return ['data_apis' => [['api' => 'ted', 'filters' => self::FILTERS, 'label' => 'x', 'why' => 'TED holds them as records']]];
    }

    private function tool(TapeTransport $http, ?\App\Lib\Harvester\CostMeter $meter = null): DataApiTool
    {
        return DataApiTool::forPass(self::body(), $http, self::TENDERS['schema'], ['serp_lang' => 'en'], $meter, null,
            function (float $s): void { $this->slept[] = $s; $this->now += $s; }, fn(): float => $this->now);
    }

    /** @return array{0: \Closure, 1: \ArrayObject} a deliver that keeps what it is given, and what it kept */
    private static function keeper(): array
    {
        $kept = new \ArrayObject();
        return [static function (array $candidates, array $meta) use ($kept): int { $kept[] = ['candidates' => $candidates, 'meta' => $meta]; return count($candidates); }, $kept];
    }

    public function test_off_or_with_no_data_api_in_the_plan_there_is_no_tool_and_on_each_planned_one_is_a_root_action(): void
    {
        $this->parked([], [DataApis::SWITCH]);   // on as committed: off first
        $this->assertNull(DataApiTool::forPass(self::body(), new TapeTransport(), [], []));
        $this->assertSame([], DataApiTool::planned(self::body()));
        $this->parked([DataApis::SWITCH]);
        $this->assertNull(DataApiTool::forPass(['queries' => ['x']], new TapeTransport(), [], []));
        $roots = $this->tool(new TapeTransport())->roots();
        $this->assertCount(1, $roots);
        $c = $roots[0];
        $this->assertTrue(DataApiTool::isApi($c));
        $this->assertSame([Cursor::DATA_API, '', Cursor::FROM_PLAN], [$c->kind, $c->host, $c->origin]);
        $this->assertSame('TED: classification 72; buyer country 27 countries; deadline from 2027-02-01; notice type call_for_tenders', $c->value);
        $this->assertSame(['data_api' => 'ted', 'filters' => self::FILTERS], $c->params);
        // A plan saved with filters the description no longer takes keeps only what it still takes; one with none it needs, nothing.
        $this->assertSame([], DataApiTool::planned(['data_apis' => [['api' => 'ted', 'filters' => ['deadline' => ['from' => '2027-02-01']]], ['api' => 'nope', 'filters' => self::FILTERS]]]));
    }

    public function test_a_step_reads_one_page_of_records_as_candidates_and_the_next_until_the_records_end(): void
    {
        $rig = LoopRig::make([], [], [], null, self::TENDERS);
        $http = new TapeTransport();
        $meter = new \App\Lib\Harvester\CostMeter();
        $tool = $this->tool($http, $meter);
        $c = $tool->roots()[0];
        [$deliver, $kept] = self::keeper();

        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame([50, 2, 1, Cursor::OPEN], [count($kept[0]['candidates']), $c->page, $c->pagesRead, $c->state]);
        $this->assertSame(['source' => 'data_api', 'api' => 'ted', 'query' => $c->value, 'page' => 1, 'url' => 'https://api.ted.europa.eu/v3/notices/search'], $kept[0]['meta']);
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame([11, Cursor::EXHAUSTED], [count($kept[1]['candidates']), $c->state], '61 in all: the second page ends it');
        $this->assertSame([TapeTransport::body('it-eu-p1'), TapeTransport::body('it-eu-p2')], array_column($http->requests, 'body'), 'asked exactly as recorded');
        $this->assertContains('TED gave 61 of its 61 records for classification 72; buyer country 27 countries; deadline from 2027-02-01; notice type call_for_tenders, free and structured, each checked as any row', $rig->notices);
        $this->assertSame(['ted' => ['calls' => 2, 'records' => 61, 'candidates' => 61, 'rows' => 61, 'failures' => 0, 'total' => 61]], $tool->trace());
        $this->assertSame([0, ['data_api:ted' => 0]], [$meter->total(), array_map(static fn($x) => is_array($x) ? (int) ($x['credits'] ?? 0) : (int) $x, $meter->byInstance())],
            'free: nothing spent, the calls named');
        $this->assertSame([0.25], $this->slept, 'the second call spaced from the first (min_interval_ms)');

        // A page read again (shifted by a new notice) gives no record twice.
        $c->state = Cursor::OPEN;
        $c->page = 1;
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertCount(2, $kept, 'nothing new handed on');
    }

    public function test_a_429_or_a_5xx_is_tried_once_more_after_its_backoff(): void
    {
        $rig = LoopRig::make([], [], [], null, self::TENDERS);
        $http = (new TapeTransport())->then(new HttpResponse(429, '{"message":"slow down"}', ['Retry-After' => '3']));
        $tool = $this->tool($http);
        $c = $tool->roots()[0];
        [$deliver, $kept] = self::keeper();
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame([3.0], $this->slept, 'its Retry-After, within max_wait_seconds');
        $this->assertCount(50, $kept[0]['candidates'], 'the second try answered');
        $this->assertSame(0, $c->failures);

        $failing = (new TapeTransport())->then(new HttpResponse(503, 'busy'))->then(new HttpResponse(503, 'busy'));
        $this->slept = [];
        $tool = $this->tool($failing);
        $c = $tool->roots()[0];
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame([2.0], $this->slept, 'its backoff');
        $this->assertSame([Cursor::OPEN, 1, 0], [$c->state, $c->failures, $c->pagesRead], 'it waits for the next pass');
        $this->assertContains('TED\'s page 1 of classification 72; buyer country 27 countries; deadline from 2027-02-01; notice type call_for_tenders could not be read (HTTP 503, tried twice): it is tried again in the next pass', $rig->notices);
        $this->assertSame(1, $tool->trace()['ted']['failures']);

        $down = (new TapeTransport())->then(new \RuntimeException('HTTP POST failed: timeout'))->then(new \RuntimeException('HTTP POST failed: timeout'));
        $tool = $this->tool($down);
        $c = $tool->roots()[0];
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame('TED: HTTP POST failed: timeout', $c->lastError);
    }

    public function test_a_request_the_api_refuses_ends_the_action_with_its_words(): void
    {
        $rig = LoopRig::make([], [], [], null, self::TENDERS);
        $bad = (string) json_encode(TapeTransport::answer('bad-field'));
        $tool = $this->tool((new TapeTransport())->then(new HttpResponse(400, $bad)));
        $c = $tool->roots()[0];
        [$deliver, $kept] = self::keeper();
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame([Cursor::BLOCKED, []], [$c->state, $this->slept], 'never asked again');
        $this->assertCount(0, $kept);
        $this->assertContains("TED refused its request for classification 72; buyer country 27 countries; deadline from 2027-02-01; notice type call_for_tenders: HTTP 400 (QUERY_UNKNOWN_FIELD: Unknown search field 'tender-colour' found in expert query); no record was read from it", $rig->notices);
    }

    public function test_its_calls_go_through_the_run_s_recording_and_a_replay_answers_them_without_the_network(): void
    {
        $this->dir = TestDir::make('sj_dataapi_');
        $rig = LoopRig::make([], [], [], null, self::TENDERS);
        $rec = LlmRecorder::open($this->dir, 'ds1', 'run1', 10 << 20, 90, 100 << 20);
        ActiveLlmTape::swap($rec);
        [$deliver, $live] = self::keeper();
        $tool = $this->tool(new TapeTransport());
        $c = $tool->roots()[0];
        $tool->step($c, 2, $deliver, $rig->events);
        ActiveLlmTape::swap(null);
        $this->assertSame(Cursor::EXHAUSTED, $c->state, 'two pages a step');

        $replay = LlmReplay::fromFiles([LlmRecorder::file($this->dir, 'ds1', 'run1')], LlmReplay::EXACT);
        ActiveLlmTape::swap($replay);
        $offline = (new TapeTransport('none'));
        [$deliver2, $again] = self::keeper();
        $tool = $this->tool($offline);
        $c = $tool->roots()[0];
        $tool->step($c, 2, $deliver2, $rig->events);
        $this->assertSame([], $offline->requests, 'never reached the transport');
        $this->assertSame(array_map(static fn($k) => $k['candidates'], $live->getArrayCopy()), array_map(static fn($k) => $k['candidates'], $again->getArrayCopy()));
        $this->assertSame(2, $replay->stats()['search']['answered_exact']);
    }

    public function test_the_action_key_is_its_api_and_its_filters_whatever_their_order(): void
    {
        $ted = DataApis::installed()->get('ted');
        $this->assertSame(DataApiTool::actionKey('ted', self::FILTERS), DataApiTool::actionKey('TED', array_reverse(self::FILTERS, true)));
        $this->assertStringStartsWith('api:ted:', DataApiTool::actionKey('ted', self::FILTERS));
        $this->assertSame(DataApiTool::cursor($ted, self::FILTERS)->id(), DataApiTool::cursor($ted, self::FILTERS)->id());
        $this->assertSame('TED: classification 72', Filters::label($ted, ['classification' => ['72']]));
        $this->assertSame(['en', 'es', 'de'], [DataApiTool::language([]), DataApiTool::language(['request_language' => 'es-ES']), DataApiTool::language(['serp_lang' => ['deu']])]);
    }
}
