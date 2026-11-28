<?php
namespace App\Test\Service\Spend;

use App\Lib\Account\Balance;
use App\Lib\Harvester\Service\Spend\{RetryCost, SpendPricing};
use PHPUnit\Framework\TestCase;

/**
 * What a stopped search's Retry is expected to take (walkthrough should-fix 4), in the edition's units, and hosted the
 * balance beside it: out of credits, the balance and roughly what the next run needs. One AI credit is $0.0005.
 */
final class RetryCostTest extends TestCase
{
    public function test_the_next_runs_price_and_the_balance(): void
    {
        $hosted = new SpendPricing(true, new Balance(120, 'Trial', pricePerCreditUsd: 0.001, aiMargin: 0.5));
        $est = ['credits' => 640.0, 'seconds' => 1320.0, 'llm_usd' => 0.31];
        // 640 + ceil(0.31 / 0.0005) = 1,260 credits, $1.26.
        $this->assertSame(['about' => 'about 1,260 credits (about $1.26)', 'balance' => '120 credits'], RetryCost::of($est, $hosted));
        $this->assertSame(['about' => 'about 640 credits and $0.31 of AI', 'balance' => null], RetryCost::of($est, new SpendPricing(false, null)));
        $this->assertSame(['about' => 'about 640 credits plus AI, not priced yet', 'balance' => null], RetryCost::of($est, new SpendPricing(true, null)),
            'no balance read: no balance said, the AI not priced');
    }

    public function test_the_lines_beside_retry(): void
    {
        $this->assertSame([['Balance:', '120 credits'], ['Run 2 needs:', 'about 1,260 credits (about $1.26)']],
            RetryCost::lines(['about' => 'about 1,260 credits (about $1.26)', 'balance' => '120 credits'], 2, true));
        $this->assertSame([['Retry:', 'run 2, about 640 credits and $0.31 of AI']], RetryCost::lines(['about' => 'about 640 credits and $0.31 of AI', 'balance' => null], 2, true),
            'self-hosted out of credits: no balance read here, Retry\'s estimate');
        $this->assertSame([['Retry:', 'run 3, about 1,260 credits (about $1.26)']], RetryCost::lines(['about' => 'about 1,260 credits (about $1.26)', 'balance' => '120 credits'], 3, false));
    }

    public function test_none_without_an_estimate(): void
    {
        $self = new SpendPricing(false, null);
        $this->assertNull(RetryCost::of(null, $self));
        $this->assertNull(RetryCost::of(['credits' => 0.0, 'llm_usd' => 0.0], $self), 'nothing measured to go on');
        $this->assertSame(['about' => 'about $0.05 of AI', 'balance' => null], RetryCost::of(['credits' => 0.0, 'llm_usd' => 0.05], $self));
    }
}
