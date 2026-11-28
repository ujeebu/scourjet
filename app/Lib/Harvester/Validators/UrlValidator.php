<?php
namespace App\Lib\Harvester\Validators;

final class UrlValidator implements Validator
{
    public function validate(mixed $value, array $row = []): ValidationResult
    {
        $v = trim((string) $value);
        if ($v === '') {
            return ValidationResult::fail('empty');
        }
        if (!preg_match('#^https?://#i', $v)) {
            $v = 'https://' . $v;
        }
        if (filter_var($v, FILTER_VALIDATE_URL) === false) {
            return ValidationResult::fail('not a valid url');
        }
        return ValidationResult::ok(rtrim($v, '/'));
    }
}
