<?php

namespace App\Controllers;

/**
 * The words of a search page's ?err= codes (moved from DatasetController::datasetError, unchanged): each code a person can be
 * sent back with, as the banner or the reply says it; '' for a code with no banner.
 */
final class DatasetErrors
{
    /** Map an ?err= code to a friendly banner message (empty = no banner). */
    public static function of(string $code): string
    {
        // A change's content check refused for want of credits (AiActionRefused::forCheck): adding needs credits, then why.
        if ($code === 'aicheck_out_of_credits') {
            return \App\Lib\Harvester\Service\AiActionRefused::FOR_CHECK . ' ' . \App\Lib\Harvester\Service\AiActionRefused::message('out_of_credits');
        }
        // An action's AI refused before it was asked (AiActionRefused::code).
        if (str_starts_with($code, 'ai_') && in_array(substr($code, 3), \App\Lib\Harvester\Service\AiActionRefused::REASONS, true)) {
            return \App\Lib\Harvester\Service\AiActionRefused::message(substr($code, 3));
        }
        if (preg_match('/^too_long(?:_(\d+))?$/', $code, $m) === 1) { return \App\Lib\Harvester\Policy\RefusalCopy::tooLong((int) ($m[1] ?? 0)); }
        // Text the usage policy refused (the content check): refused or refused_<category>, in RefusalCopy's words.
        if ($code === 'refused' || (str_starts_with($code, 'refused_') && in_array(substr($code, 8), \App\Lib\Harvester\Policy\UsagePolicy::keys(), true))) {
            return \App\Lib\Harvester\Policy\RefusalCopy::refused($code === 'refused' ? '' : substr($code, 8));
        }
        if ($code === 'policy_unavailable') { return \App\Lib\Harvester\Policy\RefusalCopy::unavailable(); }
        // A change refused while the search planned or another change was on its way (InFlight, a page post).
        if (($busy = \App\Lib\Harvester\Service\InFlight::said($code)) !== '') { return $busy; }
        // An export link followed while the search planned or had no row (RowsOut).
        if (($out = \App\Lib\Harvester\Service\RowsOut::said($code)) !== '') { return $out; }
        $hosted = \App\Lib\Account\Edition::isHosted();   // no keys to check in Settings; Billing and usage, not Credits
        return match ($code) {
            'draft' => $hosted ? 'Could not draft a plan. Try again in a minute.' : 'Could not draft a plan. Add or check your LLM key in Settings.',
            'run'   => $hosted ? 'Could not start the run. Make sure a plan is approved, then try again.' : 'Could not start the run. Make sure a plan is approved and your LLM key is set.',
            'steer_unavailable' => DatasetController::aiUnavailableMessage('Steering'),
            'search' => "That didn't work. Check the search's state and try again.",
            'answer_empty' => 'Pick one of the options, or write what should count.',
            'answers_missing' => 'Pick an answer, write your own, or use the best guesses.',
            'limit_low' => 'Give a credit limit above what this search has spent, or tick No limit.',
            'look_funds' => 'The credits left do not cover a first look. Proceed works as before.',
            'steer'  => "Couldn't save that. Try again.",
            'columns' => "Couldn't save that column. Check the name and try again.",
            'settings' => "Couldn't save the setup. Check the name and try again.",
            'llm_budget' => 'Monthly LLM budget reached, so new runs are paused. Raise it in Settings, or wait until next month.',
            'unavailable' => \App\Lib\Edition\Extensions::operations()->readinessMessage(),
            'balance_unavailable' => \App\Lib\Edition\Extensions::billing()->balanceUnreadMessage(),
            'out_of_credits' => $hosted ? "You're out of credits, so the column can't be filled. Top up on Billing and usage." : "You're out of credits, so the column can't be filled. Top up on the Credits page.",
            'fill_cap' => $hosted ? "This search has used its credit limit, AI included, so the column can't be filled. Raise Max credits in Setup, Limits."
                : "This search has used its credit limit, so the column can't be filled. Raise Max credits in Setup, Limits.",
            'llm_budget_project' => 'This search reached its monthly LLM limit, so new runs are paused. Raise it in Details, or wait until next month.',
            'start_over_running' => "A run is in progress, so this search can't start over now. Stop it first, then start it over.",
            'start_over_plan' => "This search has no plan to run again yet, so it can't start over.",
            // Self-hosted: an update is going on (LocalGate, maintenance mode); nothing new starts until it is done.
            'maintenance' => \App\Lib\Local\Maintenance::MESSAGE,
            'start_over_copy' => "Start over could not keep a copy of what it deletes, so it did not run and nothing was deleted. Try again in a moment.",
            'start_over_copy_stopped' => 'Start over could not keep a copy of what it deletes, so nothing was deleted. Your change is saved and the run is stopped.',
            'clear_copy' => 'A copy of the rows could not be kept before clearing them, so nothing was deleted and the run did not start. Try again in a moment.',
            'stale_page' => 'This page is out of date. Reload it and try again.',
            default => '',
        };
    }
}
