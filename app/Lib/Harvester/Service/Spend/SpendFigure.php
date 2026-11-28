<?php
namespace App\Lib\Harvester\Service\Spend;

/**
 * One spend figure: a search's, a run's, what was spent outside runs, or the next run's estimate. pageCredits are the
 * data provider's credits, aiUsd the AI dollars; credits is the figure shown (hosted: page credits plus the AI as
 * credits, each debit rounded up as the bill does; self-hosted: the page credits). money is hosted credits at the
 * account's price, null self-hosted or without a price. unpriced: hosted AI that could not be turned into credits (the
 * credits then hold the page credits and no AI). live: it holds a pass going on now. aiUnknown: an estimate with no AI
 * figure at all (its AI is not estimated, which is never zero).
 */
final class SpendFigure
{
    public function __construct(
        public readonly bool $hosted,
        public readonly float $pageCredits,
        public readonly float $aiUsd,
        public readonly int $credits,
        public readonly ?float $money,
        public readonly bool $unpriced,
        public readonly bool $live,
        public readonly bool $aiUnknown = false,
    ) {}

    public static function zero(bool $hosted): self
    {
        return new self($hosted, 0.0, 0.0, 0, $hosted ? 0.0 : null, false, false);
    }

    /** The two together: money is known only when both are (hosted); unpriced, live and aiUnknown hold when either does. */
    public function plus(self $o): self
    {
        $money = $this->hosted && $this->money !== null && $o->money !== null ? $this->money + $o->money : null;
        return new self($this->hosted, $this->pageCredits + $o->pageCredits, $this->aiUsd + $o->aiUsd, $this->credits + $o->credits,
            $money, $this->unpriced || $o->unpriced, $this->live || $o->live, $this->aiUnknown || $o->aiUnknown);
    }

    public function isZero(): bool
    {
        return $this->credits === 0 && $this->pageCredits <= 0.0 && $this->aiUsd <= 0.0;
    }
}
