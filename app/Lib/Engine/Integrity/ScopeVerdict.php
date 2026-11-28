<?php

declare(strict_types=1);

namespace App\Lib\Engine\Integrity;

final readonly class ScopeVerdict
{
    public function __construct(
        public string $rowId,
        public string $verdict, // in|out|unsure
        public string $reason = '',
        public string $quote = '',
        public float $confidence = 0.0,
    ) {
    }
}
