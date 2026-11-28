<?php
namespace App\Lib\Harvester\Money;

use App\Lib\Account\AiCredits;

/**
 * AI dollars as credits at one account's price per credit and AI margin, read when an allowance is
 * set: credits = ceil(usd / ((1 - margin) x price per credit)) (AiCredits::credits, the one formula).
 * A guard and the key ledger convert at this rate for the life of the allowance, so their bounds
 * hold whatever the price does later; the balance pays Ujeebu's own figure.
 */
final readonly class CreditRate
{
    public function __construct(public float $pricePerCreditUsd, public float $aiMargin) {}

    /** $usd of AI as whole credits (any fraction a whole credit; 0 or less: 0). */
    public function credits(float $usd): int
    {
        return AiCredits::credits($usd, $this->pricePerCreditUsd, $this->aiMargin);
    }

    /**
     * What one AI dollar comes to in credits at this rate, unrounded (AiCredits' formula before its rounding): a weight, as
     * the engine weighs a step's AI against its page credits (Engine\Run\ActionLoop), never a charge.
     */
    public function perUsd(): float
    {
        return $this->pricePerCreditUsd > 0.0 && $this->aiMargin >= 0.0 && $this->aiMargin < 1.0 ? 1.0 / ((1.0 - $this->aiMargin) * $this->pricePerCreditUsd) : 0.0;
    }

    /** The AI dollars $credits buy at this rate (only for the positive backstop AI cap of a pass). */
    public function usd(int $credits): float
    {
        return max(0, $credits) * (1.0 - $this->aiMargin) * $this->pricePerCreditUsd;
    }

    /** @return array{price: float, margin: float} */
    public function toArray(): array
    {
        return ['price' => $this->pricePerCreditUsd, 'margin' => $this->aiMargin];
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self((float) ($a['price'] ?? 0), (float) ($a['margin'] ?? 0));
    }
}
