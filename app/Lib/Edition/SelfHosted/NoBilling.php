<?php
namespace App\Lib\Edition\SelfHosted;

use App\Lib\Account\{ActionDebits, ActionFunds, Balance};
use App\Lib\Edition\BillingLedger;
use App\Lib\Engine\DataApi\{ApiDescription, DataApiPrice};
use App\Lib\Harvester\Domain\{Dataset, Run};
use App\Lib\Harvester\Money\{CreditRates, PassBudgets};
use App\Lib\Harvester\Service\RunService;
use App\Lib\Harvester\Service\Spend\HeldDebits;

/**
 * Self-hosted: nobody is billed. Each provider bills the person's own key; the engine's own limits (credits, time,
 * passes) still hold. Nothing is debited, nothing refused, no balance read.
 */
final class NoBilling implements BillingLedger
{
    /** The cap of one pass's AI when nothing else names one (the hosted default, kept for the value types that read it). */
    public const AI_PASS_CAP_USD = 43.75;

    /** What a page says when a balance could not be read (both editions use the same words). */
    public const BALANCE_UNREAD = "We couldn't read your balance just now. Try again in a moment.";

    public function passSettle(Dataset $ds, Run $pass, float $planningUsd = 0.0): bool { return false; }
    public function passRefusal(Dataset $ds, RunService $svc): ?string { return null; }
    public function passRefusalFor(Dataset $ds, RunService $svc, int $credits): ?string { return null; }
    public function passRetryDue(bool $now): void {}
    public function searchDeleted(string $datasetId, array $runIds): void {}
    public function withinPassEnd(\Closure $work): mixed { return $work(); }
    public function settleRemainder(Dataset $ds, Run $pass): ?array { return null; }
    public function actionFunds(Dataset $ds, bool $underLock = false): ?ActionFunds { return null; }

    public function actionQuote(string $accountId, float $usd): int
    {
        throw new \LogicException('no AI is charged in credits self-hosted');
    }

    public function actionDebits(): ?ActionDebits { return null; }
    public function planningDebits(): ?ActionDebits { return null; }

    /** The same id the hosted edition gives (letters, digits and _ only): nothing is ever held under it self-hosted. */
    public function actionDebitId(string $datasetId, string $actionId): string
    {
        $clean = static fn(string $s): string => (string) preg_replace('/[^A-Za-z0-9_]/', '', $s);
        return substr('sj_ai_' . $clean($datasetId) . '_' . $clean($actionId), 0, 100);
    }

    public function heldDebits(): ?HeldDebits { return null; }
    public function creditRates(): ?CreditRates { return null; }
    public function passBudgets(): ?PassBudgets { return null; }
    public function balance(string $accountId): ?Balance { return null; }
    public function lastKnownBalance(string $accountId): ?Balance { return null; }
    public function aiCreditsForCurrentAccount(float $usd): ?int { return null; }
    public function aiPassCapFallbackUsd(): float { return self::AI_PASS_CAP_USD; }
    public function balanceUnreadMessage(): string { return self::BALANCE_UNREAD; }
    public function apiKeyMonths(string $workspaceId): array { return []; }
    /** The provider's own cost, whatever the rate (none self-hosted): a free API nothing, a paid one its own price, billed to the person's key. */
    public function dataApiPrice(ApiDescription $api, ?\App\Lib\Harvester\Money\CreditRate $rate = null): DataApiPrice { return DataApiPrice::own($api); }
}
