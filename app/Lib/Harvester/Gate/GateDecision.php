<?php
namespace App\Lib\Harvester\Gate;

final class GateDecision
{
    public function __construct(
        public readonly bool $keep,
        public readonly bool $escalate,
        public readonly string $reason = '',
    ) {}
}
