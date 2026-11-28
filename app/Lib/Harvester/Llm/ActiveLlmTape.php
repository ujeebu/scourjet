<?php
namespace App\Lib\Harvester\Llm;

/**
 * The process's tape (LlmTape), if any: RunCoordinator sets a recorder for the time a pass runs,
 * an offline replay sets its LlmReplay for the time it runs. swap() returns the previous one, to
 * put back after.
 */
final class ActiveLlmTape
{
    private static ?LlmTape $tape = null;

    public static function get(): ?LlmTape
    {
        return self::$tape;
    }

    public static function swap(?LlmTape $tape): ?LlmTape
    {
        $previous = self::$tape;
        self::$tape = $tape;
        return $previous;
    }
}
