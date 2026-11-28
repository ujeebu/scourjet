<?php
namespace App\Lib\Harvester\Validators;

use App\Lib\Clock;
use App\Lib\Harvester\Language\{LocaleDates, ValueLocale};

/**
 * A date column's value, to its day. A search wholly in English reads it as before (strtotime).
 * A search in other languages reads it as they write it (Language\LocaleDates: "25 mai 2027",
 * "15. März 2026", "2026年3月15日", a numeric day in the order its languages agree on); a form
 * that reader does not know falls back to strtotime, never for a numeric day it could not order
 * (03/04/2026 in a search in French and English is no date: not guessed).
 */
final class DateValidator implements Validator
{
    public function validate(mixed $value, array $row = []): ValidationResult
    {
        $s = trim((string) $value);
        if (!ValueLocale::englishOnly()) {
            $iso = LocaleDates::iso($s);
            if ($iso !== null) {
                return ValidationResult::ok($iso);
            }
            if (preg_match('#\d{1,2}[/.-]\d{1,2}[/.-]\d{2,4}#', \App\Lib\Harvester\Language\LocaleNumbers::ascii($s)) === 1) {
                return ValidationResult::fail('unparseable date');
            }
        }
        $ts = strtotime($s, Clock::now());
        if ($ts === false) {
            return ValidationResult::fail('unparseable date');
        }
        return ValidationResult::ok(date('Y-m-d', $ts));
    }
}
