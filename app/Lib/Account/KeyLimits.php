<?php
namespace App\Lib\Account;

/**
 * The limits of an account's ScourJet key, as GET /accounts/{id}/balance reports them (`limits`,
 * read by Ujeebu from the key's own gateway consumer): the requests it may have in flight per
 * endpoint (serp, and `default` for every endpoint without its own number), the key's monthly
 * credit cap and what it used this month, and whether the key is stopped: capped (its monthly
 * cap is reached) or blocked (`cap`: this key only, until the month turns or the cap is raised;
 * `account`: the whole account, for quota, an unpaid invoice or a trial that ended).
 *
 * A balance without `limits` (null: the account has no key yet, or the gateway did not answer)
 * has no KeyLimits at all: that means unknown, never unlimited.
 */
final class KeyLimits
{
    /**
     * Where Ujeebu says the concurrency numbers come from (`concurrency_source`), as known today:
     * account_plan (the plan's numbers), account_plan_with_floor (the plan's numbers, some raised to a
     * floor the provider sets for the key). Informational only: a value not listed here is kept as it
     * is and never refused, and the numbers apply whatever it says.
     */
    public const SOURCES = ['account_plan', 'account_plan_with_floor'];

    public const BLOCKED_CAP = 'cap';
    public const BLOCKED_ACCOUNT = 'account';

    public function __construct(
        public readonly ?int $serp = null,
        public readonly ?int $default = null,
        public readonly string $concurrencySource = '',
        public readonly ?int $monthlyCapCredits = null,
        public readonly int $usedThisMonthCredits = 0,
        public readonly int $requestsThisMonth = 0,
        public readonly bool $capped = false,
        public readonly ?string $blocked = null,
        public readonly string $period = '',
    ) {}

    /** The balance's `limits` object; null for anything that is not one. */
    public static function fromApi(mixed $d): ?self
    {
        if (!is_array($d) || $d === []) { return null; }
        $c = is_array($d['concurrency'] ?? null) ? $d['concurrency'] : [];
        $n = static fn(mixed $v): ?int => is_numeric($v) && (int) $v > 0 ? (int) $v : null;
        $blocked = is_string($d['blocked'] ?? null) && $d['blocked'] !== '' ? strtolower($d['blocked']) : null;
        return new self($n($c['serp'] ?? null), $n($c['default'] ?? null), (string) ($d['concurrency_source'] ?? ''),
            is_numeric($d['monthly_cap_credits'] ?? null) ? (int) $d['monthly_cap_credits'] : null,
            (int) ($d['used_this_month_credits'] ?? 0), (int) ($d['requests_this_month'] ?? 0),
            (bool) ($d['capped'] ?? false), $blocked, (string) ($d['period'] ?? ''));
    }

    /** The key reached its own monthly cap: only this key is stopped, until the month turns or the cap is raised. */
    public function keyCapped(): bool
    {
        return $this->capped || $this->blocked === self::BLOCKED_CAP;
    }

    /** The whole account is blocked at Ujeebu (anything said in `blocked` that is not the key's own cap). */
    public function accountBlocked(): bool
    {
        return $this->blocked !== null && $this->blocked !== self::BLOCKED_CAP;
    }

    /**
     * The most requests of a kind this key may have in flight: searches from `serp` (else
     * `default`), page reads from `default`. Null when Ujeebu gave no number for it.
     */
    public function inFlight(string $kind): ?int
    {
        return $kind === 'search' ? ($this->serp ?? $this->default) : $this->default;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return ['serp' => $this->serp, 'default' => $this->default, 'source' => $this->concurrencySource, 'cap' => $this->monthlyCapCredits,
            'used' => $this->usedThisMonthCredits, 'requests' => $this->requestsThisMonth, 'capped' => $this->capped,
            'blocked' => $this->blocked, 'period' => $this->period];
    }

    /** @param array<string,mixed> $d */
    public static function fromArray(array $d): self
    {
        return new self(isset($d['serp']) ? (int) $d['serp'] : null, isset($d['default']) ? (int) $d['default'] : null, (string) ($d['source'] ?? ''),
            isset($d['cap']) ? (int) $d['cap'] : null, (int) ($d['used'] ?? 0), (int) ($d['requests'] ?? 0), (bool) ($d['capped'] ?? false),
            isset($d['blocked']) ? (string) $d['blocked'] : null, (string) ($d['period'] ?? ''));
    }
}
