<?php
namespace App\Lib\Harvester\Policy;

/**
 * The content check could not decide (its AI call failed, timed out or gave an answer it could not
 * read, or no AI is configured where the check must run). For text a person wrote it fails closed
 * (spec 4.4, step 5): nothing is saved, and the person reads "Searches are not available right now.
 * We have been told." (RefusalCopy::UNAVAILABLE). The failure is logged.
 */
final class PolicyUnavailable extends \RuntimeException
{
    public function __construct(public readonly string $surface, string $why = '', ?\Throwable $previous = null)
    {
        parent::__construct('The content check is unavailable (' . $surface . ')' . ($why !== '' ? ': ' . $why : ''), 0, $previous);
    }
}
