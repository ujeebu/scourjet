<?php

namespace App\Lib\Harvester\Service;

/**
 * The parts a new search is planned with, as the web app wires them (RunServiceFactory::planningParts): the setup's
 * synthesizer (the request into the search's structure), v1's drafter, and engine v2's source plan (v1's its fallback).
 * The plan review plans its requests with these same parts.
 */
final class PlanningParts
{
    public function __construct(
        public readonly DatasetSynthesizer $synthesizer,
        public readonly PlanDrafter $v1,
        public readonly PlanDrafter $v2,
    ) {}
}
