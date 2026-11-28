<?php
namespace App\Lib\Harvester\Assist;

use App\Lib\Harvester\Service\{AssistLog, RunService};

/** The command center's cost hint under the prompt (moved from DatasetController, unchanged). */
final class AssistHint
{
    /**
     * The composer's hint (spec 3.1, decision 12): what a change in words typically costs the account (the median of its
     * messages of the last 30 days, else of every account's, measured the same way; AssistLog), or null once the account
     * has sent ten (the hint has said its part; false, not null, which a view reads as unset). No figure is typed into
     * the template.
     *
     * @return array{cost: string}|false cost: as an estimate ("about 83 credits", "under $0.01"), '' while nothing was measured yet
     */
    public static function of(RunService $svc, string $workspaceId): array|false
    {
        try {
            $all = $svc->assistAll();
        } catch (\Throwable) {
            return ['cost' => ''];
        }
        if (AssistLog::sentBy($all, $workspaceId) >= 10) { return false; }
        $usd = AssistLog::typicalUsd($all, $workspaceId, \App\Lib\Clock::now());
        return ['cost' => $usd === null ? '' : AssistLog::saidAbout($usd)];
    }
}
