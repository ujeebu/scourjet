<?php
namespace App\Lib\Harvester\Validators;

interface Validator
{
    /** @param array<string,mixed> $row */
    public function validate(mixed $value, array $row = []): ValidationResult;
}
