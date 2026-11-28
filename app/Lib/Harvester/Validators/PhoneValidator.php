<?php
namespace App\Lib\Harvester\Validators;

use App\Lib\Harvester\Entity\LocationRelevance;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumber;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/**
 * The one phone path, for every country (libphonenumber):
 * - a number written with its country code (`+` or `00`) is kept as that number (E.164) when it
 *   is a valid number of that code, never given another code;
 * - a national number takes the search's country (E.164) only when it is a valid number there
 *   and no page signal names another country ($elsewhere: the page's structured address, its
 *   own international numbers, its host's country-code domain); valid in a country those
 *   signals or the search's other countries ($also) name, it is kept as written;
 * - a number that is no valid number of the country it is read in (too short for its code, a
 *   fragment of a registration number, not a number of any country it can be read in) is no
 *   phone (INVALID), never repaired; one that does not parse is none either (UNREADABLE);
 * - a national number no country can be read for (no search country, no page signal) cannot be
 *   checked: it is kept as written, never given a country;
 * - the other members of the search's national numbering plan (countries.json national_dialling:
 *   France with its overseas departments, each with a code of its own) are read with it: a
 *   geographic number of one is kept as written, never given the search's code ("0596 ..." is
 *   Martinique's, not "+33 596 ..."; "01 ..." in a search for Reunion is France's), while a
 *   non-geographic number of the search's own country ("08 ...") stays its own, in E.164;
 * - digits of another script are read as their digits.
 * A value holding several numbers keeps the first (the page's value stays in provenance). Fewer
 * than MIN_DIGITS digits, or no digit: not a phone (NOT_A_PHONE).
 */
final class PhoneValidator implements Validator
{
    private const MIN_DIGITS = 6;

    /** Fewer than MIN_DIGITS digits, or none. */
    public const NOT_A_PHONE = 'not a phone number';
    /** It parses, but it is no valid number of the country it is read in (isValidNumber). */
    public const INVALID = 'not a valid phone number';
    /** Written with a country code that does not parse as one. */
    public const UNREADABLE = 'does not read as a phone number';

    private readonly ?string $region;
    /** @var list<string> */
    private readonly array $elsewhere;
    /** @var list<string> */
    private readonly array $also;

    /**
     * @param ?string $region the search's country (ISO2), or null
     * @param list<string> $elsewhere countries page signals name (ISO2): the search's country is never assumed when one differs
     * @param list<string> $also the search's other countries (ISO2: a search of several), where a national number may be valid too
     */
    public function __construct(?string $region = null, array $elsewhere = [], array $also = [])
    {
        $region = $region !== null ? strtoupper(trim($region)) : '';
        $this->region = preg_match('/^[A-Z]{2}$/', $region) === 1 ? $region : null;
        $this->elsewhere = self::codes($elsewhere);
        // A country's own regions dialled within it on its national numbers (countries.json national_dialling: an
        // overseas department with a code of its own) are read with it.
        $national = [];
        $countries = \App\Lib\Harvester\Entity\Countries::standard();
        foreach ([...($this->region !== null ? [$this->region] : []), ...$this->elsewhere, ...self::codes($also)] as $c) {
            array_push($national, ...$countries->dialledNationally($c));
        }
        $this->national = self::codes($national);
        $this->also = self::codes([...$also, ...$national]);
    }

    /** @var list<string> the regions the given countries dial within them nationally */
    private readonly array $national;

    public function validate(mixed $value, array $row = []): ValidationResult
    {
        // Digits of another script ("٠٥٢٢...", "۰۵۲۲...") are read as the digits they are.
        $text = \App\Lib\Harvester\Language\LocaleNumbers::ascii(trim(is_scalar($value) ? (string) $value : ''));
        $numbers = LocationRelevance::numbersIn($text);
        $raw = trim($numbers[0] ?? '');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) < self::MIN_DIGITS) {
            return ValidationResult::fail($raw === '' ? 'empty' : self::NOT_A_PHONE);
        }
        if (!class_exists(PhoneNumberUtil::class)) {
            return ValidationResult::ok($raw);
        }
        $r = $this->check($raw, $raw);
        // A label written with the number ("05 22 23 49 05 (standard)", "poste 12", "Tel:") is no part of it: the
        // number alone is checked too (the library reads letters as a keypad's digits). Kept as written.
        if (!$r->valid && preg_match('/[+(]?\d[\d\s().\-\/]*\d/', $raw, $m) === 1 && trim($m[0]) !== $raw) {
            $alone = $this->check(trim($m[0]), $raw);
            if ($alone->valid) { return $alone; }
        }
        return $r;
    }

    /** $number checked (E.164 when the rules give it, else $asWritten), or why it is none. */
    private function check(string $number, string $asWritten): ValidationResult
    {
        $raw = $number;
        $util = PhoneNumberUtil::getInstance();
        $compact = preg_replace('/[\s.()\-\/]+/', '', $raw) ?? $raw;
        if (str_starts_with($compact, '+') || str_starts_with($compact, '00')) {
            try {
                $n = $util->parse('+' . ltrim(str_starts_with($compact, '00') ? substr($compact, 2) : $compact, '+'), 'ZZ');
            } catch (NumberParseException) {
                return ValidationResult::fail(self::UNREADABLE);
            }
            return $util->isValidNumber($n) ? ValidationResult::ok($util->format($n, PhoneNumberFormat::E164)) : ValidationResult::fail(self::INVALID);
        }
        $contradicted = $this->elsewhere !== [] && array_diff($this->elsewhere, [$this->region]) !== [];
        $own = null;
        $parsed = null;
        if ($this->region !== null) {
            try { $parsed = $util->parse($raw, $this->region); } catch (NumberParseException) {}
        }
        if ($parsed !== null && !$contradicted && $util->isValidNumber($parsed) && $util->getRegionCodeForNumber($parsed) === $this->region) { $own = $parsed; }
        // A geographic number of another member of the national plan (an overseas department's "0596...", valid in the
        // search's country too) is that member's: kept as written, never given the search's code. A non-geographic one
        // the search's country has (toll-free, premium, shared cost: "08...") stays its own.
        if ($this->national !== [] && ($own === null || self::geographic($util->getNumberType($own))) && $this->planMember($raw, $util, $parsed) !== null) {
            return ValidationResult::ok($asWritten);
        }
        if ($own !== null) {
            return ValidationResult::ok($util->format($own, PhoneNumberFormat::E164));
        }
        // Read in each country the search or the page names: valid in one, it is kept as written.
        $countries = array_values(array_unique(array_merge($this->region !== null ? [$this->region] : [], $this->elsewhere, $this->also)));
        if ($countries === []) {
            return ValidationResult::ok($asWritten);
        }
        foreach ($countries as $c) {
            try {
                if ($util->isValidNumber($util->parse($raw, $c))) {
                    return ValidationResult::ok($asWritten);
                }
            } catch (NumberParseException) {}
        }
        return ValidationResult::fail(self::INVALID);
    }

    /**
     * The member of the national plan (national) $raw is a geographic number of, or null. Read once in the search's
     * country (else the first member); a member with the same national prefix is checked on that national number, any
     * other is read on its own.
     */
    private function planMember(string $raw, PhoneNumberUtil $util, ?PhoneNumber $parsed = null): ?string
    {
        $ref = $this->region ?? $this->national[0];
        if ($parsed === null) {
            try {
                $parsed = $util->parse($raw, $ref);
            } catch (NumberParseException) {
                return null;
            }
        }
        $nsn = $util->getNationalSignificantNumber($parsed);
        $prefix = (string) $util->getMetadataForRegion($ref)?->getNationalPrefix();
        foreach ($this->national as $m) {
            if ($m === $this->region || ($meta = $util->getMetadataForRegion($m)) === null) { continue; }
            // The member's numbers' general shape first (cheap): most members never match.
            $shape = self::$shapes[$m] ??= '/^(?:' . str_replace('/', '\\/', (string) $meta->getGeneralDesc()?->getNationalNumberPattern()) . ')$/';
            if ($shape !== '/^(?:)$/' && preg_match($shape, $nsn) !== 1) { continue; }
            if ((string) $meta->getNationalPrefix() === $prefix) {
                $n = (new PhoneNumber())->setCountryCode($meta->getCountryCode())->setNationalNumber($nsn);
            } else {
                try { $n = $util->parse($raw, $m); } catch (NumberParseException) { continue; }
            }
            if ($util->isValidNumberForRegion($n, $m) && self::geographic($util->getNumberType($n))) { return $m; }
        }
        return null;
    }

    /** @var array<string, string> region => the regular expression of its national numbers' general shape */
    private static array $shapes = [];

    /** A number type that places its holder: a landline or a mobile. */
    private static function geographic(mixed $type): bool
    {
        return in_array($type, [PhoneNumberType::FIXED_LINE, PhoneNumberType::MOBILE, PhoneNumberType::FIXED_LINE_OR_MOBILE], true);
    }

    /** @param list<mixed> $codes @return list<string> the ISO2 codes among them, upper-cased, each once */
    private static function codes(array $codes): array
    {
        $out = array_map(static fn($c): string => strtoupper(trim((string) $c)), $codes);
        return array_values(array_unique(array_filter($out, static fn(string $c): bool => preg_match('/^[A-Z]{2}$/', $c) === 1)));
    }
}
