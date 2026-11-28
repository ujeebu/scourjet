<?php
namespace App\Lib\Harvester\Money;

/**
 * The id of a decision a search waits on: derived from the search session, how many passes it ran
 * and the step it waits before, so the same decision always has the same id and an approval of an
 * earlier one is told apart (decision_stale).
 */
final class Decision
{
    public static function id(string $searchId, int $passes, string $step): string
    {
        return 'dec_' . substr(hash('sha256', "{$searchId}|{$passes}|{$step}"), 0, 16);
    }
}
