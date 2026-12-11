<?php
namespace App\Lib\Account;

/**
 * Cost as the person should see it. Hosted: one number in credits (scraping plus AI at the
 * AiCredits formula). Self-hosted: credits for the data provider and dollars for the person's
 * own AI key, as today.
 */
final class CostDisplay
{
    public static function hosted(): bool { return Edition::isHosted(); }

    /** AI cost alone: "N credits" hosted, "$x.xx" self-hosted (the one money formatter, Dollars). */
    public static function ai(float $usd): string
    {
        if (Edition::isHosted()) {
            $c = self::aiCreditsAtBalance($usd);
            return $c === null ? 'AI use in credits' : self::credits($c);
        }
        return Dollars::amount($usd);
    }

    /** Hosted: provider credits plus AI as credits, one number. Null when the price can't be read. */
    public static function totalCredits(float $providerCredits, float $aiUsd): ?int
    {
        $ai = self::aiCreditsAtBalance($aiUsd);
        return $ai === null ? null : (int) round($providerCredits) + $ai;
    }

    /**
     * Hosted: $usd of AI as the signed-in account's credits by Ujeebu's formula at its shared balance's price and margin,
     * worked out here with no quote call: every AI figure a page draws (the plan card, the cost lines, Start over's confirm,
     * Usage's actions), so a page makes no billing call while the balance is fresh (BalanceCache). Null when it can't be read.
     */
    public static function aiCreditsAtBalance(float $usd): ?int
    {
        $a = \App\Lib\Edition\Extensions::accounts()->accountId();
        if ($a === null) { return null; }
        if ($usd <= 0) { return 0; }
        try {
            $b = \App\Lib\Edition\Extensions::billing()->lastKnownBalance($a);   // the cached balance, else the last read while Ujeebu can't be read now
            return $b !== null ? AiCredits::fromBalance($b, $usd) : null;
        } catch (\InvalidArgumentException) {
            return null;   // a margin Ujeebu's rule can't use: no price, never a wrong figure
        } catch (\Throwable $e) {
            error_log('CostDisplay: the balance could not be read (' . $e::class . ')');
            return null;   // any other fault reading the balance: no price, the page still renders
        }
    }

    public static function credits(int $n): string { return number_format($n) . ($n === 1 ? ' credit' : ' credits'); }

    /**
     * A number in a few characters, where a line has no room for its digits (the command center's top line, its gauges):
     * whole under 10,000 (640, 9,159: a small figure stays exact), then 20.9k, 125k, 1.2M.
     */
    public static function compact(float $n): string
    {
        $n = max(0.0, $n);
        $one = static fn(float $v, string $u): string => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.') . $u;
        if ($n < 9999.5) { return number_format((int) round($n)); }
        if ($n < 99950) { return $one($n / 1000, 'k'); }
        if ($n < 999500) { return number_format((int) round($n / 1000)) . 'k'; }
        return $one($n / 1000000, 'M');
    }
}
