<?php
namespace App\Lib\Harvester\Money;

/**
 * The process's spend guard (SpendGuard), if any, and the phase its steps are booked to: the
 * search's pass sets it for the time the pass runs, planning for the time it plans. The two places
 * money is spent call it around each step: the Ujeebu provider before a request is sent, the AI
 * client before a call is made. With no guard set (every search without an allowance) before()
 * answers null and nothing else happens.
 */
final class ActiveSpendGuard
{
    private static ?SpendGuard $guard = null;
    private static string $phase = '';
    private static bool $refused = false;
    /** @var array<string,int> why steps were refused since the guard was set: reason => how many */
    private static array $reasons = [];

    /** A step that does not fit what the allowance leaves: the only refusal that means the allowance is spent. */
    public const ALLOWANCE = 'allowance';
    /** The phase's recorded spend reached its soft reserve (a paid run's planning). */
    public const RESERVE = 'reserve';
    /** No rate to convert AI dollars at: no AI call can be priced. */
    public const NO_RATE = 'no_rate';
    /** A request whose worst cannot be named (an endpoint the catalog does not price): only that request is refused. */
    public const UNPRICED = 'unpriced';
    /** Once the phase's recorded spend reaches this, no further step of it is made (a paid run's planning reserve); null: none. */
    private static ?int $soft = null;
    /** @var array<string,int> ticket => what it reserved, for a step whose outcome is unknown */
    private static array $reserved = [];

    /**
     * Sets (or with null clears) the process's guard; the refusal flag starts over. $softCredits: once what the
     * phase recorded reaches it, its next step is refused (the step that crossed it is never undone; the guard's
     * allowance is the hard bound).
     */
    public static function set(?SpendGuard $guard, string $phase = '', ?int $softCredits = null): void
    {
        self::$guard = $guard;
        self::$phase = $guard !== null ? $phase : '';
        self::$soft = $guard !== null ? $softCredits : null;
        self::$refused = false;
        self::$reasons = [];
        self::$reserved = [];
    }

    /** The soft limit of the phase, if any. */
    public static function soft(): ?int { return self::$soft; }

    public static function get(): ?SpendGuard { return self::$guard; }

    public static function phase(): string { return self::$phase; }

    /**
     * Reserves a step's worst before it is made: its ticket, or null with no guard set. $via 'go': its call goes
     * through the Go transport (SpendGuard::reserve).
     * @throws SpendRefused when it does not fit (refused() is then true until the next set)
     */
    public static function before(string $kind, int $worstCredits, ?string $via = null): ?string
    {
        if (self::$guard === null) { return null; }
        if (self::$soft !== null && self::$guard->spentIn(self::$phase) >= self::$soft) {
            throw self::refuse("the {$kind} step comes after " . self::$phase . ' reached its reserve of ' . self::$soft . ' credits', self::RESERVE);
        }
        $ticket = self::$guard->reserve($kind, $worstCredits, self::$phase, $via);
        if ($ticket === null) {
            throw self::refuse("a {$kind} step's worst cost ({$worstCredits} credits) does not fit what the allowance leaves", self::ALLOWANCE);
        }
        self::$reserved[$ticket] = max(0, $worstCredits);
        return $ticket;
    }

    /**
     * The step cost $actualCredits as billed (no-op without a ticket); an AI step also its own dollars. A call that went
     * through the Go transport has what was booked told to its ledger (Http\Go\GoLedgerLink), after the guard has it.
     */
    public static function after(?string $ticket, int $actualCredits, ?float $aiUsd = null): void
    {
        if ($ticket === null || self::$guard === null) { return; }
        unset(self::$reserved[$ticket]);
        self::$guard->settle($ticket, $actualCredits, $aiUsd);
        \App\Lib\Harvester\Http\Go\GoLedgerLink::settled($ticket, max(0, $actualCredits));
    }

    /** The step's outcome is unknown (its transport failed): it counts at its full reservation, as the guard file holds it. */
    public static function afterUnknown(?string $ticket): void
    {
        if ($ticket === null || self::$guard === null) { return; }
        $reserved = self::$reserved[$ticket] ?? null;
        unset(self::$reserved[$ticket]);
        self::$guard->settleAtReservation($ticket);
        if ($reserved !== null) { \App\Lib\Harvester\Http\Go\GoLedgerLink::settled($ticket, $reserved); }
    }

    /** The step was never made: its reservation is given back. */
    public static function release(?string $ticket): void
    {
        if ($ticket === null || self::$guard === null) { return; }
        unset(self::$reserved[$ticket]);
        self::$guard->release($ticket);
        \App\Lib\Harvester\Http\Go\GoLedgerLink::released($ticket);
    }

    /** A step was refused since the guard was set, for whatever reason. */
    public static function refused(): bool { return self::$refused; }

    /**
     * The pass must wind down (CampaignScheduler::creditsSpent): a step did not fit what the allowance leaves, the phase
     * reached its reserve, or AI cannot be priced at all. A request refused for having no price is not: only that request
     * fails, as a failed read does, and the pass goes on with its others.
     */
    public static function windDown(): bool
    {
        return isset(self::$reasons[self::ALLOWANCE]) || isset(self::$reasons[self::RESERVE]) || isset(self::$reasons[self::NO_RATE]);
    }

    /** A step did not fit what the allowance leaves: the search waits for more allowance after this pass. */
    public static function allowanceSpent(): bool { return isset(self::$reasons[self::ALLOWANCE]); }

    /** Why steps were refused since the guard was set (reason => how many). @return array<string,int> */
    public static function reasons(): array { return self::$reasons; }

    /** The refusal of a step for $reason (ALLOWANCE, RESERVE, NO_RATE, UNPRICED), recorded as such. */
    public static function refuse(string $why, string $reason = self::UNPRICED): SpendRefused
    {
        self::$refused = true;
        self::$reasons[$reason] = (self::$reasons[$reason] ?? 0) + 1;
        return new SpendRefused('Spend guard: ' . $why);
    }
}
