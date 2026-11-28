<?php
namespace App\Lib\Harvester\Validators;

/**
 * A value as its column's type holds it, cleaned of what a page wrote around it (RowNormalizer,
 * before the field's checks; the page's text stays in the field source as `raw`):
 *  - a url keeps no parameter that only says where a click came from (a campaign, an ad click, a
 *    referrer: app/Config/tracking_params.json); the page it names is the same page;
 *  - a link to an entity's own page keeps no trailing sub-page of it (its videos, its about tab:
 *    a last path segment made only of the sub-page words of app/Config/subpage_words.json), when
 *    what is left is still a page under the host, never the site's home;
 *  - a number column holds a number: the first number the value writes, at its scale ("2.4M" is
 *    2400000, "approx. 412K" is 412000, "1,250,000" is 1250000), or a number written in words
 *    ("more than two million": app/Config/number_words.json); null when it holds none.
 */
final class ValueCleaner
{
    /** Field types that hold a number (a price has its own validator). */
    public const NUMBER_TYPES = ['number', 'integer', 'int', 'float', 'decimal'];

    public static function isNumberType(string $type): bool
    {
        return in_array(strtolower(trim($type)), self::NUMBER_TYPES, true);
    }

    /** The url less its tracking parameters; the value as given when it is no url or has none. */
    public static function url(string $value): string
    {
        $v = trim($value);
        $q = strpos($v, '?');
        if ($q === false || preg_match('#^(https?:)?//#i', $v) !== 1 && !str_contains(substr($v, 0, $q), '.')) { return $v; }
        $hash = strpos($v, '#', $q);
        $query = $hash === false ? substr($v, $q + 1) : substr($v, $q + 1, $hash - $q - 1);
        $fragment = $hash === false ? '' : substr($v, $hash);
        $kept = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') { continue; }
            $name = strtolower(rawurldecode((string) strstr($pair . '=', '=', true)));
            if (!self::tracking($name)) { $kept[] = $pair; }
        }
        $base = substr($v, 0, $q);
        if ($kept === []) {
            // Nothing left of the query: the page's own address (a bare host keeps no trailing slash, as the url check stores it).
            return $base . $fragment;
        }
        return $base . '?' . implode('&', $kept) . $fragment;
    }

    /**
     * A link to an entity's own page less a trailing sub-page of it ("/@name/videos" is "/@name"):
     * only when the last path segment is made of sub-page words and at least one segment is left.
     */
    public static function profileRoot(string $value): string
    {
        $v = trim($value);
        $parts = parse_url($v);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['path'])) { return $v; }
        $segments = array_values(array_filter(explode('/', (string) $parts['path']), 'strlen'));
        if (count($segments) < 2) { return $v; }
        $last = strtolower(rawurldecode($segments[count($segments) - 1]));
        $words = preg_split('/[^a-z]+/', $last, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === [] || array_diff($words, self::subpageWords()) !== [] || preg_match('/\d/', $last) === 1) { return $v; }
        array_pop($segments);
        return (isset($parts['scheme']) ? $parts['scheme'] . '://' : '//') . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . '/' . implode('/', $segments) . (isset($parts['query']) ? '?' . $parts['query'] : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    /** The number a value holds, as plain digits ("2400000", "1084.97"); null when it holds none. */
    public static function number(string $value): ?string
    {
        $n = RuleValidator::number($value);
        if ($n === null && preg_match('/\d/', $value) !== 1) {
            $n = self::spelled($value);
            // In a search's other languages, by ICU's spell-out rules ("deux millions": Language\LocaleNumbers).
            if ($n === null && !\App\Lib\Harvester\Language\ValueLocale::englishOnly()) { $n = \App\Lib\Harvester\Language\LocaleNumbers::spelled($value); }
        }
        if ($n === null || !is_finite($n)) { return null; }
        if (abs($n - round($n)) < 1e-9) { return number_format(round($n), 0, '.', ''); }
        return rtrim(rtrim(number_format($n, 6, '.', ''), '0'), '.');
    }

    /**
     * The amount a value writes, as plain digits, at its scale ("$120K" is 120000), for a column
     * that holds one end of a range: a range the page writes ("$120K–$180K a year", "120-185K")
     * gives its low end to a low column (salary_min), its high end to a high column (salary_max:
     * app/Config/range_columns.json) and its low end to any other; a scale written only after the
     * last number ("120–185K") applies to each. Null when the value holds no number.
     */
    public static function amount(string $value, string $column = ''): ?string
    {
        // A dash after a letter joins a name to a number ("Model-120"): no minus sign, no range.
        $value = (string) preg_replace('/(?<=\p{L})-(?=\d)/u', ' ', $value);
        // A range only between two amounts: a number (with its scale) on each side of the dash or "to" ("Model-120" is no range).
        $parts = preg_split('/(?<=\d|\d[kKmMbB])\s*(?:[\x{2013}\x{2014}-]|\bto\b)\s*(?=(?:[A-Z]{3}\s?)?[^\s\d\p{L}]{0,3}\s?\d)/u', trim($value)) ?: [$value];
        $nums = [];
        foreach ($parts as $p) {
            if (preg_match('/\d/', $p) !== 1) { continue; }
            $n = RuleValidator::number($p);
            if ($n !== null) { $nums[] = [$n, preg_match('/\d\s*(?:[kmb]|mn|bn)(?![\p{L}])|\d\s*(?:thousand|million|billion)\b/iu', $p) === 1, $p]; }
        }
        if ($nums === []) { return self::number($value); }
        if (count($nums) >= 2) {
            // "120–185K": the last number's scale is the range's.
            $last = $nums[count($nums) - 1];
            if ($last[1]) {
                $plain = (float) (RuleValidator::numberText((string) end($parts)) ?? 0);
                $scale = $plain > 0 ? $last[0] / $plain : null;
                foreach ($nums as $i => [$n, $scaled]) {
                    if (!$scaled && $scale !== null && $scale > 1 && $n < $last[0]) { $nums[$i][0] = $n * $scale; }
                }
            }
        }
        $picked = self::end($column) === 'high' ? $nums[count($nums) - 1] : $nums[0];
        // A number written plainly keeps its written digits ("12.50"); a scaled one is written out ("120K" is 120000).
        if (!$picked[1] && abs($picked[0] - (float) (RuleValidator::numberText($picked[2]) ?? 'NAN')) < 1e-9) { return RuleValidator::numberText($picked[2]); }
        return self::number((string) $picked[0]);
    }

    /** True when a value is given for a period other than the whole one (per hour, a month: app/Config/range_columns.json), which the column does not name. */
    public static function partPeriod(string $value, string $column = ''): bool
    {
        $v = ' ' . mb_strtolower($value) . ' ';
        $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/range_columns.json'), true);
        foreach ((array) ($j['periods'] ?? []) as $p) {
            $p = mb_strtolower((string) $p);
            if ($p === '' || !str_contains($v, str_starts_with($p, '/') ? $p : ' ' . $p . ' ')) { continue; }
            $word = trim((string) preg_replace('/[^a-z]+/', ' ', $p));
            $last = $word === '' ? '' : (string) substr($word, (int) strrpos(' ' . $word, ' '));
            if ($last !== '' && str_contains(strtolower($column), rtrim($last, 'ly'))) { return false; }
            return true;
        }
        return false;
    }

    /** The schema's currency column (type currency, or a name that is or ends in currency), or null. @param array<int, mixed> $schema */
    public static function currencyColumn(array $schema): ?string
    {
        foreach ($schema as $f) {
            [$name, $type] = \App\Lib\Harvester\Entity\Normalizer::describe($f);
            if ($name !== '' && ($type === 'currency' || preg_match('/(^|_)currency$/', strtolower($name)) === 1)) { return $name; }
        }
        return null;
    }

    /** The currency a price's text names (an ISO code, or a sign naming one currency only: app/Config/currency_signs.json), or null. */
    public static function currency(string $value): ?string
    {
        $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/currency_signs.json'), true);
        foreach ((array) ($j['codes'] ?? []) as $code) {
            if (preg_match('/(?<![A-Za-z])' . preg_quote((string) $code, '/') . '(?![A-Za-z])/', $value) === 1) { return (string) $code; }
        }
        $signs = (array) ($j['signs'] ?? []);
        uksort($signs, static fn($a, $b): int => mb_strlen((string) $b) <=> mb_strlen((string) $a));
        foreach ($signs as $sign => $code) {
            $q = preg_quote((string) $sign, '/');
            $re = preg_match('/^\p{L}+$/u', (string) $sign) === 1 ? '/(?<![\p{L}])' . $q . '(?![\p{L}])/iu' : '/(?<![A-Za-z])' . $q . '/u';
            if (preg_match($re, $value) === 1) { return (string) $code; }
        }
        return null;
    }

    /** Which end of a range a column holds, from its name's words: 'low', 'high' or ''. */
    public static function end(string $column): string
    {
        $words = preg_split('/[^a-z]+/', strtolower($column), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        [$low, $high] = self::rangeWords();
        foreach ($words as $w) {
            if (isset($high[$w])) { return 'high'; }
            if (isset($low[$w])) { return 'low'; }
        }
        return '';
    }

    /** @var array{0: array<string, true>, 1: array<string, true>}|null */
    private static ?array $rangeWords = null;

    /** @return array{0: array<string, true>, 1: array<string, true>} */
    private static function rangeWords(): array
    {
        if (self::$rangeWords === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/range_columns.json'), true);
            $f = static fn(array $a): array => array_fill_keys(array_map('strtolower', array_map('strval', $a)), true);
            self::$rangeWords = [$f((array) ($j['low'] ?? [])), $f((array) ($j['high'] ?? []))];
        }
        return self::$rangeWords;
    }

    /** A number written in words ("two million", "one hundred and fifty thousand"), or null. */
    private static function spelled(string $value): ?float
    {
        [$units, $scales] = self::numberWords();
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $best = null;
        $total = 0.0;
        $current = 0.0;
        $seen = false;
        $meaningful = false;
        foreach ($words as $w) {
            if (isset($units[$w])) {
                $current += $units[$w];
                $seen = true;
                if (!in_array($w, ['a', 'an', 'half'], true)) { $meaningful = true; }
            } elseif (isset($scales[$w]) && $seen) {
                $s = $scales[$w];
                if ($s >= 1000) { $total += max($current, 1.0) * $s; $current = 0.0; } else { $current = max($current, 1.0) * $s; }
                $meaningful = true;
            } elseif ($w === 'and' && $seen) {
                continue;
            } elseif ($seen) {
                break;   // the first number written ends here
            }
        }
        if ($seen && $meaningful) { $best = $total + $current; }
        return $best;
    }

    /**
     * The numbers a text writes in words, each with where it stands: [value, byte offset, byte length].
     *
     * @return list<array{0: float, 1: int, 2: int}>
     */
    public static function spelledNumbers(string $text): array
    {
        [$units, $scales] = self::numberWords();
        if (!preg_match_all('/\p{L}+/u', mb_strtolower($text), $m, PREG_OFFSET_CAPTURE)) { return []; }
        $out = [];
        $run = [];
        $flush = static function () use (&$run, &$out): void {
            if ($run !== []) {
                $phrase = implode(' ', array_column($run, 0));
                $n = self::spelled($phrase);
                if ($n !== null) { $out[] = [$n, $run[0][1], $run[count($run) - 1][1] + strlen($run[count($run) - 1][0]) - $run[0][1]]; }
            }
            $run = [];
        };
        foreach ($m[0] as [$w, $at]) {
            if (isset($units[$w]) || ($run !== [] && (isset($scales[$w]) || $w === 'and'))) { $run[] = [$w, $at]; } else { $flush(); }
        }
        $flush();
        return $out;
    }

    private static function tracking(string $name): bool
    {
        [$names, $prefixes] = self::trackingParams();
        if (isset($names[$name])) { return true; }
        foreach ($prefixes as $p) {
            if (str_starts_with($name, $p)) { return true; }
        }
        return false;
    }

    /** @var array{0: array<string, true>, 1: list<string>}|null */
    private static ?array $tracking = null;

    /** @return array{0: array<string, true>, 1: list<string>} */
    private static function trackingParams(): array
    {
        if (self::$tracking === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/tracking_params.json'), true);
            self::$tracking = [array_fill_keys(array_map('strtolower', array_map('strval', (array) ($j['names'] ?? []))), true),
                array_values(array_map('strtolower', array_map('strval', (array) ($j['prefixes'] ?? []))))];
        }
        return self::$tracking;
    }

    /** @var list<string>|null */
    private static ?array $subpage = null;

    /** @return list<string> */
    private static function subpageWords(): array
    {
        if (self::$subpage === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/subpage_words.json'), true);
            self::$subpage = array_values(array_map('strtolower', array_map('strval', (array) ($j['words'] ?? []))));
        }
        return self::$subpage;
    }

    /** @var array{0: array<string, float>, 1: array<string, float>}|null */
    private static ?array $numberWords = null;

    /** @return array{0: array<string, float>, 1: array<string, float>} */
    private static function numberWords(): array
    {
        if (self::$numberWords === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/number_words.json'), true);
            $f = static fn(array $a): array => array_map('floatval', array_change_key_case($a, CASE_LOWER));
            self::$numberWords = [$f((array) ($j['units'] ?? [])), $f((array) ($j['scales'] ?? []))];
        }
        return self::$numberWords;
    }
}
