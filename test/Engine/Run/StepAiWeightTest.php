<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Run\{ActionLoop, ActionModel, PlanPriors, StopRules};
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Money\{AccountRate, CreditRate};
use PHPUnit\Framework\TestCase;

/**
 * A step's cost weighs its AI against its page credits in one unit: at the pass's account rate when it has one (hosted: what
 * the customer's plan makes an AI dollar, CreditRate::perUsd), else at the fixed stand-in action.ai_credits_per_usd
 * (self-hosted, or a hosted rate that could not be read), which is no one's price.
 */
final class StepAiWeightTest extends TestCase
{
    /**
     * One pass of a search whose one step reads its three result pages: what the step cost (its search family's), and the page
     * credits and AI dollars the pass spent, with the pass's rate $rate. @return array{float, int, float}
     */
    private static function pass(?AccountRate $rate): array
    {
        $pages = [];
        foreach ([1, 2, 3] as $n) {
            $pages['https://dentists.example/list' . $n] = array_map(static fn(int $i): array => ['name' => "Dental practice $n-$i", 'phone' => "05220$n$i"], range(1, 3));
        }
        $rig = LoopRig::make(['dentists casablanca' => array_keys($pages)], $pages);
        $rig->frontier->add(Cursor::forInput(new DiscoveryInput('query', 'dentists casablanca'), [], Cursor::FROM_PLAN));
        // Each page read spends a tenth of a cent of AI (the reading model).
        $ai = static fn(): float => count($rig->read) * 0.001;
        $loop = new ActionLoop(new ActionModel(new PlanPriors()), new StopRules(), null, [], null, null, null, null, null, null, $rate);
        $loop->run($rig->parts($ai));
        $search = array_values(array_filter($loop->trace()['families'], static fn(array $f): bool => $f['family'] === 'search:search'))[0];
        return [(float) $search['cost'], $rig->meter->total(), $ai()];
    }

    public function test_a_step_s_ai_is_weighed_at_the_account_s_own_rate_and_at_the_stand_in_without_one(): void
    {
        $starter = new CreditRate(0.0002, 0.5);
        $pro = new CreditRate(0.0001, 0.5);
        $this->assertEqualsWithDelta(10000.0, $starter->perUsd(), 0.1, '1 / (0.5 x 0.0002)');
        $this->assertEqualsWithDelta(20000.0, $pro->perUsd(), 0.1, '1 / (0.5 x 0.0001)');

        [$onStarter, $credits, $usd] = self::pass(AccountRate::known($starter));
        [$onPro, $creditsPro, $usdPro] = self::pass(AccountRate::known($pro));
        [$standIn, $creditsSelf, $usdSelf] = self::pass(null);
        [$unread] = self::pass(AccountRate::known(null));
        $this->assertGreaterThan(0.0, $usd);
        $this->assertSame([$credits, $usd], [$creditsPro, $usdPro], 'the same pass on both plans');
        $this->assertSame([$credits, $usd], [$creditsSelf, $usdSelf]);
        $this->assertEqualsWithDelta($credits + $usd * $starter->perUsd(), $onStarter, 0.05, 'Starter: its AI at Starter\'s price');
        $this->assertEqualsWithDelta($credits + $usd * $pro->perUsd(), $onPro, 0.05, 'Pro: the same AI weighs more where a credit is cheaper');
        $weight = (float) Thresholds::get('action.ai_credits_per_usd');
        $this->assertEqualsWithDelta($credits + $usd * $weight, $standIn, 0.05, 'no rate: the stand-in weight');
        $this->assertEqualsWithDelta($standIn, $unread, 1e-9, 'a rate that could not be read: the stand-in too');
        $this->assertGreaterThan($onStarter, $onPro);
    }
}
