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

    /** The most a limit typed in dollars may be (a typo of a few zeros is refused, never saved). */
    public const LIMIT_MAX = 100000;

    /**
     * A limit the person typed in dollars and cents ("10", "2.5", "0.35", "$2.50"): its amount, a whole number of dollars as
     * an int, else a float to the cent; null when it is no such amount (a word, below 0, more than two decimals, above
     * LIMIT_MAX). The form's field and the server read it alike.
     */
    public static function limit(mixed $typed): int|float|null
    {
        $s = trim(ltrim(trim(is_scalar($typed) ? (string) $typed : ''), '$'));
        if (preg_match('/^(\d{1,6})(?:\.(\d{1,2}))?$/', $s, $m) !== 1) { return null; }
        $cents = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
        if ($cents > self::LIMIT_MAX * 100) { return null; }
        return $cents % 100 === 0 ? intdiv($cents, 100) : $cents / 100;
    }

    /** A limit as its field shows it: "10", "2.50", "0.35". */
    public static function field(float $usd): string
    {
        $usd = round(max(0.0, $usd), 2);
        return fmod($usd, 1.0) === 0.0 ? (string) (int) $usd : number_format($usd, 2, '.', '');
    }

    private static function say(float $usd, string $about): string
    {
        $usd = round($usd, 6);   // float noise: an exact cent stays a cent
        if ($usd <= 0.0) { return '$0.00'; }
        return $usd < 0.01 ? 'under $0.01' : $about . '$' . number_format($usd, 2);
    }
}
