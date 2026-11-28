<?php
namespace App\Lib\Harvester\Service;

/**
 * The Usage page's steps of a search's spend, in plain words. A cost line's `op` is
 * "<stage>:<type>" (Pass\PassEventLog: a RunStage value and the event's type, progress, notice or
 * error; "discover:final" for the closing tally; BudgetLedger's "llm:tokens" for the AI). The
 * engine reports what a spend was for by the stage of the event that follows it, so a stage names
 * the work, not one kind of page: "discover" covers list pages, entries' own pages and gap fills
 * alike, and is said as such ("Reading pages"). A notice is part of its step; an error's spend is
 * still spend, folded into its step and said ("some failed"). An op this list does not know is
 * said safely, never shown raw.
 */
final class CostSteps
{
    /** RunStage value => the step's words (the "What happened" list's vocabulary). */
    public const STEPS = [
        'search'   => 'Web searches',
        'discover' => 'Reading pages',
        'extract'  => 'Filling in missing details',
        'score'    => 'Checking rows',
        'learn'    => 'Choosing what to search next',
        'plan'     => 'Planning the search',
        'llm'      => 'AI',
    ];

    /** The AI that planned the search (BudgetLedger::PLANNING_OP), charged when each planning step was done: a line of its own. */
    public const PLANNING = 'Planning';

    /** What an op this list does not know is called. */
    public const OTHER = 'Other work';

    /** The runs older than the cost ledger (no line of their own), counted from their summaries (SpendSummary rule 5). */
    public const EARLIER = 'Earlier runs, no breakdown';

    /** The AI of an action a person took outside a pass (BudgetLedger::ACTION_OP, AiActions): each one a line of its own. */
    public const ASSISTANT = 'Assistant';

    /** What a content check's line says it was for (BudgetLedger::POLICY_OP). */
    public const POLICY_LINE = 'content check';

    /** An action's line: what it was for and the day it was made ("Assistant: steering note, 18 Nov 2026", "Assistant: content check, ..."). */
    public static function actionLabel(string $op, string $ts): string
    {
        // The bill's words for it (AiActions::KINDS), as the screen says them: "run", never the engine's "pass".
        $what = $op === BudgetLedger::POLICY_OP ? self::POLICY_LINE : SearchCopy::runWords(AiActions::KINDS[BudgetLedger::actionKind($op)] ?? 'AI for your request');
        $at = $ts !== '' ? strtotime($ts, \App\Lib\Clock::now()) : false;
        return self::ASSISTANT . ': ' . $what . ($at !== false ? ', ' . gmdate('j M Y', $at) : '');
    }

    /**
     * The step an op belongs to, and whether its spend came with a failure.
     *
     * @return array{label: string, failed: bool}
     */
    public static function of(string $op): array
    {
        $parts = explode(':', strtolower(trim($op)), 2);
        $label = self::STEPS[$parts[0]] ?? self::OTHER;
        return ['label' => $label, 'failed' => ($parts[1] ?? '') === 'error' && $label !== self::OTHER];
    }

    /**
     * A search's cost lines as steps, largest first: each step's credits summed over its ops, and
     * "(some failed)" on a step part of whose spend came with an error. AI lines are left to the
     * caller (hosted shows them in credits, self-hosted in dollars on their own).
     *
     * @param iterable<array{op?: string, credits?: float|int|string, provider?: string}> $lines
     * @return list<array{label: string, credits: float}>
     */
    public static function group(iterable $lines): array
    {
        $steps = [];
        foreach ($lines as $l) {
            $s = self::of((string) ($l['op'] ?? ''));
            $c = (float) ($l['credits'] ?? 0);
            $steps[$s['label']] ??= ['credits' => 0.0, 'failed' => false];
            $steps[$s['label']]['credits'] += $c;
            if ($s['failed'] && $c > 0) { $steps[$s['label']]['failed'] = true; }
        }
        $out = [];
        foreach ($steps as $label => $s) {
            $out[] = ['label' => $label . ($s['failed'] ? ' (some failed)' : ''), 'credits' => $s['credits']];
        }
        usort($out, static fn(array $a, array $b): int => $b['credits'] <=> $a['credits'] ?: strcmp($a['label'], $b['label']));
        return $out;
    }
}
