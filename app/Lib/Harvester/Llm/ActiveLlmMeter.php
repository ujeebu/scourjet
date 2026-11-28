<?php
namespace App\Lib\Harvester\Llm;

use App\Lib\Harvester\LlmMeter;

/**
 * The pass's AI meter, for calls made with no meter of their own while it is set: the pass end's row-kind
 * net (Judge\KindCheck, parked kind_net) asks after the pass's own calls, from a model wired with no meter.
 * Set, such a call stops at the pass's AI cap and is counted in it (TaphraLlm). RunCoordinator sets it
 * around the pass end's cuts only.
 */
final class ActiveLlmMeter
{
    private static ?LlmMeter $meter = null;

    /** Sets $meter (null: none) and returns the one it replaces. */
    public static function swap(?LlmMeter $meter): ?LlmMeter
    {
        $previous = self::$meter;
        self::$meter = $meter;
        return $previous;
    }

    public static function get(): ?LlmMeter
    {
        return self::$meter;
    }
}
