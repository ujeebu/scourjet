<?php
namespace App\Lib\Edition;

/**
 * What an overlay registers: one implementation per extension point (each a setter here), plus its scheduled jobs. The
 * overlay's entry class fills it (Overlay::register); OverlayLoader then checks it is complete, so a hosted process
 * never runs a point on the self-hosted default by omission. Read through Extensions.
 */
final class Registry
{
    /** Every point a hosted overlay must register. */
    public const POINTS = ['accounts', 'billing', 'knowledge', 'keys', 'pages', 'api', 'policy', 'operations'];

    /** @var array<string, object> */
    private array $points = [];
    /** @var list<ScheduledJob> */
    private array $jobs = [];

    public function accounts(AccountsProvider $p): self { return $this->set('accounts', $p); }
    public function billing(BillingLedger $p): self { return $this->set('billing', $p); }
    public function knowledge(KnowledgeBackend $p): self { return $this->set('knowledge', $p); }
    public function keys(KeyResolver $p): self { return $this->set('keys', $p); }
    public function pages(Pages $p): self { return $this->set('pages', $p); }
    public function api(ApiSurface $p): self { return $this->set('api', $p); }
    public function policy(PolicyHooks $p): self { return $this->set('policy', $p); }
    public function operations(Operations $p): self { return $this->set('operations', $p); }

    /** Jobs the scheduler runs on each tick, after its own, in the order given. */
    public function job(ScheduledJob $job): self
    {
        $this->jobs[] = $job;
        return $this;
    }

    /** The implementation registered for $point, or null. */
    public function get(string $point): ?object
    {
        return $this->points[$point] ?? null;
    }

    /** @return list<ScheduledJob> */
    public function jobs(): array
    {
        return $this->jobs;
    }

    /** Throws when a point is missing. */
    public function complete(): void
    {
        $missing = array_values(array_diff(self::POINTS, array_keys($this->points)));
        if ($missing !== []) {
            throw new \LogicException('the overlay registers no ' . implode(', ', $missing) . ': each extension point needs its implementation');
        }
    }

    private function set(string $point, object $impl): self
    {
        if (isset($this->points[$point])) { throw new \LogicException('the ' . $point . ' extension point is registered twice'); }
        $this->points[$point] = $impl;
        return $this;
    }
}
