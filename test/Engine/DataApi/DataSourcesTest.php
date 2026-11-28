<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Edition\Extensions;
use App\Lib\Engine\DataApi\{ApiDescription, DataApiEstimate, DataApiPrice, DataApis, DataApiTool, DataUse, InstallSources};
use App\Lib\Engine\Plan\{Arsenal, PlanCheck, SourcePlan};
use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Service\PlanSources;
use App\Lib\Harvester\Service\Spend\SpendParts;
use App\Test\Engine\Run\LoopRig;
use App\Test\Support\{CommittedSwitches, PricedDataApis};
use PHPUnit\Framework\TestCase;

/**
 * Which data APIs a search may read and what a call costs, as the edition says (docs/self-hosted/data-sources.md): self-hosted,
 * the ones turned on in Settings > Data sources (InstallSources: keyless ones on by default, keyed ones once their key is set,
 * a switch wins), seen by the planner, the plan check, the plan card and refused by a pass server-side; each call priced by the
 * billing point (self-hosted the provider's own cost, free for every shipped API; an edition that bills credits: its credits on
 * the pass's meter, a cost line of its own, "Data APIs", and in the estimate before a run). No network: the tapes answer.
 */
final class DataSourcesTest extends TestCase
{
    use CommittedSwitches;

    private string|false $edition = false;
    private string|false $github = false;
    private string|false $youtube = false;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->parked([DataApis::SWITCH], ['planner_crawl', 'multi_country_reading']);
        $this->edition = getenv('SCOURJET_EDITION');
        $this->github = getenv('SJ_GITHUB_TOKEN');
        $this->youtube = getenv('SJ_YOUTUBE_API_KEY');
        putenv('SCOURJET_EDITION=self-hosted');
        putenv('SJ_GITHUB_TOKEN');
        putenv('SJ_YOUTUBE_API_KEY');
    }

    protected function tearDown(): void
    {
        InstallSources::use(null);
        Extensions::swap('billing', null);
        putenv($this->edition === false ? 'SCOURJET_EDITION' : 'SCOURJET_EDITION=' . $this->edition);
        putenv($this->github === false ? 'SJ_GITHUB_TOKEN' : 'SJ_GITHUB_TOKEN=' . $this->github);
        putenv($this->youtube === false ? 'SJ_YOUTUBE_API_KEY' : 'SJ_YOUTUBE_API_KEY=' . $this->youtube);
        $this->restoreSwitches();
    }

    private static function arsenal(): Arsenal
    {
        $root = dirname(__DIR__, 3);
        $k = UjeebuKnowledge::fromDir($root . '/app/Config/knowledge/ujeebu');
        return new Arsenal($k, ToolCatalog::fromParts($k, ToolCatalog::curatedFile()), null, null, ProviderCatalog::fromFile($root . '/app/Config/providers.yml'));
    }

    private static function ted(array $with = []): ApiDescription
    {
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/app/Config/data_apis/ted.json'), true);
        return ApiDescription::fromArray(array_replace_recursive($d, $with));
    }

    private static function body(): array
    {
        return ['data_apis' => [['api' => 'ted', 'filters' => DataApiToolTest::FILTERS, 'label' => 'x', 'why' => 'TED holds them as records']]];
    }

    public function test_keyless_sources_are_on_by_default_keyed_ones_once_their_key_is_set_and_a_switch_wins(): void
    {
        $all = DataApis::installed();
        $d = InstallSources::defaults();
        $this->assertSame([true, true, false], [$d->offers($all->get('ted')), $d->offers($all->get('openalex')), $d->offers($all->get('github'))],
            'TED takes no key, OpenAlex an optional one, GitHub needs its key');
        $this->assertTrue($d->on($all->get('github'), true), 'once its key is set');
        putenv('SJ_GITHUB_TOKEN=github_pat_made_up_for_the_test');
        $this->assertTrue($d->offers($all->get('github')));

        $s = InstallSources::fromSettings(['data_sources' => ['ted' => ['on' => false], 'github' => ['on' => false], 'arxiv' => ['key' => 'x']]]);
        $this->assertSame([false, false, true, null], [$s->offers($all->get('ted')), $s->offers($all->get('github')), $s->offers($all->get('arxiv')), $s->switched('arxiv')],
            'a switch wins over the default and the key; a row with no switch is at its default');
        $this->assertNull($s->conflict($all->get('ted'), DataUse::with(DataUse::RESALE)), 'self-hosted: the terms are the person\'s to keep');
        $this->assertSame(count($all->all()) - 3, count(DataApis::installed()->offeredBy($s)->all()), 'TED and GitHub switched off, YouTube with no key');
    }

    public function test_the_planner_the_plan_check_the_plan_card_and_a_pass_see_only_the_sources_turned_on(): void
    {
        $this->assertSame(['ted'], array_map(static fn($a): string => $a->id(), self::arsenal()->forSearch(DataApiPlanTest::tenders())->dataApis()), 'on by default');
        $this->assertCount(1, DataApiTool::planned(self::body()));

        InstallSources::use(InstallSources::fromSettings(['data_sources' => ['ted' => ['on' => false]]]));
        $a = self::arsenal()->forSearch(DataApiPlanTest::tenders());
        $this->assertSame([], $a->dataApis(), 'the planner is not offered it');
        $this->assertStringNotContainsString('DATA APIS', $a->promptText());
        $check = new PlanCheck($a, 40);
        $answer = DataApiPlanTest::ANSWER;
        $plan = $check->check(SourcePlan::fromAnswer($answer), DataApiPlanTest::REQUEST);
        $this->assertNotContains('data_api', array_column($plan->actions, 'tool'));
        $this->assertContains('Left out TED: it is off in Settings > Data sources, or its key is not set', $check->notes());
        // A plan made while it was on: a pass refuses it, server-side, and the plan card lists no line for it.
        $this->assertSame([], DataApiTool::planned(self::body()));
        $this->assertNull(DataApiTool::forPass(self::body(), new TapeTransport(), DataApiToolTest::TENDERS['schema'], []));
        $this->assertSame([], (new PlanSources(ToolCatalog::fromParts(null, ToolCatalog::curatedFile()), 10))->of(self::body()));

        InstallSources::use(InstallSources::fromSettings(['data_sources' => ['ted' => ['on' => true]]]));
        $this->assertCount(1, DataApiTool::planned(self::body()), 'on again: read');
    }

    public function test_a_call_s_price_as_the_planner_the_plan_card_and_the_meter_read_it(): void
    {
        $own = DataApiPrice::own(self::ted());
        $this->assertSame(['Free (no credit)', 'free', true, 0, 0.0], [$own->words(), $own->short(), $own->free(), $own->creditsFor(50), $own->usdFor(50)]);
        $five = DataApiPrice::credits(5);
        $this->assertSame(['5 credits a call', '5 credits a call', false, 5, 5], [$five->words(), $five->short(), $five->free(), $five->creditsFor(50), $five->detailCredits(0)]);
        $perRecord = DataApiPrice::credits(0, 0.15);
        $this->assertSame(['0.15 credits a record', 8, 0], [$perRecord->words(), $perRecord->creditsFor(50), $perRecord->creditsFor(0)], '7.5 rounded up a call');
        $this->assertSame('3 credits a call and 0.1 a record', DataApiPrice::credits(3, 0.1)->words());
        $this->assertSame('1 credit a call', DataApiPrice::credits(1)->words());

        // A paid API's own price (cost.paid), self-hosted: on the person's key, shown and counted in dollars, never in credits.
        $paid = DataApiPrice::own(self::ted(['cost' => ['paid' => ['per' => 'call', 'price' => 0.002, 'unit' => 'usd']]]));
        $this->assertSame(["\$0.002 a call (the provider's own price)", '$0.002 a call, its own price', 0, 0.002], [$paid->words(), $paid->short(), $paid->creditsFor(50), $paid->usdFor(50)]);
        $byRecord = DataApiPrice::own(self::ted(['cost' => ['paid' => ['per' => 'record', 'price' => 0.0001, 'unit' => 'USD']]]));
        $this->assertSame(["\$0.0001 a record (the provider's own price)", 0.005], [$byRecord->words(), $byRecord->usdFor(50)]);
        $euro = DataApiPrice::own(self::ted(['cost' => ['paid' => ['per' => 'record', 'price' => 0.01, 'unit' => 'EUR']]]));
        $this->assertSame(["0.01 EUR a record (the provider's own price)", 0.0], [$euro->words(), $euro->usdFor(50)], 'not dollars: said, never counted');
        $this->assertSame(['per' => 'call', 'price' => 0.002, 'unit' => 'USD'], self::ted(['cost' => ['paid' => ['per' => 'call', 'price' => 0.002, 'unit' => 'usd']]])->paid());
        $this->assertNull(self::ted()->paid());
        foreach ([['per' => 'month', 'price' => 1, 'unit' => 'USD'], ['per' => 'call', 'price' => 0, 'unit' => 'USD'], ['per' => 'call', 'price' => 1, 'unit' => '$']] as $bad) {
            try {
                self::ted(['cost' => ['paid' => $bad]]);
                $this->fail('refused: ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('cost.paid needs per (call or record), a price above 0 and its unit', $e->getMessage());
            }
        }

        // The planner's line and the plan card's say the edition's price; self-hosted, the free APIs as before.
        $this->assertStringContainsString('. Free (no credit), up to 50 records a call. Fields:', implode("\n", self::ted()->promptLines()));
        Extensions::swap('billing', PricedDataApis::perCall(5));
        $text = self::arsenal()->forSearch(DataApiPlanTest::tenders())->promptText();
        $this->assertStringContainsString('. 5 credits a call, up to 50 records a call. Fields:', $text);
        $lines = (new PlanSources(ToolCatalog::fromParts(null, ToolCatalog::curatedFile()), 10))->of(self::body());
        $this->assertStringStartsWith('TED, data API (5 credits a call): ', PlanSources::text($lines[0]));
    }

    public function test_a_pass_bills_each_answered_call_at_the_editions_price_as_a_data_api_cost_line(): void
    {
        Extensions::swap('billing', PricedDataApis::perCall(5));
        $rig = LoopRig::make([], [], [], null, DataApiToolTest::TENDERS);
        $activity = [];
        $events = new \App\Lib\Harvester\Campaign\PassEvents(new \App\Lib\Harvester\CostMeter(), $rig->tally, $rig->scheduler, 0,
            static function (array $a) use (&$activity): void { $activity[] = $a; }, null);
        $meter = new \App\Lib\Harvester\CostMeter();
        $tool = DataApiTool::forPass(self::body(), new TapeTransport(), DataApiToolTest::TENDERS['schema'], ['serp_lang' => 'en'], $meter, null, static function (float $s): void {});
        $c = $tool->roots()[0];
        $deliver = static fn(array $candidates, array $meta): int => count($candidates);
        $tool->step($c, 1, $deliver, $events);
        $tool->step($c, 1, $deliver, $events);
        $this->assertSame([10, 10], [$meter->total(), $meter->byInstance()['data_api:ted']['credits']], 'two pages, 5 credits each');
        $said = array_values(array_filter($activity, static fn(array $a): bool => ($a['type'] ?? '') === 'data_api'));
        $this->assertSame(['Read TED, page 1 (5 credits)', 'Read TED, page 2 (5 credits)'], array_column($said, 'activity'));
        $this->assertSame(['search', 'search'], array_column($said, 'stage'));
        $this->assertSame('Data APIs', SpendParts::labelOf('search:data_api'), 'their own part of the spend');
        $this->assertSame('Web searches', SpendParts::labelOf('search:progress'));

        // A call that failed costs nothing.
        $failing = (new TapeTransport())->then(new \App\Lib\Harvester\Http\HttpResponse(503, 'busy'))->then(new \App\Lib\Harvester\Http\HttpResponse(503, 'busy'));
        $meter = new \App\Lib\Harvester\CostMeter();
        $tool = DataApiTool::forPass(self::body(), $failing, DataApiToolTest::TENDERS['schema'], [], $meter, null, static function (float $s): void {});
        $tool->step($tool->roots()[0], 1, $deliver, $rig->events);
        $this->assertSame([0, 1], [$meter->total(), $meter->requests()['data_api:ted']]);
    }

    public function test_the_estimate_before_a_run_adds_the_plan_s_data_api_calls_at_their_price(): void
    {
        $est = ['credits' => 120.0, 'seconds' => 60.0, 'to_finish' => ['credits' => 300.0, 'passes' => 2]];
        $this->assertSame(0, DataApiEstimate::credits(self::body()), 'self-hosted: free');
        $this->assertSame($est, DataApiEstimate::added($est, self::body()));
        Extensions::swap('billing', PricedDataApis::perCall(5));
        $calls = (int) \App\Lib\Engine\Thresholds::get('data_api.calls_estimate');
        $this->assertSame(2, $calls);
        $this->assertSame(10, DataApiEstimate::credits(self::body()), 'two calls at 5');
        $this->assertSame(['credits' => 130.0, 'seconds' => 60.0, 'to_finish' => ['credits' => 310.0, 'passes' => 2], 'data_api_credits' => 10],
            DataApiEstimate::added($est, self::body()));
        $this->assertSame(0, DataApiEstimate::credits(['queries' => ['x']]));
        InstallSources::use(InstallSources::fromSettings(['data_sources' => ['ted' => ['on' => false]]]));
        $this->assertSame(0, DataApiEstimate::credits(self::body()), 'one a run will not read: not estimated');
    }
}
