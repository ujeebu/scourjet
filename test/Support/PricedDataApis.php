<?php

namespace App\Test\Support;

use App\Lib\Edition\BillingLedger;
use App\Lib\Edition\SelfHosted\NoBilling;
use App\Lib\Engine\DataApi\{ApiDescription, DataApiPrice};
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Money\{CreditRate, CreditRates};

/**
 * A billing point for the core's tests that prices each data API call as a test says (an edition that bills credits for them,
 * as the hosted one does), every other answer the self-hosted one's (NoBilling), and, when given, each search's account rate as
 * a test says (creditRates: by dataset id; a search not named has none). Put in with Extensions::swap('billing', ...).
 */
final class PricedDataApis implements BillingLedger
{
    private NoBilling $b;
    /** The rates read so far, by dataset id (what a test checks the readers read once). @var array<string, int> */
    public array $rateReads = [];

    /**
     * @param \Closure(ApiDescription, ?CreditRate): ?DataApiPrice $price
     * @param ?array<string, CreditRate> $rates dataset id => its account's rate (null: no rates, as self-hosted)
     */
    public function __construct(private readonly \Closure $price, private readonly ?array $rates = null)
    {
        $this->b = new NoBilling();
    }

    /** Every call at $credits a call. */
    public static function perCall(int $credits): self
    {
        return new self(static fn(ApiDescription $a, ?CreditRate $r = null): DataApiPrice => DataApiPrice::credits($credits));
    }

    /**
     * The hosted rule with made-up numbers: a free API's call $free credits on every plan; a paid one (USD) its dollars times
     * $premium at the account's price per credit, a call's rounded up (null: no rate, not offered). $rates by dataset id.
     *
     * @param array<string, CreditRate> $rates
     */
    public static function atPlanPrices(int $free, float $premium, array $rates): self
    {
        return new self(static function (ApiDescription $a, ?CreditRate $r = null) use ($free, $premium): ?DataApiPrice {
            $paid = $a->paid();
            if ($paid === null) { return DataApiPrice::credits($free); }
            if ($r === null) { return null; }
            $credits = $paid['price'] * $premium / $r->pricePerCreditUsd;
            return $paid['per'] === 'record' ? DataApiPrice::credits(0, round($credits, 6)) : DataApiPrice::credits(max(1, (int) ceil(round($credits, 6))));
        }, $rates);
    }

    public function dataApiPrice(ApiDescription $api, ?CreditRate $rate = null): ?DataApiPrice { return ($this->price)($api, $rate); }

    public function creditRates(): ?CreditRates
    {
        if ($this->rates === null) { return $this->b->creditRates(); }
        $self = $this;
        return new class ($this->rates, $self) implements CreditRates {
            /** @param array<string, CreditRate> $rates */
            public function __construct(private readonly array $rates, private readonly PricedDataApis $by) {}
            public function forDataset(Dataset $ds): ?CreditRate
            {
                $this->by->rateReads[$ds->id] = ($this->by->rateReads[$ds->id] ?? 0) + 1;
                return $this->rates[$ds->id] ?? null;
            }
        };
    }

    public function passSettle(\App\Lib\Harvester\Domain\Dataset $ds, \App\Lib\Harvester\Domain\Run $pass, float $planningUsd = 0.0): bool { return $this->b->passSettle($ds, $pass, $planningUsd); }
    public function passRefusal(\App\Lib\Harvester\Domain\Dataset $ds, \App\Lib\Harvester\Service\RunService $svc): ?string { return $this->b->passRefusal($ds, $svc); }
    public function passRefusalFor(\App\Lib\Harvester\Domain\Dataset $ds, \App\Lib\Harvester\Service\RunService $svc, int $credits): ?string { return $this->b->passRefusalFor($ds, $svc, $credits); }
    public function passRetryDue(bool $now): void { $this->b->passRetryDue($now); }
    public function searchDeleted(string $datasetId, array $runIds): void { $this->b->searchDeleted($datasetId, $runIds); }
    public function withinPassEnd(\Closure $work): mixed { return $this->b->withinPassEnd($work); }
    public function settleRemainder(\App\Lib\Harvester\Domain\Dataset $ds, \App\Lib\Harvester\Domain\Run $pass): ?array { return $this->b->settleRemainder($ds, $pass); }
    public function actionFunds(\App\Lib\Harvester\Domain\Dataset $ds, bool $underLock = false): ?\App\Lib\Account\ActionFunds { return $this->b->actionFunds($ds, $underLock); }
    public function actionQuote(string $accountId, float $usd): int { return $this->b->actionQuote($accountId, $usd); }
    public function actionDebits(): ?\App\Lib\Account\ActionDebits { return $this->b->actionDebits(); }
    public function planningDebits(): ?\App\Lib\Account\ActionDebits { return $this->b->planningDebits(); }
    public function actionDebitId(string $datasetId, string $actionId): string { return $this->b->actionDebitId($datasetId, $actionId); }
    public function heldDebits(): ?\App\Lib\Harvester\Service\Spend\HeldDebits { return $this->b->heldDebits(); }
    public function passBudgets(): ?\App\Lib\Harvester\Money\PassBudgets { return $this->b->passBudgets(); }
    public function balance(string $accountId): ?\App\Lib\Account\Balance { return $this->b->balance($accountId); }
    public function lastKnownBalance(string $accountId): ?\App\Lib\Account\Balance { return $this->b->lastKnownBalance($accountId); }
    public function aiCreditsForCurrentAccount(float $usd): ?int { return $this->b->aiCreditsForCurrentAccount($usd); }
    public function aiPassCapFallbackUsd(): float { return $this->b->aiPassCapFallbackUsd(); }
    public function balanceUnreadMessage(): string { return $this->b->balanceUnreadMessage(); }
    public function apiKeyMonths(string $workspaceId): array { return $this->b->apiKeyMonths($workspaceId); }
}
