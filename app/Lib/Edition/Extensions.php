<?php
namespace App\Lib\Edition;

use App\Lib\Account\Edition;
use App\Lib\Edition\SelfHosted\{LocalAccounts, LocalKnowledge, NoApi, NoBilling, NoOperations, NoPages, NoPolicyHooks, OwnKeys};

/**
 * The extension points, as the core reads them. Each answers with the overlay's implementation while the edition is
 * hosted (Account\Edition::isHosted(): the edition says hosted and the tree has an overlay), and with the self-hosted
 * default otherwise. The core calls these and never an overlay class, so it runs whole without one.
 *
 *   accounts()   accounts and sign-in            LocalAccounts: one local person, no sign-in
 *   billing()    billing and the credit ledger   NoBilling: each provider bills the person's own key
 *   knowledge()  host knowledge and shared feeds LocalKnowledge: one store for the install, no shared feed
 *   keys()       provider keys and routing       OwnKeys: the keys and providers the install was given
 *   pages()      extra routes, pages, views      NoPages: none
 *   api()        the API surface (/v2, /mcp)     NoApi: none
 *   policy()     usage-policy hooks              NoPolicyHooks: the core's content check alone
 *   operations() readiness, startup and health   NoOperations: the core's checks alone
 *   jobs()       scheduled jobs                  none
 *
 * Tests swap a point for a fake (swap) and restore it with null.
 */
final class Extensions
{
    /** @var array<string, object> */
    private static array $defaults = [];
    /** @var array<string, object> */
    private static array $swapped = [];

    public static function accounts(): AccountsProvider { return self::point('accounts', AccountsProvider::class, static fn() => new LocalAccounts()); }
    public static function billing(): BillingLedger { return self::point('billing', BillingLedger::class, static fn() => new NoBilling()); }
    public static function knowledge(): KnowledgeBackend { return self::point('knowledge', KnowledgeBackend::class, static fn() => new LocalKnowledge()); }
    public static function keys(): KeyResolver { return self::point('keys', KeyResolver::class, static fn() => new OwnKeys()); }
    public static function pages(): Pages { return self::point('pages', Pages::class, static fn() => new NoPages()); }
    public static function api(): ApiSurface { return self::point('api', ApiSurface::class, static fn() => new NoApi()); }
    public static function policy(): PolicyHooks { return self::point('policy', PolicyHooks::class, static fn() => new NoPolicyHooks()); }
    public static function operations(): Operations { return self::point('operations', Operations::class, static fn() => new NoOperations()); }

    /** The overlay's scheduled jobs while hosted; none otherwise. @return list<ScheduledJob> */
    public static function jobs(): array
    {
        if (isset(self::$swapped['jobs'])) { return (array) self::$swapped['jobs']->jobs; }
        return Edition::isHosted() ? OverlayLoader::registry()->jobs() : [];
    }

    /**
     * The overlay's implementation of $point whatever this process's edition, for a caller that is given the edition (the
     * startup check of an environment that names it, the health check of a hosted storage); null when the tree has no
     * overlay. A swapped point answers as swapped.
     */
    public static function ofOverlay(string $point): ?object
    {
        if (isset(self::$swapped[$point])) { return self::$swapped[$point]; }
        return OverlayLoader::present() ? OverlayLoader::registry()->get($point) : null;
    }

    /**
     * Tests: $point answers with $impl from now on, in either edition; null restores it. For 'jobs', $impl is an object
     * whose `jobs` property lists them.
     */
    public static function swap(string $point, ?object $impl): void
    {
        if (!in_array($point, [...Registry::POINTS, 'jobs'], true)) { throw new \InvalidArgumentException('no extension point is called ' . $point); }
        if ($impl === null) { unset(self::$swapped[$point]); return; }
        self::$swapped[$point] = $impl;
    }

    /**
     * @template T of object
     * @param class-string<T> $type @param \Closure(): T $default @return T
     */
    private static function point(string $name, string $type, \Closure $default): object
    {
        $impl = self::$swapped[$name] ?? (Edition::isHosted() ? OverlayLoader::registry()->get($name) : null) ?? (self::$defaults[$name] ??= $default());
        if (!$impl instanceof $type) { throw new \LogicException('the ' . $name . ' extension point is no ' . $type . ': ' . $impl::class); }
        return $impl;
    }
}
