<?php
namespace App\Lib\Harvester\Validators;

final class PriceValidator implements Validator
{
    public function validate(mixed $value, array $row = []): ValidationResult
    {
        // The page's number with its thousands separators read as such: $1,084.97 is 1084.97, never 1.084.
        $n = RuleValidator::numberText((string) $value);
        return $n === null ? ValidationResult::fail('no numeric price') : ValidationResult::ok($n);
    }
}
