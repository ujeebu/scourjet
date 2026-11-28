<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Harvester\Frontier\Cursor;

/** The stop rules' view of a live pass (PassView), answered from v1's parts and the action model. */
final class LoopPassView implements PassView
{
    /** @param callable(Cursor): bool $eligible */
    public function __construct(private readonly LoopParts $p, private readonly ActionModel $m, private readonly mixed $eligible) {}

    public function roundCap(): ?string
    {
        return $this->p->scheduler->stopBeforeRound();
    }

    public function batchCap(): ?string
    {
        $s = $this->p->scheduler;
        return match (true) {
            $s->isHalted() => 'halted',
            $s->discoveryOver() => 'deadline',
            $s->creditsSpent() => 'max_credits',
            default => null,
        };
    }

    public function halted(): bool
    {
        return $this->p->scheduler->isHalted();
    }

    public function targetMet(): bool
    {
        return $this->p->scheduler->targetMet();
    }

    public function capReached(): bool
    {
        return $this->p->scheduler->stopNow();
    }

    public function noReadLeft(): ?string
    {
        return ($this->p->noReadLeft)();
    }

    public function openLeads(): int
    {
        return $this->p->frontier->openLeads($this->eligible);
    }

    public function linksPending(): bool
    {
        return $this->p->stepper->hasUnresolved();
    }

    public function breadthDone(): bool
    {
        return $this->m->breadthDone($this->p->frontier, $this->eligible);
    }
}
