<?php
namespace App\Lib\Account;

/**
 * What a row cost: the credits a search spent over the rows it keeps (cut rows are not rows; a
 * row needs no value in every column to count). One measure for the three places that show it:
 * the workbook's status line (live while a pass runs, the total once it is done), the Done strip
 * of a finished search, and the Usage page's list of searches.
 *
 * Hosted, the credits are one number (the data provider's plus the AI at the account's rate) and
 * the money a row is added from the account's own price per credit (the cached balance, never a
 * figure written here). Self-hosted shows credits only: the person pays their own providers.
 */
final class CostPerRow
{
    /** Credits a row, or null before the first row. */
    public static function of(float $credits, int $rows): ?float
    {
        return $rows > 0 ? max(0.0, $credits) / $rows : null;
    }

    /** Two significant digits, whole numbers from 10 up: "740", "12", "7.2", "7", "0.73", "0.047". */
    public static function number(float $x): string
    {
        if ($x <= 0.0) { return '0'; }
        if ($x >= 9.95) { return number_format((int) round($x)); }
        return self::significant($x);
    }

    /** "7.2 credits a row", "1 credit a row". */
    public static function credits(float $perRow): string
    {
        $n = self::number($perRow);
        return $n . ($n === '1' ? ' credit' : ' credits') . ' a row';
    }

    /** The money a row from a price per credit; null without a price. */
    public static function money(float $perRow, float $pricePerCreditUsd): ?float
    {
        return $pricePerCreditUsd > 0.0 ? $perRow * $pricePerCreditUsd : null;
    }

    /**
     * The words: "7.2 credits a row, about $0.03" hosted (the signed-in account's price per credit,
     * from the cached balance; the money in the one formatter, Dollars: "under $0.01" below a cent),
     * "7.2 credits a row" self-hosted or when the price can't be read, '' before the first row.
     */
    public static function line(float $credits, int $rows): string
    {
        $per = self::of($credits, $rows);
        if ($per === null) { return ''; }
        $usd = Edition::isHosted() ? self::money($per, self::pricePerCredit()) : null;
        return self::credits($per) . ($usd !== null ? ', ' . Dollars::about($usd) : '');
    }

    /** The signed-in account's price per credit in US dollars (cached balance); 0 when it can't be read. */
    public static function pricePerCredit(): float
    {
        $account = \App\Lib\Edition\Extensions::accounts()->accountId();
        if ($account === null) { return 0.0; }
        try {
            return \App\Lib\Edition\Extensions::billing()->lastKnownBalance($account)?->pricePerCreditUsd ?? 0.0;   // a figure: never waits past billing_wait_ms
        } catch (\Throwable) {
            return 0.0;
        }
    }

    /**
     * What a dataset's passes cost, the one figure shown: their credits (run summary `credits`, the
     * data provider's), plus hosted their AI (`llmUsd`) as credits at the account's rate. The
     * Usage page and the workbook both count a row's cost from it, so they agree.
     *
     * @param iterable<\App\Lib\Harvester\Domain\Run> $runs
     */
    public static function ofPasses(iterable $runs): int
    {
        $credits = 0.0; $aiUsd = 0.0;
        foreach ($runs as $r) {
            $credits += (float) ($r->summary['credits'] ?? 0.0);
            $aiUsd += (float) ($r->summary['llmUsd'] ?? 0.0);
        }
        return self::total($credits, $aiUsd);
    }

    /**
     * Provider credits and AI dollars as the one figure shown. Hosted: the AI as credits by
     * Ujeebu's rule from the cached balance's price and margin (AiCredits::fromBalance, no call
     * per figure). Self-hosted: the provider's credits (the AI is the person's own bill).
     */
    public static function total(float $providerCredits, float $aiUsd): int
    {
        $n = (int) round($providerCredits);
        if (!Edition::isHosted() || $aiUsd <= 0.0) { return $n; }
        $account = \App\Lib\Edition\Extensions::accounts()->accountId();
        try {
            $b = $account !== null ? \App\Lib\Edition\Extensions::billing()->lastKnownBalance($account) : null;   // a figure: never waits past billing_wait_ms
            $ai = $b !== null ? AiCredits::fromBalance($b, $aiUsd) : null;
        } catch (\Throwable) {
            $ai = null;
        }
        return $n + (int) ($ai ?? 0);
    }

    private static function significant(float $x): string
    {
        $decimals = max(0, 1 - (int) floor(log10($x)));
        $s = number_format(round($x, $decimals), $decimals, '.', '');
        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }
}
