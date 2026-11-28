<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Account\{ActionDebits, ActionFunds};
use App\Lib\Clock;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Llm\{ActiveCallGate, SpendProbe};
use App\Lib\Harvester\Money\{ActiveSpendGuard, PassBudgets, SearchMoney, SpendGuard};

/**
 * The AI of an action a person takes outside a pass: a steering note, the review of the latest pass, the
 * feedback draft and its apply, the reading of their keep and cut marks (at the next pass's start), the reading
 * of a change to the plan after the first pass (ChangeReader), and the answer to a question (QuestionAnswers). run() wraps
 * the action's AI calls:
 *
 * 1. Refused before any AI is asked (AiActionRefused: nothing is called, saved or billed) when the
 *    workspace's or the search's monthly LLM budget is reached (LlmBudget), when the account cannot fund it
 *    (hosted: Account\HostedActionBilling::funds), or when the API key that made the search cannot. Each
 *    call is checked again just before it is sent, at its worst cost (Llm\ActiveCallGate).
 * 2. Metered from the API's own usage, priced by the one price table (Llm\SpendProbe: Llm\ModelPrices),
 *    whether the action then succeeded or failed: a call the model answered was billed.
 * 3. Recorded as one LLM cost line of the search, its own op per kind (BudgetLedger::ACTION_OP), so the
 *    monthly LLM budgets and the search's "ask before more AI" limit count it (SearchLoop) and Usage shows
 *    it as a line of its own, with what it was for and when. It never moves a pass's estimate.
 * 4. Hosted: debited once under its own id at its true cost (its ActionDebits: the debit written before its cost
 *    line, sent after it, taken back unsent when the line could not be written: the bill never holds what no spend
 *    shows, and the action is then not charged). On a search an
 *    API key made, booked on that key's budget too, as an entry of its own (reserved at each call's worst,
 *    settled at its exact cost); on a search with an allowance, counted by its spend guard, in a phase no
 *    pass's record holds (GUARD_PHASE): its AI is never in a pass's amount.
 *
 * Self-hosted: steps 1 (the LLM budgets), 2 and 3 only.
 */
final class AiActions
{
    /** Each kind of action, as Usage and the bill say what it was for. */
    public const KINDS = [
        'steer'   => 'steering note',
        'review'  => 'review of the latest pass',
        'propose' => 'feedback draft',
        'apply'   => 'feedback applied',
        'marks'   => 'reading your keep and cut marks',
        'notes'   => 'your steering note read for the searches',
        'change'  => 'your change read',
        'answer'  => 'your question answered',
    ];

    /** The actions made at a pass boundary for the person, never from a button: gated and billed like the marks' reading. */
    public const AT_PASS_START = ['marks', 'notes'];

    /**
     * Each kind of action's output room, in tokens: three times the largest answer recorded for it, rounded up to the hundred,
     * never below 1,500 (the operator's ruling of 2026-11-18; test/fixtures/ai-actions/recorded-answers.json). It makes a
     * call's worst cost a real one: a steering note asks the interpreter, whose largest recorded answer is 1,215 tokens
     * (the marks' reading, the same call); the review's is 1,739; the feedback draft, the change's reading and a question's answer
     * (Assist\AnswerPrompt) have none recorded.
     * A longer answer is cut, fails, and is not charged.
     */
    public const MAX_TOKENS = ['steer' => 3700, 'apply' => 3700, 'marks' => 3700, 'review' => 5300, 'propose' => 1500, 'change' => 1500, 'answer' => 1500];

    /** The actions whose answer is the whole steering profile, rewritten (the interpreter's): it grows with the profile. */
    public const PROFILE_KINDS = ['steer', 'apply', 'marks'];

    /**
     * The US dollars of AI the person's actions on $ds were charged in its search session $searchId: the running total
     * settle() keeps on the dataset (stats.action_ai), so the search's limits never read the cost lines; 0 for another
     * session or none.
     */
    public static function sessionUsd(Dataset $ds, string $searchId): float
    {
        $a = $ds->stats['action_ai'] ?? null;
        return is_array($a) && ($a['search'] ?? null) === $searchId ? (float) ($a['usd'] ?? 0.0) : 0.0;
    }

    /**
     * The output room of an action of $kind. The interpreter answers with the whole profile, so as the search's profile ($prior)
     * grows its room grows with it: the larger of the base cap and 1.5 times the prior profile in tokens (counted over, at 3
     * characters a token) plus 1,500 (the operator's ruling of 2026-11-18), never above the client's own room. The call gate
     * prices the call at this same room.
     */
    public static function maxTokens(string $kind, ?\App\Lib\Harvester\Steering\SteeringProfile $prior = null): int
    {
        $base = self::MAX_TOKENS[$kind] ?? 1500;
        if ($prior === null || !in_array($kind, self::PROFILE_KINDS, true)) { return $base; }
        $tokens = (int) ceil(strlen((string) json_encode($prior->toArray(), JSON_UNESCAPED_UNICODE)) / 3);
        return min(\App\Lib\Harvester\Llm\TaphraLlm::EXTRACT_MAX_TOKENS, max($base, (int) ceil(1.5 * $tokens) + 1500));
    }

    public function __construct(
        private readonly DatasetRecords $records,
        private readonly BudgetLedger $ledger,
        /** Its debits (hosted: HostedActionBilling; self-hosted it records none). */
        private readonly ActionDebits $debits,
        private readonly ?LlmBudget $budget = null,
        /** The searches' spend guards and the budgets beside their own (an API key's: SearchMoney::budgets()); null: none. */
        private readonly ?SearchMoney $money = null,
        /** Where the one-at-a-time guards of a search's actions are kept (the search locks' directory); null: none. */
        private readonly ?string $lockDir = null,
    ) {}

    /** The actions a person starts from a button, one at a time per search: a second while one runs is refused (busy). */
    public const ONE_AT_A_TIME = ['steer' => 'steer_running', 'review' => 'review_running'];

    /**
     * The phase of a search's spend guard an action's AI is booked to: the search's allowance counts it, and no pass's record
     * holds it (a stopped, paused, orphaned or reaped pass is billed and booked on its key from its own phase's record), so
     * the AI billed as its own action is never in a pass's amount. The marks read at a pass's start are booked to it too.
     */
    public const GUARD_PHASE = 'actions';

    /**
     * Runs $call, the action's AI, as described above. $actionId names the action (its debit, its cost line):
     * a fresh one when null. The call's own exceptions pass through, after what it spent is recorded.
     *
     * @template T
     * @param \Closure(): T $call
     * @return T
     * @throws AiActionRefused
     */
    public function run(string $datasetId, string $kind, \Closure $call, ?string $actionId = null, string $runId = '', bool $defer = false): mixed
    {
        if (!isset(self::KINDS[$kind])) { throw new \InvalidArgumentException("Unknown AI action: {$kind}"); }
        $busy = $this->hold($datasetId, $kind);
        try {
            return $this->runHeld($datasetId, $kind, $call, $actionId, $runId, $defer);
        } finally {
            if ($busy !== null) { flock($busy, LOCK_UN); fclose($busy); }
        }
    }

    /**
     * The guard that keeps one $kind action at a time on $datasetId (ONE_AT_A_TIME), held by the server: its open handle, or
     * null for an action not guarded. @throws AiActionRefused (steer_running, review_running) while another one runs
     * @return resource|null
     */
    private function hold(string $datasetId, string $kind)
    {
        if ($this->lockDir === null || !isset(self::ONE_AT_A_TIME[$kind])) { return null; }
        if (!is_dir($this->lockDir)) { @mkdir($this->lockDir, 0777, true); }
        // Close-on-exec ('e'): a process this one starts (a pass's worker) never inherits the guard and holds it after this ends.
        $h = @fopen($this->lockDir . '/ai-' . $kind . '-' . preg_replace('/[^A-Za-z0-9_-]/', '', $datasetId) . '.lock', 'ce');
        if ($h === false) { return null; }   // no guard can be taken: the action goes on, as before
        if (!flock($h, LOCK_EX | LOCK_NB)) {
            fclose($h);
            throw new AiActionRefused(self::ONE_AT_A_TIME[$kind]);
        }
        return $h;
    }

    /**
     * The actions read with their charge held back ($defer: a steering note read before "Stop and start over with it"), by
     * search and kind: booked as not charged until charge() (the start over went through), so one whose change then fails
     * is ScourJet's own cost, as an answer that cannot be used is.
     * @var array<string, array{0: string, 1: float, 2: string, 3: ?ActionFunds, 4: ?PassBudgets, 5: string}>
     */
    private array $deferred = [];

    /**
     * The action of $kind on $datasetId read with its charge held back (run(..., defer: true)), charged now: its cost line
     * becomes a charged one (the same line), it is debited, booked on its key and on its search's allowance, and counted in
     * its session's AI. Nothing when there is none.
     */
    public function charge(string $datasetId, string $kind): void
    {
        $d = $this->deferred[$datasetId . ':' . $kind] ?? null;
        unset($this->deferred[$datasetId . ':' . $kind]);
        if ($d === null) { return; }
        [$actionId, $usd, $runId, $funds, $keys, $entry] = $d;
        $ds = $this->records->get($datasetId);
        $guard = $this->sessionGuard($datasetId);
        $rate = $guard?->rate();
        if ($guard !== null && $rate !== null && ($t = $guard->reserve('ai', $rate->credits($usd), self::GUARD_PHASE)) !== null) {
            $guard->settle($t, $rate->credits($usd), $usd);
        }
        $this->settle($ds, $kind, $actionId, $usd, $runId, $funds, $keys, $entry, false);
    }

    /** run() once its one-at-a-time guard is held. */
    private function runHeld(string $datasetId, string $kind, \Closure $call, ?string $actionId, string $runId, bool $defer = false): mixed
    {
        $actionId = (string) preg_replace('/[^A-Za-z0-9_]/', '', $actionId ?? bin2hex(random_bytes(8)));
        $ds = $this->records->get($datasetId);
        $checked = $this->checked !== null && $this->checked[0] === $datasetId && Clock::now() - $this->checked[1] <= self::CHECK_REUSE ? $this->checked : null;
        $this->checked = null;
        [$funds, $keys] = $checked !== null ? [$checked[2], $checked[3]] : $this->gates($ds, in_array($kind, self::AT_PASS_START, true));
        $entry = 'ai_' . $actionId;
        // A search with an allowance (one an API key made): its spend guard counts the action's AI, booked to the actions' phase.
        // The marks at a pass's start run under that pass's guard, already set to it (RunCoordinator::startRun).
        $own = ActiveSpendGuard::get() === null ? $this->sessionGuard($datasetId) : null;
        $guard = ActiveSpendGuard::get() ?? $own;

        $probe = SpendProbe::start();
        // Each call, before it is sent: what the action spent so far and this call at its worst (Llm\ActiveCallGate).
        $gate = $funds === null && $guard === null ? null : static function (float $worstUsd) use ($ds, $funds, $keys, $probe, $entry, $guard): void {
            if ($funds !== null) { self::assertCovers($ds, $funds, $keys, $probe->usd() + $worstUsd, $entry); }
            if ($guard !== null) { self::assertAllowance($guard, $worstUsd); }
        };
        $previous = ActiveCallGate::swap($gate);
        // Its calls' guard tickets wait for the outcome: counted on the allowance when the action is charged, released when not.
        $tickets = new \ArrayObject();
        $previousTickets = ActiveCallGate::swapTickets(static function (string $t, ?int $credits, float $usd) use ($tickets): void { $tickets[] = [$t, $credits, $usd]; });
        if ($own !== null) { ActiveSpendGuard::set($own, self::GUARD_PHASE); }
        $failed = true;   // until the call returns: an answer that cannot be used (unreadable, cut, an error after tokens) is not charged
        try {
            $out = $call();
            // A call the guard refused all the same (another step took the allowance meanwhile) answered nothing: never used.
            if ($guard !== null && ActiveSpendGuard::refused()) { throw new AiActionRefused('allowance_spent'); }
            $failed = false;
            return $out;
        } finally {
            // Not charged (its answer unusable) or not yet (its charge held back): booked as not charged, for now or for good.
            $uncharged = $failed || $defer;
            ActiveCallGate::swapTickets($previousTickets);
            foreach ($tickets as [$t, $credits, $usd]) {
                if ($uncharged) { ActiveSpendGuard::release($t); }   // not charged: it counts on nothing, the allowance and "spent" alike
                elseif ($credits !== null) { ActiveSpendGuard::after($t, $credits, $usd); }
                else { ActiveSpendGuard::afterUnknown($t); }
            }
            if ($own !== null) { ActiveSpendGuard::set(null); }
            ActiveCallGate::swap($previous);
            $usd = $probe->stop();
            $this->settle($ds, $kind, $actionId, $usd, $runId, $funds, $keys, $entry, $uncharged);
            // Self-hosted nothing is charged: the action is recorded as the person's own AI spend already, nothing waits.
            if ($defer && !$failed && $usd > 0.0 && $funds !== null) { $this->deferred[$datasetId . ':' . $kind] = [$actionId, round($usd, 8), $runId, $funds, $keys, $entry]; }
        }
    }

    /** The spend guard of $datasetId's search session when it runs under an allowance, else null. */
    private function sessionGuard(string $datasetId): ?SpendGuard
    {
        if ($this->money === null) { return null; }
        $state = $this->records->searchState($datasetId);
        return $state !== null && SearchMoney::hasAllowance($state) ? $this->money->guardFor($datasetId, $state) : null;
    }

    /** A call at its worst fits what the search's allowance leaves (its guard would refuse it, answering nothing). @throws AiActionRefused */
    private static function assertAllowance(SpendGuard $guard, float $worstUsd): void
    {
        $rate = $guard->rate() ?? throw new AiActionRefused('unavailable');
        if ($guard->left() < $rate->credits($worstUsd)) { throw new AiActionRefused('allowance_spent'); }
    }

    /** How long what check() read stands for the run() that follows it on the same search, in seconds. */
    private const CHECK_REUSE = 30;

    /** @var array{0: string, 1: int, 2: ?ActionFunds, 3: ?PassBudgets}|null what check() read: the search, when, its funds and key */
    private ?array $checked = null;

    /**
     * The gates of an action on $datasetId before the change it belongs to is made (a steering note asked before its "Apply
     * this change" card), by the same rule as the call gate: the budgets, the account, and, given its call ($model, its
     * prompt and output schema as text, its output room), that call at its worst. What they read stands for the run() that
     * follows within CHECK_REUSE seconds. @throws AiActionRefused
     */
    public function check(string $datasetId, string $model = '', string $promptText = '', int $outputRoom = 0, string $kind = ''): void
    {
        $this->checked = null;
        $ds = $this->records->get($datasetId);
        if ($kind !== '' && ($h = $this->hold($datasetId, $kind)) !== null) { flock($h, LOCK_UN); fclose($h); }   // refused while one runs
        [$funds, $keys] = $this->gates($ds);
        if ($model !== '') {
            $worst = \App\Lib\Harvester\Money\WorstCost::installed()->ai($model, $promptText, $outputRoom);
            if ($funds !== null) { self::assertCovers($ds, $funds, $keys, $worst, null); }
            if (($guard = $this->sessionGuard($datasetId)) !== null) { self::assertAllowance($guard, $worst); }
        }
        $this->checked = [$datasetId, Clock::now(), $funds, $keys];
    }

    /**
     * The one rule a call meets before it is made (the call gate) and an action before its change (check()): the account's
     * funds cover the action's AI so far with the call at its worst ($usd), and the key that made the search can book it
     * (reserved under $entry; with none, its budget left must hold it). @throws AiActionRefused
     */
    private static function assertCovers(Dataset $ds, ActionFunds $funds, ?PassBudgets $keys, float $usd, ?string $entry): void
    {
        try {
            $covered = $funds->covers($usd);
            $credits = $keys !== null ? $funds->credits($usd) : 0;
        } catch (\Throwable) {
            throw new AiActionRefused('unavailable');   // the price could not be read
        }
        if (!$covered) { throw $funds->refusal($usd); }
        if ($keys === null || $credits === null) { return; }   // no price to book at (under a lock): nothing reserved
        if ($entry !== null) {
            if (($why = $keys->reserve($ds, $entry, $credits)) !== null) { throw new AiActionRefused($why); }
        } elseif (($keys->budgetLeft($ds) ?? PHP_INT_MAX) < $credits) {
            throw new AiActionRefused('key_budget_exceeded');
        }
    }

    /**
     * The gates before any AI is asked: the monthly LLM budgets, the account's funds (hosted; $underLock: the marks read at a
     * pass's start, under the search's lock, read nothing from Ujeebu), the key that made the search. The funds (null
     * self-hosted) and the key's budgets to book on (null: none). @return array{0: ?ActionFunds, 1: ?PassBudgets}
     * @throws AiActionRefused
     */
    private function gates(Dataset $ds, bool $underLock = false): array
    {
        if (($why = $this->budget?->reason($ds->id)) !== null) { throw new AiActionRefused($why); }
        $funds = \App\Lib\Edition\Extensions::billing()->actionFunds($ds, $underLock);
        // A search an API key made: its key's budget books the action's AI as an entry of its own (no pass's record holds it).
        // A key revoked or expired never blocks a person acting on the site: nothing is booked on it, nothing is refused for it
        // (the operator's ruling of 2026-11-18). Its budget and the search's allowance are the key's own money rules: they hold.
        $budgets = $this->money?->budgets();
        $keys = $funds !== null && $budgets !== null && $budgets->budgetLeft($ds) !== null && $budgets->refusal($ds) === null ? $budgets : null;
        return [$funds, $keys];
    }

    /**
     * What the action spent, recorded and billed once; a failure here is logged and never fails the action. An action whose
     * answer could not be used ($failed) is not charged, as a pass that stored no row is not (the operator's ruling of
     * 2026-11-18): hosted, its AI is ScourJet's own (BudgetLedger::ABSORBED_OP: in no debit, budget, limit or Usage line).
     * Self-hosted it is the person's own AI bill: recorded as any action's.
     */
    private function settle(Dataset $ds, string $kind, string $actionId, float $usd, string $runId, ?ActionFunds $funds, ?PassBudgets $keys, string $entry, bool $failed = false): void
    {
        $usd = round($usd, 8);
        $absorbed = $failed && $funds !== null;
        $charged = $usd > 0.0 && !$absorbed;
        // Hosted, its debit is written before its cost line (held while the action debits are), so a page or a stream frame
        // that reads the line already finds its debit: a held one is never counted for a moment and then dropped (a step
        // back of the spend). The marks are read under the search's lock: their debit is sent by the retry after the lock.
        $debit = $charged ? $this->debits->record($ds, $actionId, self::KINDS[$kind], $usd) : null;
        if ($usd > 0.0) {
            try {
                $this->ledger->recordActionSpend($ds->id, $actionId, $kind, $usd, $runId, $absorbed);
            } catch (\Throwable $e) {
                // No line, so no spend shows it: its debit is taken back unsent and it is not charged (one already sent stands).
                if ($debit !== null && $this->debits->withdraw($ds, $debit)) { [$debit, $charged] = [null, false]; }
                error_log('SJ AI action ' . $actionId . ' of ' . $ds->id . ': its cost line (' . $usd . ' USD) was not written' . ($charged ? '' : ', so it is not billed') . ': ' . $e::class);
            }
        }
        // The search session's running total of its actions' charged AI, for its "ask before more AI" limit (SearchLoop::aiSpent):
        // kept on the dataset, so the limit never reads the cost lines.
        if ($charged) {
            try {
                $this->records->patch($ds->id, static function (Dataset $d) use ($usd): array {
                    $sid = (string) ($d->search['id'] ?? '');
                    $a = (array) ($d->stats['action_ai'] ?? []);
                    $a = ($a['search'] ?? null) === $sid ? $a : ['search' => $sid, 'usd' => 0.0];
                    $a['usd'] = round((float) ($a['usd'] ?? 0.0) + $usd, 8);
                    return ['stats' => array_replace($d->stats, ['action_ai' => $a])];
                });
            } catch (\Throwable $e) {
                error_log('SJ AI action ' . $actionId . ' of ' . $ds->id . ': its session total was not kept: ' . $e::class);
            }
        }
        if ($debit !== null && !in_array($kind, self::AT_PASS_START, true)) { $this->debits->send($ds, $debit); }
        if ($keys === null || $funds === null) { return; }
        try {
            if (!$charged) {
                $keys->release($ds, $entry);   // no AI used, or not charged: nothing to book
                return;
            }
            $credits = $funds->credits($usd);
            if ($credits === null) {
                error_log('SJ key ledger: AI action ' . $actionId . ' of ' . $ds->id . ' (' . $usd . ' USD) was not booked on its key: no price to book it at under the search\'s lock');
                $keys->release($ds, $entry);
                return;
            }
            // Its reservation (each call at its worst) becomes its exact cost without ever being given back: it settles at that cost
            // and books it at once (no debit waits on it here: an action's cost is final when it is known). The entry only goes from
            // its worst to its exact cost; nothing another reservation could take is freed in between. One the billing step's sweep
            // or a later call that did not fit released meanwhile is reserved again at its cost first.
            if ($keys->reservedFor($ds, $entry) === 0 && ($why = $keys->reserve($ds, $entry, $credits)) !== null) {
                error_log('SJ key ledger ALERT: AI action ' . $actionId . ' of ' . $ds->id . ' used ' . $credits . ' credits its key could not book (' . $why . ')');
            }
            $keys->settle($ds, $entry, $credits, '');
        } catch (\Throwable $e) {
            error_log('SJ key ledger: AI action ' . $actionId . ' of ' . $ds->id . ' was not booked: ' . $e::class . ': ' . $e->getMessage());
        }
    }
}
