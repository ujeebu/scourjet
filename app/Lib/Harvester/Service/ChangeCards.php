<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Parked;

/**
 * The parked change change_cards (app/Config/parked.json): the planner's changes between runs wait as proposals with
 * Apply, Edit and Skip; a change in words is read into a card of before and after lines, and Apply makes a new plan
 * version, before or after a run; a re-plan that fails keeps the plan the person reviewed. They change what the AI is
 * asked, so the switch stays off in both editions until its live check. Off, a change after the first run is saved as a
 * note, as before (SearchCopy::noteSaved), and every prompt is as it was. Kept apart from strategy_approval: neither
 * switch turns the other on; either makes the self-check's changes wait (StrategyProposals::betweenRuns), and only
 * strategy_approval the steering's and the marks'.
 */
final class ChangeCards
{
    /** The parked change's name (app/Config/parked.json). */
    public const SWITCH = 'change_cards';

    public static function on(): bool
    {
        return Parked::on(self::SWITCH);
    }
}
