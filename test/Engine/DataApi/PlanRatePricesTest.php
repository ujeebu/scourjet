<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Edition\Extensions;
use App\Lib\Engine\DataApi\{ApiDescription, DataApiEstimate, DataApiPrices, DataApis, DataApiTool};
use App\Lib\Engine\Plan\Arsenal;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use App\Lib\Harvester\Money\CreditRate;
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Service\PlanSources;
use App\Test\Support\{CommittedSwitches, PricedDataApis};
use PHPUnit\Framework\TestCase;

/**
 * A data API's price is read at each search's own account rate (the operator, 2026-11-26: "$1 is not 1000 credits. The credit
 * cost depends on the user plan."): the planner's tool list, the estimate and a pass's meter all read one price
 * (DataApiPrices), a paid API's at the customer's plan price per credit, a free one's the same flat credits on every plan. A
 * paid API whose account's rate cannot be read is not offered, listed, estimated nor read; the rate is read once, and only
 * when a paid API needs it. An edition that bills credits is stood in for by PricedDataApis (the hosted rule, made-up rates).
 */
final class PlanRatePricesTest extends TestCase
{
    use CommittedSwitches;

    private string|false $edition = false;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->parked([DataApis::SWITCH], ['planner_crawl', 'multi_country_reading']);
        $this->edition = getenv('SCOURJET_EDITION');
        putenv('SCOURJET_EDITION=self-hosted');
    }

    protected function tearDown(): void
    {
        Extensions::swap('billing', null);
        putenv($this->edition === false ? 'SCOURJET_EDITION' : 'SCOURJET_EDITION=' . $this->edition);
        $this->restoreSwitches();
    }

    /** Two example plans' prices per credit and the AI margin (a dearer Starter credit, a cheaper Pro one). */
    private static function billing(): PricedDataApis
    {
        return PricedDataApis::atPlanPrices(5, 1.5, ['ds_starter' => new CreditRate(0.00021, 0.5), 'ds_pro' => new CreditRate(0.00009, 0.5)]);
    }

    /** TED as if it were paid (made up): $0.002 a call, its tapes as they are. */
    private static function paidTed(): ApiDescription
    {
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/app/Config/data_apis/ted.json'), true);
        return ApiDescription::fromArray(array_replace_recursive($d, ['cost' => ['paid' => ['per' => 'call', 'price' => 0.002, 'unit' => 'USD']]]));
    }

    private static function search(string $id): Dataset
    {
        return Dataset::fromArray(['id' => $id] + DataApiPlanTest::tenders()->toArray());
    }

    private static function body(): array
    {
        return ['data_apis' => [['api' => 'ted', 'filters' => DataApiToolTest::FILTERS, 'label' => 'x', 'why' => 'TED holds them as records']]];
    }

    private static function arsenal(?DataApis $apis): Arsenal
    {
        $root = dirname(__DIR__, 3);
        $k = UjeebuKnowledge::fromDir($root . '/app/Config/knowledge/ujeebu');
        return new Arsenal($k, ToolCatalog::fromParts($k, ToolCatalog::curatedFile()), null, null, ProviderCatalog::fromFile($root . '/app/Config/providers.yml'), $apis);
    }

    /** The credits a pass's meter takes for one page of TED's records, at $prices. */
    private static function metered(DataApis $apis, DataApiPrices $prices): int
    {
        $rig = \App\Test\Engine\Run\LoopRig::make([], [], [], null, DataApiToolTest::TENDERS);
        $meter = new \App\Lib\Harvester\CostMeter();
        $tool = DataApiTool::forPass(self::body(), new TapeTransport(), DataApiToolTest::TENDERS['schema'], ['serp_lang' => 'en'], $meter, $apis,
            static function (float $s): void {}, null, null, $prices);
        $tool->step($tool->roots()[0], 1, static fn(array $candidates, array $meta): int => count($candidates), $rig->events);
        return $meter->total();
    }

    public function test_two_accounts_on_different_plan_prices_pay_different_credits_for_the_same_paid_call_and_the_same_for_a_free_one(): void
    {
        $billing = self::billing();
        Extensions::swap('billing', $billing);
        $paid = new DataApis(['ted' => self::paidTed()]);

        // A free call: 5 credits on both plans, and no rate is read for it.
        $free = DataApis::installed()->get('ted');
        $this->assertSame(['5 credits a call', '5 credits a call'],
            [DataApiPrices::forSearch(self::search('ds_starter'))->of($free)->words(), DataApiPrices::forSearch(self::search('ds_pro'))->of($free)->words()]);
        $this->assertSame([], $billing->rateReads, 'a free call needs no rate');

        // A paid call: $0.002 x 1.5 at each plan's price per credit, rounded up: 14.29 -> 15 on Starter, 33.33 -> 34 on Pro.
        $starter = DataApiPrices::forSearch(self::search('ds_starter'));
        $pro = DataApiPrices::forSearch(self::search('ds_pro'));
        $this->assertSame(['15 credits a call', '34 credits a call'], [$starter->of(self::paidTed())->words(), $pro->of(self::paidTed())->words()]);
        $this->assertSame(15, $starter->of(self::paidTed())->creditsFor(50), 'the same price again');
        $this->assertSame(['ds_starter' => 1, 'ds_pro' => 1], $billing->rateReads, 'each search\'s rate read once');

        // The estimate, the meter and the planner's tool list read that one price.
        $this->assertSame([30, 68], [DataApiEstimate::credits(self::body(), null, $paid, $starter), DataApiEstimate::credits(self::body(), null, $paid, $pro)], 'two calls each');
        $this->assertSame([15, 34], [self::metered($paid, $starter), self::metered($paid, $pro)], 'a page read on each plan');
        $line = static fn(string $id): string => self::arsenal($paid)->forSearch(self::search($id))->promptText();
        $this->assertStringContainsString('. 15 credits a call, up to 50 records a call. Fields:', $line('ds_starter'));
        $this->assertStringContainsString('. 34 credits a call, up to 50 records a call. Fields:', $line('ds_pro'));
    }

    public function test_a_paid_api_whose_account_rate_cannot_be_read_is_not_offered_and_a_free_one_still_costs_its_credits(): void
    {
        Extensions::swap('billing', self::billing());
        $paid = new DataApis(['ted' => self::paidTed()]);
        $unknown = DataApiPrices::forSearch(self::search('ds_unread'));
        $this->assertNull($unknown->of(self::paidTed()), 'never priced on a guessed rate');
        $this->assertSame([], DataApiTool::planned(self::body(), $paid, null, $unknown), 'not read');
        $this->assertNull(DataApiTool::forPass(self::body(), new TapeTransport(), DataApiToolTest::TENDERS['schema'], [], null, $paid, null, null, null, $unknown));
        $this->assertSame(0, DataApiEstimate::credits(self::body(), null, $paid, $unknown), 'not estimated');
        $arsenal = self::arsenal($paid)->forSearch(self::search('ds_unread'));
        $this->assertSame([], $arsenal->dataApis(), 'not listed');
        $this->assertStringNotContainsString('DATA APIS', $arsenal->promptText());
        $this->assertNull(DataApiTool::forPass(self::body(), new TapeTransport(), [], [], null, $paid), 'no prices given: no rate, as one that cannot be read');
        $this->assertSame(0, DataApiEstimate::credits(self::body(), null, $paid));

        // A free one costs its flat credits whatever the rate.
        $unknown = DataApiPrices::forSearch(self::search('ds_unread'));
        $this->assertSame('5 credits a call', $unknown->of(DataApis::installed()->get('ted'))->words());
        $this->assertSame(10, DataApiEstimate::credits(self::body(), null, null, $unknown));
        $this->assertCount(1, DataApiTool::planned(self::body(), null, null, $unknown));
        $lines = (new PlanSources(ToolCatalog::fromParts(null, ToolCatalog::curatedFile()), 10))->of(self::body(), null, $unknown);
        $this->assertStringStartsWith('TED, data API (5 credits a call): ', PlanSources::text($lines[0]), 'the plan card\'s line');
    }

    public function test_self_hosted_a_paid_api_is_the_provider_s_own_price_and_no_rate_is_read(): void
    {
        $this->assertSame("\$0.002 a call (the provider's own price)", DataApiPrices::forSearch(self::search('ds_starter'))->of(self::paidTed())->words());
        $free = DataApiPrices::forSearch(self::search('ds_starter'))->of(DataApis::installed()->get('ted'));
        $this->assertSame(['Free (no credit)', 0], [$free->words(), $free->creditsFor(50)]);
        $this->assertNull(Extensions::billing()->creditRates(), 'no rate to read');
    }
}
