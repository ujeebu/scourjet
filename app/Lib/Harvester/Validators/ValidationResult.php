<?php
namespace App\Lib\Harvester\Validators;

final class ValidationResult
{
    public function __construct(
        public readonly bool $valid,
        public readonly ?string $normalized = null,
        public readonly ?string $reason = null,
    ) {}

    public static function ok(string $normalized): self { return new self(true, $normalized); }
    public static function fail(string $reason): self { return new self(false, null, $reason); }
}
