<?php
namespace App\Lib\Harvester\Http;

use App\Lib\Harvester\HarvesterConfig;

/** The provider transport of a pass: curl with the configured timeouts, 429 handling and account-level pacing. */
final class TransportFactory
{
    /** Seconds a scrape that runs a page reveal may take (the API's own timeout the reveal drivers send is 90 s, at most 95: Reveal\RevealDrivers). */
    public const REVEAL_TIMEOUT = 100;

    /**
     * The search providers' paths, which get the search timeout (http.serp_timeout): Ujeebu's /serp, Serper's and SerpApi's
     * /search, ScrapingBee's Google Search API (about a minute a search, measured 2026-11-30) and Firecrawl's search.
     */
    public const SEARCH_PATHS = ['/serp', '/search', '/api/v1/store/google', '/v2/search'];

    /**
     * Bright Data's one endpoint (POST /request), for its pages and its searches alike: the search timeout, since it waits
     * for a page rendered in a browser or a Google Maps search as long as a search provider does (its error catalog says a
     * read can wait 30 to 150 seconds before it answers).
     */
    public const BRIGHT_DATA_PATH = '/request';

    /** The parked change that sends a pass's Ujeebu calls through the Go transport (go/cmd/sjtransport). */
    public const GO_SWITCH = 'go_transport';

    /** The workspaces (comma-separated; "default" for none) whose passes go through the Go transport; unset: every one. */
    public const GO_WORKSPACES_ENV = 'SCOURJET_GO_WORKSPACES';

    /**
     * @param ?string $workspaceId the pass's workspace. Hosted: its account's own in-flight numbers
     *        (Account\HostedPacing) and the gateway's "this key reached its cap" answer stops the
     *        pass instead of being retried. Self-hosted: nothing changes.
     * @param ?string $passId the pass (its run), as the Go transport knows it: its cancel drops the pass's queued calls
     * @param ?int $deadline the pass's deadline (unix seconds): through the Go transport, no call of it starts after
     */
    public static function forPass(HarvesterConfig $global, ?string $workspaceId = null, ?string $passId = null, ?int $deadline = null): RetryingTransport
    {
        $h = $global->http();
        $pacing = \App\Lib\Edition\Extensions::keys()->pacing($workspaceId, $h['in_flight']);
        $storage = getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 4) . '/storage/scourjet';
        return new RetryingTransport(
            // A POST /scrape is a page reveal: the page's load, the reveal's 20 s and a margin.
            new CurlHttpTransport($h['timeout'], 12, array_fill_keys(self::SEARCH_PATHS, $h['serp_timeout']),
                ['/scrape' => max($h['timeout'], self::REVEAL_TIMEOUT), self::BRIGHT_DATA_PATH => $h['serp_timeout']]),
            null,
            3,
            0.25,
            null,
            new SharedPacer($storage . '/locks', $h['min_interval_ms'] / 1000, null, null, $pacing['in_flight'], 180.0, $pacing['scope']),
            (float) $h['rate_limit_cooldown'],
            \App\Lib\Account\Edition::feature('account_limits'),
            self::goRoute($h, $pacing, $workspaceId, $passId, $deadline),
        );
    }

    /**
     * The pass's route to the Go transport: only with the parked go_transport on and the transport's socket answering as
     * the pass starts (Go\GoSocket::health). Otherwise null: the whole pass sends through PHP's own transport, as before.
     * The choice is the pass's, made once: a call is never moved from one transport to the other (that could pay twice).
     *
     * @param array{timeout: int, serp_timeout: int, min_interval_ms: int, rate_limit_cooldown: int, in_flight: array<string, int>} $h
     * @param array{in_flight: array<string, int>, scope: string} $pacing
     */
    public static function goRoute(array $h, array $pacing, ?string $workspaceId, ?string $passId, ?int $deadline, ?Go\GoSocket $socket = null): ?Go\GoRoute
    {
        if (!\App\Lib\Harvester\Parked::on(self::GO_SWITCH)) { return null; }
        // Rolled out key by key (one controller per key): SCOURJET_GO_WORKSPACES, when set, names the workspaces whose passes
        // go through it ("default": a pass of no workspace, self-hosted); the others keep PHP's own transport.
        $only = array_values(array_filter(array_map('trim', explode(',', (string) getenv(self::GO_WORKSPACES_ENV)))));
        if ($only !== [] && !in_array($workspaceId !== null && $workspaceId !== '' ? $workspaceId : 'default', $only, true)) { return null; }
        $socket ??= Go\GoSocket::fromEnv();
        $health = $socket->health();
        if ($health === null || !is_array($health['hosts'] ?? null)) {
            error_log('SJ go transport: go_transport is on but ' . $socket->path() . ' does not answer: this pass sends through PHP\'s own transport');
            return null;
        }
        return new Go\GoRoute($socket, array_map('strval', $health['hosts']), $passId ?? ('x' . bin2hex(random_bytes(6))),
            $workspaceId !== null && $workspaceId !== '' ? $workspaceId : 'default',
            ['default' => $h['timeout'], 'paths' => ['/serp' => $h['serp_timeout']], 'post' => ['/scrape' => max($h['timeout'], self::REVEAL_TIMEOUT)]],
            // A hosted account's own in-flight numbers (its key's, from Ujeebu's balance); else the transport's own.
            $pacing['scope'] !== '' ? $pacing['in_flight'] : null,
            $deadline);
    }
}
