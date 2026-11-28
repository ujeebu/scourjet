<?php

declare(strict_types=1);

namespace App\Lib\Engine\Scout;

use App\Lib\Harvester\Parked;

/**
 * The quick first answer (the parked scout_answer, the operator's idea of 2026-11-25): engine v2's planner plans with no web
 * access, its sites and addresses from the model's memory; a first answer from a model with web search gives it real, current
 * pages. Its citations become candidate sources (ScoutPrompt, the plan check's cited addresses), the words of its row names
 * the terms real pages use, and each of its rows a candidate checked by reading the page it cites (ScoutReads), kept only
 * through the usual checks from what the page shows. Its rows are never trusted as they are.
 */
final class Scout
{
    public const SWITCH = 'scout_answer';

    /**
     * The stored answers a process plans with, `<head-to-head run dir>:<arm>[,<fallback arm>]` (StoredScoutSource::fromSpec):
     * bin/battery.php --scout sets it for its searches' workers. Unset: no first answer (no live source is built yet).
     */
    public const ENV = 'SJ_SCOUT_ANSWER';

    public static function on(): bool
    {
        return Parked::on(self::SWITCH);
    }

    /**
     * The install's first-answer source: with the switch on, the stored answers SJ_SCOUT_ANSWER names; null otherwise (off,
     * unset, or a spec that names no head-to-head run's answers: said in the error log).
     */
    public static function source(): ?ScoutSource
    {
        if (!self::on()) { return null; }
        $spec = getenv(self::ENV);
        if (!is_string($spec) || trim($spec) === '') { return null; }
        try {
            return StoredScoutSource::fromSpec(trim($spec));
        } catch (\InvalidArgumentException $e) {
            error_log('SJ first answer: ' . self::ENV . ' names no stored answers: ' . $e->getMessage());
            return null;
        }
    }
}
