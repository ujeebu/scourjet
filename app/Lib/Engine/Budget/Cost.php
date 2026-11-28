<?php

declare(strict_types=1);

namespace App\Lib\Engine\Budget;

/** What something costs or cost: credits, AI dollars and seconds, as one value (rule R5). */
final readonly class Cost
{
    public function __construct(
        public int $credits = 0,
        public float $aiUsd = 0.0,
        public float $seconds = 0.0,
    ) {
    }

    public function plus(Cost $other): Cost
    {
        return new Cost($this->credits + $other->credits, $this->aiUsd + $other->aiUsd, $this->seconds + $other->seconds);
    }
}
