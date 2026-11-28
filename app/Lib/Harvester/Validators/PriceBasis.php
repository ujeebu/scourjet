<?php
namespace App\Lib\Harvester\Validators;

use App\Lib\Harvester\Language\Vocabulary;

/**
 * The basis a price is written on: a price the page writes with a recurrence next to it ("£44.50/mth",
 * "39,99 € par mois", "月額5,500円") is an instalment, a contract's or a subscription's price, never
 * the item's one-time price, so it is no value of a plain price column: it is flagged as a different
 * price basis instead (RowNormalizer), unless the request or the column asks for that basis (a
 * rent, a subscription, a monthly price: asks()). So is a price paid in parts ("$45.79 x 24"), and an
 * amount the page shows only with such a mark though the value read gives the amount alone
 * (onPage(): "30.55" from "Starts at $30.55/mo"). The marks are data (app/Config/price_basis.json,
 * every language: a page may be in any), never a site's.
 */
final class PriceBasis
{
    /** The periods of price_basis.json, in order ('instalment': a price paid in a number of parts). */
    public const PERIODS = ['month', 'week', 'year', 'instalment'];

    /** The period a written price recurs on ('month', 'week', 'year', 'instalment'), or null for a one-time price. */
    public static function recurring(string $written): ?string
    {
        $text = self::fold(\App\Lib\Harvester\Language\LocaleNumbers::ascii($written));
        if ($text === '' || preg_match('/\d/', $text) !== 1) { return null; }
        foreach (self::PERIODS as $period) {
            foreach (Vocabulary::words('price_basis', $period) as $mark) {
                if (self::has($text, self::fold($mark))) { return $period; }
            }
        }
        return null;
    }

    /**
     * True when the request or the column asks for a price on another basis than the item's one-time
     * price: it names a recurring kind of price (rent, subscription, contract, salary: `asks`) or a
     * period's own words (monthly, per month), or the column is named for pay for work (compensation,
     * pay, remuneration, an hourly rate: `pay`), which recurs by nature whatever the drafter names it.
     * The `pay` words are read in the column's name only: in a request "pay" is a verb too, and a
     * request's "income" may be another amount than the column's.
     */
    public static function asks(string $objective, string $column = ''): bool
    {
        $named = self::fold(str_replace('_', ' ', $column));
        if ($named !== '') {
            foreach (Vocabulary::words('price_basis', 'pay') as $w) {
                if (self::has($named, self::fold($w))) { return true; }
            }
        }
        $text = self::fold($objective . ' ' . str_replace('_', ' ', $column));
        if ($text === '') { return false; }
        foreach (array_merge(['asks'], self::PERIODS) as $category) {
            foreach (Vocabulary::words('price_basis', $category) as $w) {
                $w = self::fold($w);
                if (str_starts_with($w, '/') || str_contains($w, '#')) { continue; }   // a mark written next to an amount, never a request's word
                if (self::has($text, $w)) { return true; }
            }
        }
        return false;
    }

    /**
     * The period a price shown on a page recurs on, read from the page where the extracted value
     * gives the amount alone ("30.55" read from "Starts at $30.55/mo for 36 months"): every place
     * the page writes that amount carries a recurrence or an instalment mark right next to it (after
     * it, before the next amount or currency sign; or a count before it: "24 x 45,79 €"). Null when
     * the page does not write the amount, or writes it once without a mark (a one-time price too).
     * The marks are price_basis.json's, in any language; digits in any script.
     *
     * @return ?array{period: string, written: string} the period and the page's own writing of the price with its mark
     */
    public static function onPage(string $amount, string $page): ?array
    {
        $digits = (string) preg_replace('/[^\d.,]/', '', \App\Lib\Harvester\Language\LocaleNumbers::ascii($amount));
        if (preg_match('/^(\d{1,3}(?:[,.]?\d{3})*|\d+)(?:[.,](\d{1,2}))?$/', $digits, $m) !== 1 || $page === '') { return null; }
        $int = (string) preg_replace('/[,.]/', '', $m[1]);
        $dec = $m[2] ?? '';
        if ($int === '' || ((int) $int === 0 && ($dec === '' || (int) $dec === 0))) { return null; }
        // The integer part with or without group separators ("1099" as "1,099" or "1 099"), the decimals as written or absent when zero.
        $groups = [];
        for ($i = strlen($int); $i > 0; $i -= 3) { array_unshift($groups, substr($int, max(0, $i - 3), min(3, $i))); }
        $re = implode("[,.\\s\x{00A0}\x{202F}']?", array_map(static fn(string $g): string => preg_quote($g, '/'), $groups));
        $re .= $dec !== '' && (int) $dec !== 0 ? '[.,]' . preg_quote(str_pad($dec, 2, '0'), '/') : '(?:[.,]0{1,2})?';
        $text = \App\Lib\Harvester\Language\LocaleNumbers::ascii($page);
        if (preg_match_all('/(?<![\d.,])' . $re . '(?![\d]|[.,]\d)/u', $text, $hits, PREG_OFFSET_CAPTURE) === 0) { return null; }
        $period = null;
        $written = '';
        foreach ($hits[0] as [$found, $at]) {
            // After it: up to the next amount or currency sign, at most 20 characters. Before it: a count and its word, up to the
            // amount's own sign, at most 24 characters, cut at an earlier amount or sign.
            $tail = mb_substr(substr($text, $at + strlen($found)), 0, 18);
            $own = preg_match('/^\s?[$€£¥₹₩₺₪]/u', $tail, $om) === 1 ? $om[0] : '';   // its own sign written after it ("1.099,00 €")
            // Up to the next number (another amount's count: "£959.99 Or 3 payments of £319.99" is no instalment of £959.99), a
            // count after a multiplication sign excepted ("$45.79 x 24"); a currency sign, markup or a line ends it too.
            $after = $own . (string) preg_replace('/(?:(?<![\d.,])(?<![x×]\s)(?<![x×])\d|[$€£¥₹₩₺₪]|<|\||\n).*$/su', '', mb_substr($tail, mb_strlen($own)));
            $lead = mb_substr(substr($text, 0, $at), -26);
            $sign = preg_match('/([$€£¥₹₩₺₪]\s*)$/u', $lead, $sm) === 1 ? $sm[1] : '';
            $lead = mb_substr($lead, 0, mb_strlen($lead) - mb_strlen($sign));
            $before = (string) preg_replace('/^.*(?:\d[\d,.]*[.,]\d{2}|[$€£¥₹₩₺₪]|>|\||\n)/su', '', $lead);
            $p = self::recurring(trim($before . ' ' . $found . $after));
            if ($p === null) { return null; }   // written once as a one-time price: it may be one
            $period ??= $p;
            if ($written === '') { $written = trim(preg_replace('/\s+/u', ' ', $before . ' ' . $sign . $found . $after) ?? ''); }
        }
        return $period === null ? null : ['period' => $period, 'written' => $written];
    }

    /** $mark in $text: a '/' mark after an amount (spaces allowed), a '#' mark with a number where '#' is, a word as a whole word, a mark of a script with no spaces anywhere. */
    private static function has(string $text, string $mark): bool
    {
        if ($mark === '') { return false; }
        if (str_contains($mark, '#')) {
            // A count where '#' stands ("x 24", "24x", "en 3 fois", "12回払い"), written with or without the spaces the mark has.
            $re = implode('\d{1,3}', array_map(static fn(string $part): string => (string) preg_replace('/\\ /', '\s*', preg_quote($part, '/')), explode('#', $mark)));
            return preg_match('/(?<![\p{L}\p{N}])' . $re . '(?![\p{L}\p{N}])/u', $text) === 1;
        }
        if (str_starts_with($mark, '/')) {
            $rest = preg_quote(ltrim(substr($mark, 1)), '#');
            return preg_match('#\d[\d.,\s]*\s*(?:[^\s\d/]{1,3}\s*)?/\s*' . $rest . '(?![\p{L}])#u', $text) === 1;
        }
        if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $mark) === 1) { return str_contains($text, $mark); }
        return preg_match('/(?<![\p{L}\p{N}])' . preg_quote($mark, '/') . '(?![\p{L}])/u', $text) === 1;
    }

    private static function fold(string $s): string
    {
        $s = mb_strtolower(trim($s));
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_D);
            // Accents off for Latin letters only: Arabic and Japanese marks stay as written.
            if (is_string($n)) { $s = (string) \Normalizer::normalize((string) preg_replace('/(?<=\p{Latin})\p{Mn}+/u', '', $n), \Normalizer::FORM_C); }
        }
        return (string) preg_replace('/\s+/u', ' ', $s);
    }
}
