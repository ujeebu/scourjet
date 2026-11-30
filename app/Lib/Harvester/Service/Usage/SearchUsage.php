<?php
namespace App\Lib\Harvester\Service\Usage;

use App\Lib\Account\CostPerRow;
use App\Lib\Harvester\Domain\{CostEntry, CostLedger, Dataset, Run};
use App\Lib\Harvester\Service\{BudgetLedger, CostSteps, SearchCopy};
use App\Lib\Harvester\Service\Spend\{SpendLedger, SpendPricing, SpendSummary};

/**
 * One search on the Usage page: its row of "Where your credits went" (what it spent, by step in plain words, this UTC
 * month, the cost a row) and its share of the page's totals. Its totals are the one spend truth's (SpendSummary, made
 * through SpendRoot as the command center's: the run going on counted from its events, self-hosted an old record's
 * planning not charged to a run yet), so Usage says what the command center's header says (Task 5c item 7). Its steps are
 * its own detail, read from its cost lines, with a line for what lines can't say: its runs older than the cost ledger
 * (rule 5), the run going on beyond what its lines hold yet, and an old record's planning not charged yet. They add up to
 * its total. The page (CostsController) only adds the shares up.
 *
 * Hosted, each AI line is priced in credits from its own exact dollars as each is debited ($aiCredits): each planning step
 * (charged when it was done, a debit of its own) and each action alone, the passes' AI as what the bill leaves for it (an
 * old record's planning charged with a run is in that run's one debit, rounded up as one: SpendSummary rule 3). A line no
 * one is charged for yet (an action held until Ujeebu confirms it) or ever (absorbed: a planning that failed on our side
 * too) counts in no total; self-hosted the AI is the person's own bill, in dollars.
 */
final class SearchUsage
{
    /** The halt reasons of a pass that stopped at a limit: its credits, its run time, the monthly credit cap. */
    public const LIMIT_HALTS = ['max_credits', 'deadline', 'credit_cap'];

    /**
     * @param array<string,mixed> $entry the page's row of the search (perDataset)
     * @param array<string,float> $providers its data providers' credits by provider, from its lines (no LLM)
     * @param float $unattributed its data credits no line names a provider for (earlier runs, a run going on so far)
     * @param list<array<string,mixed>> $lines its cost lines as arrays, each with the search's name (the page's lists)
     * @param array{run:int, complete:int, live:int, limit:int} $runCounts its runs: run, ran to the end, going on, stopped at a limit
     */
    private function __construct(
        public readonly array $entry,
        public readonly float $dataCredits,
        public readonly float $aiUsd,
        public readonly int $hostedCredits,
        public readonly float $monthlyCap,
        public readonly int $rows,
        public readonly array $providers,
        public readonly array $lines,
        public readonly array $runCounts,
        public readonly float $unattributed = 0.0,
    ) {}

    /**
     * @param list<Run> $runs the search's runs
     * @param int $rowsKept the rows it keeps (its cost a row is over them, as its Done strip's)
     * @param SpendSummary $summary its spend as the command center says it (SpendRoot's DatasetSpend)
     * @param SpendLedger $spend names the action lines held until Ujeebu confirms them (made at SpendRoot)
     * @param \Closure(float): ?int $aiCredits hosted: AI dollars as the account's credits, null without a price
     * @param int $now the time the page is drawn at (this UTC month)
     */
    public static function of(Dataset $ds, CostLedger $led, array $runs, int $rowsKept, SpendSummary $summary, SpendLedger $spend, SpendPricing $pricing, \Closure $aiCredits, int $now): self
    {
        $hosted = $pricing->hosted;
        $lines = array_values($led->entries);
        $heldIds = $spend->notCharged($ds, $lines, $hosted);
        $held = array_flip($heldIds);
        $name = SearchCopy::searchName($ds->name, $ds->objective);

        // Its spend by step, in plain words (CostSteps: the cost lines' stage:type keys). The AI (LLM lines) is a step of its
        // own in the hosted edition, in credits; self-hosted shows it in dollars beside the credits.
        $all = [];
        $dataLines = [];
        $planningLlm = 0.0;   // an old record's planning charged with a run, ledger credits
        $planningSteps = [];  // each planning step's AI, charged when it was done (a line of no run, a debit each), ledger credits
        $passesLlm = 0.0;     // the passes' AI, ledger credits
        $actionLines = [];    // the AI of each action the person took outside a pass (AiActions), newest first
        $notCharged = [];     // hosted: the lines no one is charged for yet (held actions) or ever (absorbed): out of every total
        foreach ($led->entries as $entry) {
            $e = $entry instanceof CostEntry ? $entry->toArray() : (array) $entry;
            $e['datasetName'] = $ds->name;
            $all[] = $e;
            $op = (string) ($e['op'] ?? '');
            if (($e['provider'] ?? '') !== 'LLM') { $dataLines[] = $e; }
            elseif ($op === BudgetLedger::PLANNING_OP && (string) ($e['runId'] ?? '') === '') { $planningSteps[] = (float) ($e['credits'] ?? 0); }
            elseif ($op === BudgetLedger::PLANNING_OP) { $planningLlm += (float) ($e['credits'] ?? 0); }
            // Each action's AI and each content check of a search that ran (BudgetLedger::POLICY_OP): a line of its own, "Assistant".
            elseif (BudgetLedger::isActionOp($op) || $op === BudgetLedger::POLICY_OP) {
                $e['held'] = isset($held[(string) $e['id']]);
                if ($e['held']) { $notCharged[(string) $e['id']] = true; }
                $actionLines[] = $e;
            }
            elseif (BudgetLedger::isAbsorbedOp($op)) { if ($hosted) { $notCharged[(string) $e['id']] = true; } else { $passesLlm += (float) ($e['credits'] ?? 0); } }
            else { $passesLlm += (float) ($e['credits'] ?? 0); }
        }
        usort($actionLines, static fn(array $a, array $b): int => strcmp((string) ($b['ts'] ?? ''), (string) ($a['ts'] ?? '')));
        $charged = array_values(array_filter(array_map(static fn($en) => $en instanceof CostEntry ? $en->toArray() : (array) $en, $led->entries),
            static fn(array $e): bool => !isset($notCharged[(string) ($e['id'] ?? '')])));

        $steps = CostSteps::group($dataLines);
        if ($hosted) {
            $steps = [...$steps, ...self::hostedAi($planningLlm, $passesLlm, $actionLines, $aiCredits, $planningSteps)];
        } else {
            // Self-hosted the planning is the person's own AI bill, in dollars: its steps (each charged when it was done) one line.
            if (array_sum($planningSteps) > 0) { $steps[] = ['label' => CostSteps::PLANNING, 'credits' => 0.0, 'usd' => array_sum($planningSteps) / 1000.0]; }
            foreach ($actionLines as $a) {
                $steps[] = ['label' => CostSteps::actionLabel((string) $a['op'], (string) ($a['ts'] ?? '')), 'credits' => 0.0, 'usd' => (float) ($a['credits'] ?? 0) / 1000.0];
            }
        }

        // What the command center reads that lines can't say: its runs older than the cost ledger (SpendSummary rule 5), the
        // run going on beyond what its lines hold yet (rule 4: its events), an old record's planning not charged to a run yet.
        $older = $summary->fromSummaries();
        // Hosted, its page credits and its AI as credits, each run as its block; self-hosted, its page credits.
        if ($older->credits > 0) { $steps[] = ['label' => CostSteps::EARLIER, 'credits' => (float) $older->credits]; }
        $live = self::liveBeyondLines($summary, $runs, $lines, $pricing, $heldIds);
        if ($live !== null) { $steps[] = $live; }
        if ($summary->planningPendingUsd > 0.0) {
            $steps[] = ['label' => 'Planning for run ' . $summary->nextRun, 'credits' => 0.0] + ($hosted ? ['note' => 'not charged yet'] : ['usd' => $summary->planningPendingUsd]);
        }
        $f = $summary->search;
        if ($hosted) { $steps = self::billedAi($steps, $f->credits); }
        usort($steps, static fn(array $a, array $b): int => isset($a['note']) <=> isset($b['note']) ?: $b['credits'] <=> $a['credits']);

        return new self(
            [
                // What a row cost, as the search's Done strip says it (SpendSummary: its spend over the rows kept).
                'perRow'   => $summary->view($rowsKept)['perRow'],
                'name'     => $name['short'],
                'fullName' => $name['full'],
                'id'       => $ds->id,
                'used'     => $f->pageCredits,   // credit figure = data-provider only
                'shown'    => $f->credits,       // as the command center says it (hosted: the AI in credits too)
                // What it spent this UTC month (the ledger's `monthly` is the monthly cap, not a spend): its cost lines
                // stamped this month, hosted with the AI as credits.
                'monthly'  => (float) self::spentThisMonth($hosted ? $charged : $led->entries, $now),
                'llm'      => $f->aiUsd,         // its AI bill in USD
                'lines'    => $steps,
            ],
            $f->pageCredits,
            $f->aiUsd,
            $hosted ? $f->credits : 0,
            (float) $led->monthly,
            (int) ($ds->toArray()['stats']['rows'] ?? 0),
            $providers = self::providers($led),
            $all,
            self::runCounts($runs),
            max(0.0, $f->pageCredits - array_sum($providers)),
        );
    }

    /**
     * A search deleted since, as Usage still counts it (DeletedSearches): "Deleted search", no link, the figures it had when
     * it was deleted, and its cost lines (kept, with no content) in the page's lists and this month's spend. A search
     * deleted before its figures were kept is read from its lines alone (its data credits, its AI). Null when it spent
     * nothing.
     *
     * @param array<string, mixed> $kept DeletedSearches::of()'s line for it
     * @param \Closure(float): ?int $aiCredits hosted: AI dollars as the account's credits, null without a price
     */
    public static function ofDeleted(string $id, array $kept, CostLedger $led, bool $hosted, \Closure $aiCredits, int $now): ?self
    {
        $u = is_array($kept['usage'] ?? null) ? $kept['usage'] : null;
        $notCharged = array_flip(array_map('strval', (array) ($u['notCharged'] ?? [])));
        $lines = [];
        $charged = [];
        $data = 0.0; $aiLedger = 0.0;
        foreach ($led->entries as $entry) {
            $e = $entry instanceof CostEntry ? $entry->toArray() : (array) $entry;
            $e['datasetName'] = DeletedSearches::NAME;
            $lines[] = $e;
            if (!isset($notCharged[(string) ($e['id'] ?? '')])) { $charged[] = $e; }
            if (($e['provider'] ?? '') !== 'LLM') { $data += (float) ($e['credits'] ?? 0); }
            elseif (!BudgetLedger::isAbsorbedOp((string) ($e['op'] ?? ''))) { $aiLedger += (float) ($e['credits'] ?? 0); }
        }
        if ($u === null) {
            // Only its lines: its data credits and its AI as they say them.
            $aiUsd = $aiLedger / 1000.0;
            $hostedCredits = $hosted ? (int) round($data) + (int) ($aiUsd > 0 ? ($aiCredits($aiUsd) ?? 0) : 0) : 0;
            $u = ['entry' => ['used' => $data, 'shown' => $hosted ? $hostedCredits : $data, 'llm' => $aiUsd, 'perRow' => '', 'lines' => []],
                'dataCredits' => $data, 'aiUsd' => $aiUsd, 'hostedCredits' => $hostedCredits, 'providers' => self::providers($led),
                'unattributed' => 0.0, 'runCounts' => ['run' => 0, 'complete' => 0, 'live' => 0, 'limit' => 0]];
        }
        $entry = (array) ($u['entry'] ?? []);
        if ((float) ($entry['shown'] ?? $entry['used'] ?? 0) <= 0.0 && (float) ($entry['llm'] ?? 0) <= 0.0 && $data <= 0.0 && $aiLedger <= 0.0) { return null; }
        $runs = array_replace(['run' => 0, 'complete' => 0, 'live' => 0, 'limit' => 0], array_map('intval', (array) ($u['runCounts'] ?? [])));
        $runs['live'] = 0;
        return new self(
            [
                'perRow'   => (string) ($entry['perRow'] ?? ''),
                'name'     => DeletedSearches::NAME,
                'fullName' => DeletedSearches::NAME,
                'id'       => $id,
                'deleted'  => true,
                'used'     => (float) ($entry['used'] ?? 0),
                'shown'    => $entry['shown'] ?? $entry['used'] ?? 0,
                'monthly'  => (float) self::spentThisMonth($hosted ? $charged : $lines, $now),
                'llm'      => (float) ($entry['llm'] ?? 0),
                'lines'    => array_values(array_filter((array) ($entry['lines'] ?? []), 'is_array')),
            ],
            (float) ($u['dataCredits'] ?? 0),
            (float) ($u['aiUsd'] ?? 0),
            (int) ($u['hostedCredits'] ?? 0),
            0.0,
            0,
            array_map('floatval', (array) ($u['providers'] ?? [])),
            $lines,
            $runs,
            (float) ($u['unattributed'] ?? 0),
        );
    }

    /**
     * The run going on, what it spent beyond what its lines hold yet (its events: SpendSummary rule 4), on a line of its
     * own ("Run 3 so far, no breakdown yet"): hosted in credits, self-hosted its page credits and AI dollars. Null when none.
     *
     * @param list<Run> $runs
     * @param list<CostEntry> $lines
     * @param list<string> $heldIds
     * @return array<string,mixed>|null
     */
    private static function liveBeyondLines(SpendSummary $summary, array $runs, array $lines, SpendPricing $pricing, array $heldIds): ?array
    {
        foreach ($runs as $run) {
            $now = $summary->runs[$run->id] ?? null;
            if ($now === null || !$now->live) { continue; }
            $lined = SpendSummary::forRun($run, $lines, [], false, $pricing, $heldIds);
            $credits = max(0, $now->credits - $lined->credits);
            $usd = max(0.0, $now->aiUsd - $lined->aiUsd);
            if ($credits === 0 && round($usd, 6) <= 0.0) { return null; }
            return ['label' => 'Run ' . $run->cycle . ' so far, no breakdown yet', 'credits' => (float) $credits] + ($pricing->hosted || round($usd, 6) <= 0.0 ? [] : ['usd' => $usd]);
        }
        return null;
    }

    /**
     * Hosted: the passes' AI line as the bill leaves it, so the steps add up to the search's credits: each run's AI is one
     * debit with the planning charged with it, rounded up as one (SpendSummary rule 3), where the steps price the planning
     * on its own; the credit or so between them is the passes' AI's.
     *
     * @param list<array<string,mixed>> $steps
     * @return list<array<string,mixed>>
     */
    private static function billedAi(array $steps, int $total): array
    {
        $diff = $total - (int) array_sum(array_map(static fn(array $l): float => isset($l['note']) ? 0.0 : (float) $l['credits'], $steps));
        if ($diff === 0) { return $steps; }
        foreach ($steps as $k => $l) {
            if (($l['label'] ?? '') === CostSteps::STEPS['llm'] && $l['credits'] + $diff > 0) { $steps[$k]['credits'] = (float) ($l['credits'] + $diff); break; }
        }
        return $steps;
    }

    /**
     * A search's spend this UTC month from its cost lines: the data provider's credits, plus hosted the AI (LLM lines, US
     * dollars x 1000) as credits (CostPerRow::total).
     *
     * @param list<CostEntry|array> $entries
     */
    public static function spentThisMonth(array $entries, int $now): int
    {
        $month = gmdate('Y-m', $now);
        $credits = 0.0; $aiUsd = 0.0;
        foreach ($entries as $entry) {
            $e = $entry instanceof CostEntry ? $entry->toArray() : (array) $entry;
            if (!str_starts_with((string) ($e['ts'] ?? ''), $month)) { continue; }
            if (($e['provider'] ?? '') === 'LLM') { $aiUsd += (float) ($e['credits'] ?? 0) / 1000.0; } else { $credits += (float) ($e['credits'] ?? 0); }
        }
        return CostPerRow::total($credits, $aiUsd);
    }

    /**
     * Hosted: each AI line in credits from its own exact dollars, as each is debited (Ujeebu's formula at the account's
     * price): the planning (one line: each step's debit, and an old record's planning charged with a run), each action
     * outside a pass (each debited apart: "Assistant: steering note, 18 Nov 2026"), the passes' AI. An action whose debit is
     * held until Ujeebu confirms its ids says so, and counts in no total until it is sent; a line with no price to say it in
     * is left out of the lines and the total alike.
     *
     * @param list<array<string,mixed>> $actionLines
     * @param \Closure(float): ?int $aiCredits
     * @param list<float> $planningSteps each planning step's AI, ledger credits
     * @return list<array<string,mixed>> the steps
     */
    private static function hostedAi(float $planningLlm, float $passesLlm, array $actionLines, \Closure $aiCredits, array $planningSteps = []): array
    {
        $steps = [];
        $ai = [];
        $planning = 0;
        $priced = true;
        foreach ([...$planningSteps, ...($planningLlm > 0 ? [$planningLlm] : [])] as $credits) {
            $c = $aiCredits($credits / 1000.0);
            if ($c === null) { $priced = false; } else { $planning += $c; }
        }
        if ($priced && $planning > 0) { $steps[] = ['label' => CostSteps::PLANNING, 'credits' => (float) $planning]; }
        foreach ($actionLines as $a) {
            $line = ['label' => CostSteps::actionLabel((string) $a['op'], (string) ($a['ts'] ?? '')), 'usd' => (float) ($a['credits'] ?? 0) / 1000.0];
            if ($a['held']) { $steps[] = ['label' => $line['label'], 'credits' => 0.0, 'note' => 'not charged yet']; continue; }
            $ai[] = $line;
        }
        if ($passesLlm > 0) { $ai[] = ['label' => CostSteps::STEPS['llm'], 'usd' => $passesLlm / 1000.0]; }
        foreach ($ai as $line) {
            $c = $aiCredits($line['usd']);
            if ($c !== null && $c > 0) { $steps[] = ['label' => $line['label'], 'credits' => (float) $c]; }
        }
        return $steps;
    }

    /** Its data providers' credits by provider, from its lines, no LLM (dollars, said apart). @return array<string,float> */
    private static function providers(CostLedger $led): array
    {
        $out = [];
        foreach ($led->byProvider as $provider => $credits) {
            if ($provider !== 'LLM') { $out[(string) $provider] = (float) $credits; }
        }
        return $out;
    }

    /**
     * Its runs: run, ran to the end, going on now, and stopped at a limit (a pass's credit or time limit, the monthly cap).
     * A pass its owner stopped, or one that failed, is none of the last three.
     *
     * @param list<Run> $runs
     * @return array{run:int, complete:int, live:int, limit:int}
     */
    private static function runCounts(array $runs): array
    {
        $n = ['run' => 0, 'complete' => 0, 'live' => 0, 'limit' => 0];
        foreach ($runs as $run) {
            $n['run']++;
            $st = $run->status->value;
            if ($st === 'complete') { $n['complete']++; }
            elseif ($st === 'running' || $st === 'queued') { $n['live']++; }
            elseif ($st === 'halted' && in_array((string) $run->haltReason, self::LIMIT_HALTS, true)) { $n['limit']++; }
        }
        return $n;
    }
}
