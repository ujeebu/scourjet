<?php
namespace App\Lib\Edition;

use App\Lib\Account\{ActionDebits, ActionFunds, Balance};
use App\Lib\Harvester\Domain\{Dataset, Run};
use App\Lib\Harvester\Money\{CreditRates, PassBudgets};
use App\Lib\Harvester\Service\RunService;
use App\Lib\Harvester\Service\Spend\HeldDebits;

/**
 * Billing and the credit ledger: what a pass, a person's action and a planning step are charged, and what the account
 * can pay. Self-hosted (NoBilling) nobody is billed: each provider bills the person's own key, the engine's own limits
 * (credits, time, passes) still hold, and every answer here is "nothing to charge, nothing refused". The hosted overlay
 * charges one Ujeebu balance in credits, AI included.
 */
interface BillingLedger
{
    /** A pass's AI (and the planning charged with it) debited from its account once, by the pass id: true when the debit was confirmed now. */
    public function passSettle(Dataset $ds, Run $pass, float $planningUsd = 0.0): bool;

    /**
     * Why the account cannot start the next pass of $ds (out_of_credits, key_cap, account_blocked, not_verified, unavailable);
     * null when it can. $readNow: on a balance read now (a pass end's decision, right after the pass's own debit).
     */
    public function passRefusal(Dataset $ds, RunService $svc, bool $readNow = false): ?string;

    /**
     * Why the account cannot fund $credits for $ds; null when it can. $maxAge: how old a balance the check may stand on, in
     * seconds (0: read now, an approved allowance's money gate; null: the check at a pass's start's).
     */
    public function passRefusalFor(Dataset $ds, RunService $svc, int $credits, ?int $maxAge = null): ?string;

    /** The debits earlier passes left unconfirmed, sent now ($now: at once, else on their schedule). */
    public function passRetryDue(bool $now): void;

    /**
     * $work run within the pass end's billing wait (every billing call it makes waits at most that long in all); as it
     * is when there is no billing to wait on. @template T @param \Closure(): T $work @return T
     */
    public function withinPassEnd(\Closure $work): mixed;

    /** What a pass's AI and planning come to beyond what its debits hold, debited under a new id: [that id, the dollars], or null. @return array{0: string, 1: float}|null */
    public function settleRemainder(Dataset $ds, Run $pass): ?array;

    /**
     * What the account can fund of a person's action on $ds now ($underLock: the caller holds the search's lock, so no
     * billing call is made); null when nothing is billed.
     * @throws \App\Lib\Harvester\Service\AiActionRefused when the account cannot fund an AI call now
     */
    public function actionFunds(Dataset $ds, bool $underLock = false): ?ActionFunds;

    /** $usd of AI as $accountId's credits, quoted within a person's request's billing wait. @throws \Throwable when it cannot be had in time */
    public function actionQuote(string $accountId, float $usd): int;

    /** The debits of a person's actions outside a pass (steering, review, feedback, marks); null when nothing is billed. */
    public function actionDebits(): ?ActionDebits;

    /** The debits of a search's planning steps; null when nothing is billed. */
    public function planningDebits(): ?ActionDebits;

    /** The id an action's debit is kept and sent under. */
    public function actionDebitId(string $datasetId, string $actionId): string;

    /** The actions' debits held until the billing side confirms them (what a page counts as pending); null when none are ever held. */
    public function heldDebits(): ?HeldDebits;

    /** Where a search's rate of AI dollars to credits comes from; null when AI is not charged in credits. */
    public function creditRates(): ?CreditRates;

    /** The budgets a pass is reserved on beside the search's own (an API key's); null when there are none. */
    public function passBudgets(): ?PassBudgets;

    /** $accountId's balance (kept a few seconds); null when nothing is billed. @throws \Throwable when it cannot be read */
    public function balance(string $accountId): ?Balance;

    /**
     * $accountId's balance as a page shows it: the shared one (no billing call while it is fresh), else the last one read;
     * null when none. Every AI figure a page draws is worked out from it (Account\AiCredits::fromBalance), never quoted one by one.
     */
    public function lastKnownBalance(string $accountId): ?Balance;

    /** The AI cap of one pass when the account's balance names none. */
    public function aiPassCapFallbackUsd(): float;

    /** What a person reads when their balance could not be read just now. */
    public function balanceUnreadMessage(): string;

    /**
     * The workspace's API keys that can spend, one line per budget, with what their searches used this UTC month and the
     * monthly budget. [] when there is no API. @return list<array{name: string, used: int, monthly: int}>
     */
    public function apiKeyMonths(string $workspaceId): array;

    /**
     * What a call of the data API $api costs a search whose account's credit is at $rate (Engine\DataApi\DataApiPrice; a search's
     * readers ask through Engine\DataApi\DataApiPrices, which reads the rate once and only when a price needs it): self-hosted,
     * the provider's own cost whatever $rate (a free API nothing; a paid one its own price, on the person's key); hosted, credits
     * with the edition's premium, a paid API's cost at the account's own price per credit. Null when it cannot be priced at
     * $rate (hosted: a paid API and no rate known, or a unit it does not price): such an API is not offered to that search.
     */
    public function dataApiPrice(\App\Lib\Engine\DataApi\ApiDescription $api, ?\App\Lib\Harvester\Money\CreditRate $rate = null): ?\App\Lib\Engine\DataApi\DataApiPrice;

    /**
     * A search is being deleted (RunCoordinator::deleteDataset, after its stop): what billing keeps of it keeps every figure it
     * needs and loses the search's name. $runIds its runs. Never fails the delete. @param list<string> $runIds
     */
    public function searchDeleted(string $datasetId, array $runIds): void;
}
