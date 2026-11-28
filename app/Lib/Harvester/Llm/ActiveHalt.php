<?php
namespace App\Lib\Harvester\Llm;

/**
 * The halt of the pass this process runs, for its AI calls: once the person stopped or paused the pass (its run cancelled),
 * TaphraLlm starts no new call, as it does past the pass's AI cap. Only a call already in flight finishes. Set by the pass's
 * runner around its engine (RunCoordinator::executeRun); none outside a pass.
 */
final class ActiveHalt
{
    /** @var \Closure(): bool|null */
    private static ?\Closure $probe = null;

    /** Sets the probe (null: none), returning the previous one. @param \Closure(): bool|null $probe */
    public static function swap(?\Closure $probe): ?\Closure
    {
        $previous = self::$probe;
        self::$probe = $probe;
        return $previous;
    }

    public static function halted(): bool
    {
        return self::$probe !== null && (self::$probe)();
    }
}
