<?php
namespace App\Lib\Account;

/**
 * AI dollars as credits, where an edition charges AI use from a credit balance: the account's plan
 * sets a price per credit and an AI margin, and
 *
 *     credits = ceil( ai_usd / ((1 - margin) * price_per_credit) )
 *
 * credits() is that formula (tests pin its rounding). The figures are always the account's own,
 * read per account (Harvester\Money\CreditRate); none is kept in code.
 */
final class AiCredits
{
    /** The formula. Zero or less AI cost is 0 credits; any fraction of a credit is a whole credit. */
    public static function credits(float $usd, float $pricePerCredit, float $margin): int
    {
        if ($usd <= 0.0) { return 0; }
        if ($pricePerCredit <= 0.0 || $margin < 0.0 || $margin >= 1.0) { throw new \InvalidArgumentException('Bad price or margin'); }
        $x = $usd / ((1.0 - $margin) * $pricePerCredit);
        return (int) ceil(round($x, 6));   // float noise: an exact 1000 stays 1000
    }

    /**
     * AI dollars as credits by Ujeebu's own rule, from the balance's price per credit and AI margin
     * (credits = ceil(usd / ((1 - margin) * price per credit))), worked out here with no call: for a
     * figure that changes every few seconds (the workbook's live spend). Null without a price.
     */
    public static function fromBalance(Balance $b, float $usd): ?int
    {
        if ($usd <= 0) { return 0; }
        return $b->pricePerCreditUsd > 0 && $b->aiMargin < 1 ? self::credits($usd, $b->pricePerCreditUsd, $b->aiMargin) : null;
    }

    /** $usd of AI as the signed-in account's credits, by the billing side's quote; null when it cannot be read, and self-hosted. */
    public static function forCurrentAccount(float $usd): ?int
    {
        return \App\Lib\Edition\Extensions::billing()->aiCreditsForCurrentAccount($usd);
    }
}
