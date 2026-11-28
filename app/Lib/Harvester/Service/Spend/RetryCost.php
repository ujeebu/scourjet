<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Account\CostDisplay;

/**
 * What a stopped search's Retry is expected to take (checkpoint A, walkthrough should-fix 4): its next run's estimate
 * (Estimates::passEstimate, what Retry's run reads) in the edition's units, as the next run's is priced (SpendSummary::
 * priced), and hosted the balance it is checked against, so out of credits says the balance and roughly what the next
 * run needs. Null when nothing was measured to go on.
 */
final class RetryCost
{
    /**
     * @param array<string,mixed>|null $estimate the next pass's estimate (credits, llm_usd), null when none can be made
     * @return array{about: string, balance: ?string}|null
     */
    public static function of(?array $estimate, SpendPricing $p): ?array
    {
        $credits = max(0.0, (float) ($estimate['credits'] ?? 0.0));
        $ai = max(0.0, (float) ($estimate['llm_usd'] ?? 0.0));
        if ($estimate === null || ($credits <= 0.0 && $ai <= 0.0)) { return null; }
        return ['about' => SpendCopy::about(SpendSummary::priced($p, $credits, $ai)),
            'balance' => $p->hosted && $p->balance !== null ? CostDisplay::credits($p->balance->credits) : null];
    }

    /**
     * The stopped strip's labelled lines of $retry (of()) for run $run: out of credits with a balance read, the balance and
     * what the run needs ("Balance: 120 credits", "Run 2 needs: about 4,946 credits (about $1.19)"); otherwise what Retry
     * runs ("Retry: run 2, about 640 credits and $0.31 of AI").
     *
     * @param array{about: string, balance: ?string} $retry
     * @return list<array{0: string, 1: string}>
     */
    public static function lines(array $retry, int $run, bool $outOfCredits): array
    {
        if ($outOfCredits && $retry['balance'] !== null) { return [['Balance:', $retry['balance']], ['Run ' . $run . ' needs:', $retry['about']]]; }
        return [['Retry:', 'run ' . $run . ', ' . $retry['about']]];
    }
}
