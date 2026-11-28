<?php
namespace App\Lib\Harvester\Validators;

final class GeoValidator implements Validator
{
    public function __construct(private readonly string $city) {}

    public function validate(mixed $value, array $row = []): ValidationResult
    {
        $hay = mb_strtolower((string) $value);
        $needle = mb_strtolower($this->city);
        if ($needle !== '' && str_contains($hay, $needle)) {
            return ValidationResult::ok((string) $value);
        }
        return ValidationResult::fail("address not in {$this->city}");
    }
}
