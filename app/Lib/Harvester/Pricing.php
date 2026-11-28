<?php
namespace App\Lib\Harvester;

/**
 * USD cost from Ujeebu credits (harvester.yml `pricing`: the Ujeebu rate, 0 by default, set it to
 * your plan's) and AI usage. The AI dollars are the meter's: each call's own usage at its model's
 * rates (Llm\ModelPrices, the one price table), never a second table.
 */
final class Pricing
{
    private const DEFAULTS = [
        'ujeebu_usd_per_1000_credits' => 0.0,
    ];

    /** @param array<string,mixed> $cfg */
    private function __construct(private readonly array $cfg) {}

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(array_replace_recursive(self::DEFAULTS, $a));
    }

    public function ujeebuUsd(int $credits): float
    {
        return round($credits / 1000 * (float) $this->cfg['ujeebu_usd_per_1000_credits'], 4);
    }

    /**
     * The AI dollars of a meter's roles (LlmMeter::byRole): each role's priced usage, or, for a role
     * given as tokens only, its tokens at its model's rates.
     *
     * @param array<string,array{calls:int,in:int,out:int,model:string,usd?:float}> $llmByRole
     */
    public function llmUsd(array $llmByRole): float
    {
        $sum = 0.0;
        foreach ($llmByRole as $u) {
            $sum += isset($u['usd']) ? (float) $u['usd'] : LlmMeter::usd((string) $u['model'], (int) $u['in'], (int) $u['out']);
        }
        return round($sum, 4);
    }

    public function ujeebuRateSet(): bool
    {
        return (float) $this->cfg['ujeebu_usd_per_1000_credits'] > 0;
    }
}
