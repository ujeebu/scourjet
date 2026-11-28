<?php

declare(strict_types=1);

namespace App\Lib\Engine\Budget;

/** A cost held against the budget until it is settled with what was actually spent. */
final class Reservation
{
    public function __construct(
        public readonly int $id,
        public readonly Cost $cost,
        public readonly string $purpose,
        public readonly bool $verification,
    ) {
    }
}
