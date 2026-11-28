<?php
namespace App\Lib\Account;

/**
 * The one money formatter of every spend and estimate line, in both editions: US dollars at two decimals ("$1.50"), and
 * an amount below a cent said as "under $0.01", never "$1.5", "$2" or "$0.0065". Words only: what an amount is, and the
 * figures it is worked out from, are their own (SpendFigure, SpendPricing).
 */
final class Dollars
{
    /** "$1.50", "under $0.01" for an amount below a cent, "$0.00" for none. */
    public static function amount(float $usd): string
    {
        return self::say($usd, '');
    }

    /** A rounded figure or an estimate: "about $1.50"; "under $0.01" is a bound already (never "about under"); none is "$0.00". */
    public static function about(float $usd): string
    {
        return self::say($usd, 'about ');
    }

    private static function say(float $usd, string $about): string
    {
        $usd = round($usd, 6);   // float noise: an exact cent stays a cent
        if ($usd <= 0.0) { return '$0.00'; }
        return $usd < 0.01 ? 'under $0.01' : $about . '$' . number_format($usd, 2);
    }
}
