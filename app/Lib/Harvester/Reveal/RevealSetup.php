<?php
namespace App\Lib\Harvester\Reveal;

use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Training\ControlLog;

/**
 * What a pass reveals pages with (harvester.yml reveal.*): the revealing reader (its driver
 * picked by RevealDrivers), the phrase lists, the reading LLM's recipe discovery (null: none),
 * Ujeebu's site guides (published recipes), the premium relay check, the pages a host is
 * probed on before a reveal is kept or recorded as failed there, and the training log of the
 * controls each reveal considered (harvester.yml training.log_controls).
 */
final class RevealSetup
{
    public const PROBE_PAGES = 3;
    /** Credits a reveal is taken to cost before any was measured: a rendered scrape's (run 3: 5 a page). */
    public const DEFAULT_JS_CREDITS = 5.0;

    public function __construct(
        public readonly RevealPageReader $reader,
        public readonly RevealVocabulary $vocabulary,
        public readonly ?RevealDiscovery $discovery = null,
        public readonly ?UjeebuKnowledge $guides = null,
        public readonly PremiumRelay $relay = new PremiumRelay([]),
        public readonly int $probePages = self::PROBE_PAGES,
        /** Where the controls each reveal considered are logged as training data (null: not logged). */
        public readonly ?ControlLog $controlLog = null,
    ) {}
}
