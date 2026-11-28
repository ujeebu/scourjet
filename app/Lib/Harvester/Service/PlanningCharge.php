<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Account\{ActionDebits, Edition};
use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, SearchState};
use App\Lib\Harvester\Money\SearchMoney;

/**
 * A search's planning, charged when it is spent (the operator's decision of 2026-11-23: "planning fees are not on us,
 * planning accepted or not has a fee"). Each planning step's AI (the request's reading, the setup's draft, engine v2's
 * deciding call, a re-plan from the plan card or the prompt, a plan drafted from Setup, a change read before the first run,
 * a content check before it) is charged to the search when the step is done: the plan delivered, a question asked before
 * planning, the draft or the reading returned. Whether the first run is then approved, declined or never run changes
 * nothing. Its dollars are the API's own usage priced by the one price table (Llm\SpendProbe), never an estimate.
 *
 * - One cost line per step: op llm:planning (BudgetLedger::PLANNING_OP, "Planning" on Usage), id ai_planning_<step>, of
 *   no run (a group of its own: Spend\SpendSummary rule 7). Written again, it is the same line.
 * - Hosted, one debit per step (Account\HostedPlanningBilling: sj_pass_planning_<search>_<step>, idempotent at Ujeebu),
 *   written before its line, sent after it, taken back unsent when the line could not be written. Self-hosted the AI is
 *   the person's own bill: the line alone, counted in the search's spend at once.
 * - On a search an API key made, booked on that key's monthly budget too, as an entry of its own (ai_planning_<step>), as an
 *   AI action's is. Its spend guard counts it already (the planning phase: the API's planning allowance stays a cap on the
 *   planning's worst, never its price).
 * - Kept on the dataset (stats.planning_ai): the total, and each step with the search session it goes with. A step is open
 *   until a pass ends (countWith: the session that pass belongs to); an open step goes with the session the search is in
 *   now. No credit limit counts it (Spend\LimitCredits: the limits are the runs'); the limit decision says it apart
 *   (sessionUsd), as the header shows it in the spend.
 *
 * A planning that fails (an exception, a provider error, the guard refusing a step) is charged as any planning is (the
 * operator, 2026-11-23: "failed planning charged"): what its AI spent before it failed is a step of its own (absorb keeps its
 * name for the failed path). The AI of the request's content check, made as the search is created, waits on the dataset
 * (stats.planning_ai.held) for the first planning step, completed or failed, and is charged with it.
 *
 * Old records: a search planned before this rule may still hold its drafting AI not charged yet (stats.planning with no
 * pass): it is charged once, with the search's next pass, as it was promised when it was planned (RunService::chargePlanning,
 * HostedPassBilling::settle); a search that never runs again is never charged for it. Nothing here touches it.
 *
 * None of it throws: a billing failure never fails the planning.
 */
final class PlanningCharge
{
    /** The prefix of a step's cost line, key ledger entry and debit (ai_planning_<step>, sj_pass_planning_<search>_<step>). */
    public const PREFIX = 'planning_';

    /** The most steps a dataset keeps by name (the newest; the total keeps every one). */
    private const STEPS_KEPT = 50;

    public function __construct(
        private readonly DatasetRecords $records,
        private readonly BudgetLedger $ledger,
        /** Its debits (hosted: HostedPlanningBilling; self-hosted it records none). */
        private readonly ActionDebits $debits = new \App\Lib\Edition\ByEdition\ActionDebitsByEdition(planning: true),
        /** The searches' spend guards and the budgets beside their own (an API key's); null: none. */
        private readonly ?SearchMoney $money = null,
    ) {}

    /** Charges planning step $step of $datasetId: $usd of AI, with what the request's check held for it. */
    public function charge(string $datasetId, string $step, float $usd): void
    {
        $this->settle($datasetId, $step, $usd, false);
    }

    /** A planning step that failed: charged as any step is (the operator, 2026-11-23), hosted and self-hosted. */
    public function absorb(string $datasetId, string $step, float $usd): void
    {
        $this->settle($datasetId, $step, $usd, true);
    }

    /**
     * Why $ds's account cannot be charged a planning now, as an AI action is refused before any AI is asked (hosted:
     * HostedActionBilling::funds): out_of_credits (nothing left, or credits owed), account_blocked, not_verified. Null when it
     * can, self-hosted, or when the balance cannot be read now (planning goes on; its debit waits in the outbox if it must).
     */
    public static function refusal(Dataset $ds): ?string
    {
        if (!Edition::isHosted()) { return null; }
        try {
            \App\Lib\Edition\Extensions::billing()->actionFunds($ds);
        } catch (AiActionRefused $e) {
            return in_array($e->reason, ['out_of_credits', 'account_blocked', 'not_verified'], true) ? $e->reason : null;
        } catch (\Throwable) {
            return null;
        }
        return null;
    }

    /**
     * The AI dollars of each planning step charged on $ds that goes with its search session $s: the steps counted with a
     * pass of that session, and the open ones when $s is the session the search is in now. Each is a debit of its own
     * (rounded up on its own, as the header prices each line). The session's credit limits leave them out and their
     * decision says them apart (Spend\LimitCredits::planning). @return list<float>
     */
    public static function sessionUsd(Dataset $ds, SearchState $s): array
    {
        $current = ($ds->search['id'] ?? null) === $s->id;
        $out = [];
        foreach (self::steps($ds) as $step) {
            $of = $step['search'] ?? null;
            if ($of === $s->id || ($of === null && $current)) { $out[] = (float) ($step['usd'] ?? 0.0); }
        }
        return array_values(array_filter($out, static fn(float $u): bool => $u > 0.0));
    }

    /** All the planning AI charged on $ds, in dollars: its steps', and an old record's (charged with a pass, or not yet). */
    public static function totalUsd(Dataset $ds): float
    {
        $p = $ds->stats['planning'] ?? null;
        $old = is_array($p) ? (float) ($p['usd'] ?? 0.0) : 0.0;
        return round((float) ($ds->stats['planning_ai']['usd'] ?? 0.0) + $old, 8);
    }

    /** True when $ds's planning is charged step by step (this rule), not with its first pass (an old record). */
    public static function chargedApart(Dataset $ds): bool
    {
        return is_array($ds->stats['planning_ai'] ?? null) || !is_array($ds->stats['planning'] ?? null);
    }

    /**
     * The open steps of $datasetId (charged, counted by no session yet) counted from now on with its search session
     * $sessionId: a pass of it ended (RunService::chargePlanning). Nothing when none is open.
     */
    public function countWith(string $datasetId, string $sessionId): void
    {
        if ($sessionId === '') { return; }
        $this->records->patch($datasetId, static function (Dataset $d) use ($sessionId): array {
            $p = $d->stats['planning_ai'] ?? null;
            if (!is_array($p) || !is_array($p['steps'] ?? null)) { return []; }
            $changed = false;
            foreach ($p['steps'] as $k => $step) {
                if (is_array($step) && !isset($step['search'])) { $p['steps'][$k]['search'] = $sessionId; $changed = true; }
            }
            return $changed ? ['stats' => array_replace($d->stats, ['planning_ai' => $p])] : [];
        });
    }

    /** @return array<string, array{usd?: float, at?: string, search?: string}> $ds's planning steps by step id */
    private static function steps(Dataset $ds): array
    {
        $steps = $ds->stats['planning_ai']['steps'] ?? [];
        return is_array($steps) ? array_filter($steps, 'is_array') : [];
    }

    /**
     * What the step spent, recorded and billed once (as an action's is: AiActions::settle). $failed: the step failed on our
     * side. A failure here is logged and never fails the planning.
     */
    private function settle(string $datasetId, string $step, float $usd, bool $failed): void
    {
        $step = (string) preg_replace('/[^A-Za-z0-9_]/', '', $step);
        if ($step === '') { return; }
        try {
            // The same step again (a retry of the same call): charged once, its line, debit and key entry as they are.
            if (isset(self::steps($this->records->get($datasetId))[$step])) { return; }
            $usd = round(max(0.0, $usd) + $this->takeHeld($datasetId), 8);
            if ($usd <= 0.0) { return; }
            $ds = $this->records->get($datasetId);
            $actionId = self::PREFIX . $step;
            // A failed step is charged too (the operator, 2026-11-23): nothing of a planning is ScourJet's own any more.
            $absorbed = false;
            // Hosted, its debit is written before its cost line, so a page that reads the line finds its debit.
            $debit = $absorbed ? null : $this->debits->record($ds, $step, CostSteps::PLANNING, $usd);
            try {
                $this->ledger->recordPlanningStep($ds->id, $actionId, $usd, $absorbed);
            } catch (\Throwable $e) {
                // No line, so no spend shows it: its debit is taken back unsent and it is not charged (one already sent stands).
                $kept = $debit !== null && !$this->debits->withdraw($ds, $debit);
                error_log('SJ planning ' . $actionId . ' of ' . $ds->id . ': its cost line (' . $usd . ' USD) was not written' . ($kept ? '' : ', so it is not billed') . ': ' . $e::class);
                if (!$kept) { return; }
            }
            if ($absorbed) { return; }
            $added = false;
            $this->records->patch($ds->id, static function (Dataset $d) use ($step, $usd, &$added): array {
                $p = is_array($d->stats['planning_ai'] ?? null) ? $d->stats['planning_ai'] : [];
                $steps = is_array($p['steps'] ?? null) ? $p['steps'] : [];
                if (isset($steps[$step])) { return []; }   // charged already (the same step at once, elsewhere): once
                $steps[$step] = ['usd' => $usd, 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
                $p['steps'] = array_slice($steps, -self::STEPS_KEPT, null, true);
                $p['usd'] = round((float) ($p['usd'] ?? 0.0) + $usd, 8);
                $added = true;
                return ['stats' => array_replace($d->stats, ['planning_ai' => $p])];
            });
            if ($debit !== null) { $this->debits->send($ds, $debit); }
            if ($added) { $this->book($ds, 'ai_' . $actionId, $usd); }
        } catch (\Throwable $e) {
            error_log('SJ planning ' . $step . ' of ' . $datasetId . ' (' . $usd . ' USD) was not recorded: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /** The request's check AI held for the first planning step (stats.planning_ai.held), taken: 0 when none. */
    private function takeHeld(string $datasetId): float
    {
        $held = 0.0;
        $this->records->patch($datasetId, static function (Dataset $d) use (&$held): array {
            $p = $d->stats['planning_ai'] ?? null;
            if (!is_array($p) || !((float) ($p['held'] ?? 0.0) > 0.0)) { return []; }
            $held = (float) $p['held'];
            unset($p['held']);
            return ['stats' => array_replace($d->stats, ['planning_ai' => $p])];
        });
        return $held;
    }

    /**
     * A search an API key made: the step booked on that key's monthly budget at its cost, at once, as an AI action's is (an
     * entry of its own). The planning was spent, so it is booked whole: reserved at what the key leaves when it costs more,
     * then booked at its cost, and the key's month is capped (KeyLedger::book: the actual booked, an alert written), so the
     * key approves nothing more that month. A key revoked or expired is booked nothing (a person acting on the site is never
     * refused for it).
     */
    private function book(Dataset $ds, string $entry, float $usd): void
    {
        $keys = $this->money?->budgets();
        if ($keys === null || !Edition::isHosted()) { return; }
        try {
            $left = $keys->budgetLeft($ds);
            if ($left === null || $keys->refusal($ds) !== null) { return; }
            $rate = $this->money->rate($ds);
            if ($rate === null) {
                error_log('SJ key ledger: planning ' . $entry . ' of ' . $ds->id . ' (' . $usd . ' USD) was not booked on its key: no rate to book it at');
                return;
            }
            $credits = $rate->credits($usd);
            if ($keys->reservedFor($ds, $entry) === 0 && ($why = $keys->reserve($ds, $entry, max(0, min($credits, $left)))) !== null) {
                error_log('SJ key ledger ALERT: planning ' . $entry . ' of ' . $ds->id . ' used ' . $credits . ' credits its key could not book (' . $why . ')');
                return;
            }
            $keys->settle($ds, $entry, $credits, '');
        } catch (\Throwable $e) {
            error_log('SJ key ledger: planning ' . $entry . ' of ' . $ds->id . ' was not booked: ' . $e::class . ': ' . $e->getMessage());
        }
    }
}
