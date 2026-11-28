<?php
namespace App\Lib\Harvester\Validators;

use App\Lib\Clock;

/**
 * Applies LLM-authored, declarative rules from the job config (deterministically, no LLM
 * at validation time). Supported rules: contains, regex, in (enum), min, max. On a text field
 * (type string or text) min and max bound the value's length in characters: a title "min 5"
 * is five characters, never a number in the title of at least 5. On any other field they bound
 * the number the value holds.
 */
final class RuleValidator implements Validator
{
    private const TEXT_TYPES = ['string', 'text'];

    /**
     * @param array<string,mixed> $rules
     * @param ?string $type the field's type (null: numeric bounds, as for a field of no stated type)
     */
    public function __construct(private readonly array $rules, private readonly ?string $type = null) {}

    public function validate(mixed $value, array $row = []): ValidationResult
    {
        $s = is_string($value) ? trim($value) : (string) $value;
        if ($s === '') {
            return ValidationResult::fail('empty');
        }
        $r = $this->check($s);
        // A date field's rules are written for its ISO form (^2027-): a date as a page writes it
        // ("25 May 2027") is checked as that form too, and kept in it when only that form passes.
        if (!$r->valid && strtolower(trim((string) $this->type)) === 'date' && ($iso = self::isoDate($s)) !== null && $iso !== $s) {
            $iso = $this->check($iso);
            if ($iso->valid) {
                return $iso;
            }
        }
        return $r;
    }

    /**
     * The ISO form of a date that names its day, month and year ("25 May 2027", "January 21,
     * 2027"); null for anything less (a month and year is never given a day, a relative date never
     * a year).
     */
    public static function isoDate(string $s): ?string
    {
        // A search not wholly in English reads a date as its languages write it ("25 mai 2027", "2026年3月15日").
        if (!\App\Lib\Harvester\Language\ValueLocale::englishOnly() && mb_strlen($s) <= 60) {
            return \App\Lib\Harvester\Language\LocaleDates::iso($s);
        }
        // A numeric day whose order the value itself tells (parked: multi_country_reading): its day past 12 ("15/02/2027", which
        // strtotime reads month first and refuses), or written with dots, day first wherever dots are written (05.02.2027).
        $told = \App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Entity\CountryGroups::SWITCH);
        if (mb_strlen($s) > 40 || ($ts = strtotime($s, Clock::now())) === false) {
            return $told && mb_strlen($s) <= 60 ? \App\Lib\Harvester\Language\LocaleDates::toldDay($s) : null;
        }
        // 05/06/2027 is May 6 or 5 June depending on the page's country: no form is given to it.
        if (preg_match('#^(\d{1,2})([/.-])(\d{1,2})([/.-])\d{2,4}$#', $s, $d) && (int) $d[1] <= 12 && (int) $d[3] <= 12 && $d[1] !== $d[3]) {
            return $told && $d[2] === '.' && $d[4] === '.' ? \App\Lib\Harvester\Language\LocaleDates::toldDay($s) : null;
        }
        $tokens = preg_match_all('/\d+/', $s, $m) ? array_map('intval', $m[0]) : [];
        if (!in_array((int) date('Y', $ts), $tokens, true) || !in_array((int) date('j', $ts), array_diff($tokens, [(int) date('Y', $ts)]), true)) {
            return null;
        }
        return date('Y-m-d', $ts);
    }

    /**
     * Whether a rule that names a country ("France") and a value name the same country another way: its code ("FR"), its
     * demonym ("française"), "City, Country" (Countries). A rule that names no country is never met this way.
     */
    private static function sameCountry(string $needle, string $value): bool
    {
        $countries = \App\Lib\Harvester\Entity\Countries::standard();
        $code = $countries->named($needle);
        if ($code === null) { return false; }
        return in_array($code, [...$countries->codesOf($value), ...$countries->placesIn($value)['named']], true);
    }

    private function check(string $s): ValidationResult
    {

        if (isset($this->rules['contains']) && $this->rules['contains'] !== '') {
            if (stripos($s, (string) $this->rules['contains']) === false && !self::sameCountry((string) $this->rules['contains'], $s)) {
                return ValidationResult::fail("must contain '{$this->rules['contains']}'");
            }
        }

        if (isset($this->rules['regex']) && $this->rules['regex'] !== '') {
            $pattern = '#' . str_replace('#', '\\#', (string) $this->rules['regex']) . '#u';
            $ok = @preg_match($pattern, $s);
            if ($ok === false) {
                return ValidationResult::fail('invalid regex rule');
            }
            if ($ok === 0) {
                return ValidationResult::fail('does not match pattern');
            }
        }

        // A date bound (a constraint stated in words, RequestRanges::constraints): the value's own date, compared;
        // a value that writes no whole date (a year alone) holds none and is unknown, never outside.
        if (isset($this->rules['after']) || isset($this->rules['before'])) {
            $d = self::isoDate($s);
            if ($d === null) { return ValidationResult::fail('no date'); }
            if (isset($this->rules['after']) && $d < (string) $this->rules['after']) { return ValidationResult::fail('before the bound'); }
            if (isset($this->rules['before']) && $d > (string) $this->rules['before']) { return ValidationResult::fail('after the bound'); }
        }

        if (isset($this->rules['in']) && is_array($this->rules['in'])) {
            $canonical = null;
            foreach ($this->rules['in'] as $opt) {
                if (mb_strtolower($s) === mb_strtolower((string) $opt)) {
                    $canonical = (string) $opt;
                    break;
                }
            }
            if ($canonical === null) {
                return ValidationResult::fail('not in allowed set');
            }
            $s = $canonical;   // normalize to the configured spelling
        }

        if ((isset($this->rules['min']) || isset($this->rules['max'])) && in_array(strtolower(trim((string) $this->type)), self::TEXT_TYPES, true)) {
            $len = mb_strlen($s);
            if (isset($this->rules['min']) && is_numeric($this->rules['min']) && $len < (float) $this->rules['min']) {
                return ValidationResult::fail('shorter than min');
            }
            if (isset($this->rules['max']) && is_numeric($this->rules['max']) && $len > (float) $this->rules['max']) {
                return ValidationResult::fail('longer than max');
            }
        } elseif (isset($this->rules['min']) || isset($this->rules['max'])) {
            $num = self::number($s);
            if ($num === null) {
                return ValidationResult::fail('not numeric');
            }
            if (isset($this->rules['min']) && $num < (float) $this->rules['min']) {
                return ValidationResult::fail('below min');
            }
            if (isset($this->rules['max']) && $num > (float) $this->rules['max']) {
                return ValidationResult::fail('above max');
            }
        }

        return ValidationResult::ok($s);
    }

    /** A number as pages write it, with an optional scale (2.1M, 657K, 1.2 million). */
    private const NUMBER = '/(-?\d+(?:[.,]\d+|[\x{00A0}\x{202F} ]\d{3}(?!\d))*)(?:([kmb]|mn|bn)(?![\p{L}])|\s*(thousand|million|billion)\b)?/iu';

    /**
     * The first number a value writes, as plain digits with a decimal point and no thousands
     * separators ("$1,084.97" is 1084.97, "1.249,90" is 1249.90, "249,90" is 249.90); null when it holds none.
     */
    public static function numberText(string $s): ?string
    {
        $s = \App\Lib\Harvester\Language\LocaleNumbers::ascii($s);   // digits of any script (١٢٣)
        return preg_match(self::NUMBER, $s, $m) ? self::plain($m[1]) : null;
    }

    /** A written number's digits read: the thousands separators out, the decimal mark a point. */
    private static function plain(string $written): ?string
    {
        $digits = (string) preg_replace('/[\x{00A0}\x{202F} ]/u', '', $written);
        // One mark and three digits after it ("1.250", "1,250"): read with the decimal mark of the
        // search's languages (Language\LocaleNumbers); a search wholly in English reads it as before.
        if (!\App\Lib\Harvester\Language\ValueLocale::englishOnly() && \App\Lib\Harvester\Language\LocaleNumbers::eitherMark($digits)) {
            $mark = \App\Lib\Harvester\Language\LocaleNumbers::decimalMark();
            $digits = $mark === ',' ? str_replace([".", ","], ['', '.'], $digits) : str_replace(',', '', $digits);
            return is_numeric($digits) ? $digits : null;
        }
        $dot = strrpos($digits, '.');
        $comma = strrpos($digits, ',');
        if ($dot !== false && $comma !== false) {
            // Both: the last one is the decimal mark.
            $digits = $dot > $comma ? str_replace(',', '', $digits) : str_replace(['.', ','], ['', '.'], $digits);
        } elseif ($comma !== false) {
            // Commas only: thousands when every group after one has three digits (1,200,000), else a decimal comma (249,90).
            $digits = preg_match('/^-?\d{1,3}(,\d{3})+$/', $digits) ? str_replace(',', '', $digits) : str_replace(',', '.', $digits);
        } elseif ($dot !== false && substr_count($digits, '.') > 1) {
            $digits = str_replace('.', '', $digits);   // 1.200.000
        }
        return is_numeric($digits) ? $digits : null;
    }

    private const SCALE = ['k' => 1e3, 'thousand' => 1e3, 'm' => 1e6, 'mn' => 1e6, 'million' => 1e6, 'b' => 1e9, 'bn' => 1e9, 'billion' => 1e9];

    /**
     * The first number the value holds: its thousands separators (a comma or dot before groups of
     * three digits, a space) read as such, a decimal comma as a decimal, and a count's short form
     * (2.1M, 657K, 1.2 million) at its scale. Null when it holds none.
     */
    public static function number(string $s): ?float
    {
        $s = \App\Lib\Harvester\Language\LocaleNumbers::ascii($s);   // digits of any script (١٢٣)
        if (!preg_match(self::NUMBER, $s, $m)) {
            return null;
        }
        $digits = self::plain($m[1]);
        if ($digits === null) {
            return null;
        }
        $scale = strtolower((string) (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '')));
        return (float) $digits * (self::SCALE[$scale] ?? 1.0);
    }
}
