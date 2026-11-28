<?php
namespace App\Lib\Harvester\Service\Spend;

/**
 * One part of a spend figure (SpendSummary::parts): its label (SpendParts), its credits in the edition's units (hosted the
 * page credits and the AI as credits, self-hosted the page credits), its AI dollars (self-hosted, the person's own AI bill;
 * hosted kept for the record, the credits say it), and unpriced: hosted AI of it that could not be turned into credits.
 */
final class SpendPart
{
    public function __construct(
        public readonly string $label,
        public readonly int $credits,
        public readonly float $aiUsd,
        public readonly bool $unpriced = false,
    ) {}

    /** The two together (the same label). */
    public function plus(self $o): self
    {
        return new self($this->label, $this->credits + $o->credits, $this->aiUsd + $o->aiUsd, $this->unpriced || $o->unpriced);
    }

    /** Nothing to say: no credits, and hosted no AI left unpriced, self-hosted no AI dollar. */
    public function isZero(bool $hosted): bool
    {
        if ($this->credits !== 0) { return false; }
        return $hosted ? !$this->unpriced : round($this->aiUsd, 6) <= 0.0;
    }
}
