<?php
namespace App\Lib\Harvester\Validators;

final class EmailValidator implements Validator
{
    public function validate(mixed $value, array $row = []): ValidationResult
    {
        $v = strtolower(trim((string) $value));
        if (filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
            return ValidationResult::fail('not a valid email');
        }
        return ValidationResult::ok($v);
    }
}
