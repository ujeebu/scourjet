<?php
namespace App\Lib\Harvester\Http;

use App\Lib\Clock;

/**
 * Rate-limit wrapper around any HttpTransport, shared by every provider of a pass.
 *
 * Two kinds of rate limit, two pause keys:
 * - HTTP 429 from the API itself (e.g. Ujeebu "API rate limit exceeded") is the ACCOUNT limit of
 *   that provider. Wait 1s, 2s, 4s (at most $maxRetries retries), or the server's Retry-After when
 *   it sends one. Still 429 after that, or a Retry-After beyond MAX_WAIT_SECONDS: the host enters a
 *   cooldown ($cooldownSeconds, or Retry-After when larger, at most MAX_COOLDOWN_SECONDS). This call
 *   returns the 429; the next request to that host waits the cooldown out (with a notice, and, with
 *   a SharedPacer, in every process) and then proceeds normally. The pass is not ended.
 * - HTTP 400 whose JSON body has `error_code: 429` means the TARGET site rate-limited the provider.
 *   That target is paused for that provider only (key "<request host> <target host>"), with no
 *   retry; the provider can still read other sites and other providers can still read that site.
 *
 * A third answer, only when $keyCapStops is on (the hosted edition, where each account's key has
 * a monthly cap of its own): HTTP 429 whose body says the key reached its cap is no rate limit.
 * Waiting does not lift it, so it is answered at once, never retried, and nothing more is sent to
 * that host this pass (keyCapReached(): the pass stops cleanly as "monthly limit reached").
 *
 * Per-target pacing: requests aimed at the same target site are spaced at least
 * $minIntervalSeconds apart. The target is the request's `url=` query parameter when it holds a URL
 * (scrape, markdown, recipe calls), else the request URL's own host (SERP, resolve).
 *
 * Account-level pacing: with a SharedPacer, requests to the same provider host are also spaced by
 * its interval across processes, so parallel runs share one account limit politely.
 */
final class RetryingTransport implements HttpTransport, ParallelTransport
{
    /** Longest single wait we accept from Retry-After before pausing the host instead. */
    public const MAX_WAIT_SECONDS = 60.0;

    /** Longest account cooldown, whatever Retry-After says. */
    public const MAX_COOLDOWN_SECONDS = 300.0;

    /** @var callable(float):void */
    private $sleep;
    /** @var callable():float */
    private $clock;
    /** @var array<string,true> */
    private array $paused = [];
    /** @var array<string,float> host => time the last request to it was sent */
    private array $lastSent = [];
    /** @var array<string,float> host => time before which no request goes out (account rate limit) */
    private array $cooldownUntil = [];
    /** @var list<string> */
    private array $notices = [];
    private bool $keyCapped = false;

    /**
     * @param callable(float):void|null $sleep seconds to wait (default usleep); injectable for tests
     * @param callable():float|null     $clock current time in seconds (default microtime)
     */
    public function __construct(
        private readonly HttpTransport $inner,
        ?callable $sleep = null,
        private readonly int $maxRetries = 3,
        private readonly float $minIntervalSeconds = 0.25,
        ?callable $clock = null,
        /** Cross-process spacing of requests to one provider host; none = this process only. */
        private readonly ?SharedPacer $pacer = null,
        /** Wait after an account 429 that back-off did not clear (a larger Retry-After wins, capped at MAX_COOLDOWN_SECONDS). */
        private readonly float $cooldownSeconds = 60.0,
        /** Hosted: a 429 saying the key reached its monthly cap stops the pass instead of being retried. */
        private readonly bool $keyCapStops = false,
        /**
         * The parked go_transport: the Go transport the calls to its hosts go through (Go\GoRoute). It admits, paces,
         * retries and cools the key down for every pass sharing it; here stays what a call means to this pass (a target
         * paused for the rest of it, the key's cap stopping it, the notices). Other hosts go through $inner as before.
         */
        private readonly ?Go\GoRoute $go = null,
    ) {
        $this->sleep = $sleep ?? static function (float $s): void { usleep((int) round($s * 1_000_000)); };
        $this->clock = $clock ?? static fn(): float => Clock::micro();
    }

    public function get(string $url, array $headers = []): HttpResponse
    {
        return $this->send($url, fn() => $this->inner->get($url, $headers), false, ['GET', $headers, '']);
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        return $this->send($url, fn() => $this->inner->post($url, $headers, $body), false, ['POST', $headers, $body]);
    }

    /** True when the inner transport can send requests side by side (getEach does; else it reads them one at a time). */
    public function parallel(): bool
    {
        // Through the Go transport a pass's calls go one at a time (its demand calls; a read sent ahead is a later step's).
        return $this->go === null && $this->inner instanceof ParallelTransport;
    }

    /** The Go transport this pass's calls go through (the parked go_transport), if any. */
    public function goRoute(): ?Go\GoRoute
    {
        return $this->go;
    }

    /** Whether a call to $url goes through the Go transport. */
    public function routesViaGo(string $url): bool
    {
        return $this->go !== null && $this->go->routes($url);
    }

    /**
     * Requests side by side (the parked change parallel_reads), under the same rules as one at a time:
     * a request to a paused host or target, or to a host cooling down after a rate limit, is not sent
     * and gets no answer (its one-at-a-time read waits the cooldown out or answers paused, as always);
     * each request waits its turn of the
     * account's pacing (SharedPacer::tryWait, across workers) and of its target's, and holds one of the
     * host's in-flight slots while it is out (SharedPacer::tryEnter: never more than the configured
     * number, every worker's requests counted). Nothing is retried: a 429 starts the host's cooldown
     * (nothing more of the batch is sent to it) and is answered; a target's rate limit pauses that
     * target as get() does. $gate is asked last, right before a request goes out (its spend
     * reservation). A transport that cannot send side by side reads them one at a time through get().
     */
    public function getEach(array $requests, int $max, callable $gate, callable $done, ?callable $stop = null): void
    {
        // Through the Go transport (go_transport) too: one at a time, each call through get() and so through it.
        if ($this->go !== null || !$this->inner instanceof ParallelTransport) {
            foreach ($requests as $i => $r) {
                if ($stop !== null && $stop()) { return; }
                if ($gate($i) < 0) { continue; }
                try {
                    $done($i, $this->get((string) $r['url'], (array) ($r['headers'] ?? [])));
                } catch (\Throwable $e) {
                    $done($i, $e);
                }
            }
            return;
        }
        /** @var array<int, resource|null> request => the slot it holds */
        $slots = [];
        // Each request's timing (CallTimer: observation only): asked when the batch is, then each wait for its turn by why
        // (queue: behind the others of the batch; target, slot, pace), sent, answered; handed to the recording of its answer.
        $askedAt = CallTimer::mono();
        $askedWall = \App\Lib\Clock::micro();
        /** @var array<int, array{waits: array<string, float>, sends: int, at: float, why: string}> request => its waits so far, and since when it waits why */
        $timing = [];
        $deferred = function (int $i, string $why) use (&$timing): void { $timing[$i]['why'] = $why; $timing[$i]['at'] = CallTimer::mono(); };
        $myGate = function (int $i) use ($requests, $gate, $done, &$slots, &$timing, $askedAt, $deferred): float {
            $now = CallTimer::mono();
            $t = $timing[$i] ?? ['waits' => [], 'sends' => 0, 'at' => $askedAt, 'why' => 'queue'];
            $t['waits'][$t['why']] = ($t['waits'][$t['why']] ?? 0.0) + max(0.0, $now - (float) $t['at']);
            $timing[$i] = $t;
            $url = (string) $requests[$i]['url'];
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $target = self::targetHost($url);
            // A paused host or target, or one cooling down: not sent side by side; its one-at-a-time read deals with it as always.
            if ($this->isPaused($host, $target) || ($this->cooldownUntil[$host] ?? 0.0) > ($this->clock)()) {
                return -1.0;
            }
            // Its target's own spacing (this process), then a slot, then the account's turn (across workers).
            $now = ($this->clock)();
            if ($this->minIntervalSeconds > 0 && isset($this->lastSent[$target]) && $this->lastSent[$target] + $this->minIntervalSeconds > $now) {
                $deferred($i, 'target');
                return $this->lastSent[$target] + $this->minIntervalSeconds - $now;
            }
            $slot = $this->pacer?->tryEnter($host, self::kindOf($url));
            if ($slot === false) { $deferred($i, 'slot'); return 0.05; }
            $turn = $this->pacer?->tryWait($host) ?? 0.0;
            if ($turn > 0) {
                $this->pacer?->leave($slot);
                $deferred($i, 'pace');
                return $turn;
            }
            if ($gate($i) < 0) {
                $this->pacer?->leave($slot);
                return -1.0;
            }
            $this->lastSent[$target] = ($this->clock)();
            $slots[$i] = $slot;
            $timing[$i]['sends'] = 1;
            return 0.0;
        };
        $myDone = function (int $i, HttpResponse|\Throwable $outcome) use ($requests, $done, &$slots, &$timing, $askedAt, $askedWall): void {
            $this->pacer?->leave($slots[$i] ?? null);
            unset($slots[$i]);
            $t = $timing[$i] ?? ['waits' => [], 'sends' => 1];
            unset($t['why'], $t['at']);
            CallTimer::measured(CallTimer::record($askedWall, CallTimer::mono() - $askedAt, $t, $outcome instanceof HttpResponse ? strlen($outcome->body) : 0, CallTimer::outcome($outcome)));
            try {
                $this->settled($i, $outcome, $requests, $done);
            } finally {
                CallTimer::measured(null);
            }
        };
        try {
            $this->inner->getEach($requests, $max, $myGate, $myDone, $stop);
        } finally {
            foreach ($slots as $slot) { $this->pacer?->leave($slot); }
        }
    }

    /**
     * A request sent side by side is answered: a target's rate limit pauses that target, the key's cap stops the pass
     * (hosted), a 429 cools the host down; then its caller is given the outcome.
     *
     * @param list<array{url: string, headers: array<string, string>}> $requests
     */
    private function settled(int $i, HttpResponse|\Throwable $outcome, array $requests, callable $done): void
    {
        if ($outcome instanceof HttpResponse) {
            $url = (string) $requests[$i]['url'];
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $target = self::targetHost($url);
            if ($outcome->status === 400 && $target !== $host && self::targetRateLimited($outcome)) {
                $this->paused[self::pairKey($host, $target)] = true;
                error_log("SJ http: {$target} rate-limited requests from {$host} (error_code 429); paused for this provider for the rest of the pass");
            } elseif ($outcome->status === 429 && $this->keyCapStops && self::isKeyCap($outcome)) {
                $this->paused[$host] = true;
                if (!$this->keyCapped) {
                    $this->keyCapped = true;
                    $this->notices[] = 'Monthly limit reached for this ScourJet key: the pass stops here';
                }
            } elseif ($outcome->status === 429 && !isset($this->cooldownUntil[$host])) {
                error_log("SJ http: {$host} rate-limited a request sent side by side (HTTP 429); cooling down");
                $this->notices[] = sprintf('%s rate limit: reads one at a time again after a pause', self::brand($host));
                $this->coolDown($host, self::retryAfter($outcome, ($this->clock)()));
            }
        }
        $done($i, $outcome);
    }

    /**
     * The same transport for optional calls (e.g. a free resolve whose failure only means keeping
     * what we already have): pacing and existing pauses apply, but a 429 is answered at once as
     * "busy" — no retry, no cooldown, and a running cooldown is not waited out (answered as busy).
     */
    public function withoutPausing(): HttpTransport
    {
        $send = fn(string $url, callable $call, array $go): HttpResponse => $this->send($url, $call, true, $go);
        $inner = $this->inner;
        return new class($send, $inner) implements HttpTransport {
            /** @var callable(string,callable,array):HttpResponse */
            private $send;
            public function __construct(callable $send, private readonly HttpTransport $inner) { $this->send = $send; }
            public function get(string $url, array $headers = []): HttpResponse
            {
                return ($this->send)($url, fn() => $this->inner->get($url, $headers), ['GET', $headers, '']);
            }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse
            {
                return ($this->send)($url, fn() => $this->inner->post($url, $headers, $body), ['POST', $headers, $body]);
            }
        };
    }

    /**
     * Whether requests to $host are paused: the whole host (account limit), or — with $target —
     * that target site through that host.
     */
    public function isPaused(string $host, ?string $target = null): bool
    {
        $host = strtolower($host);
        return isset($this->paused[$host])
            || ($target !== null && isset($this->paused[self::pairKey($host, strtolower($target))]));
    }

    /** True once the gateway said this key reached its monthly cap (hosted): the pass has nothing more to send. */
    public function keyCapReached(): bool
    {
        return $this->keyCapped;
    }

    /** The gateway's answer for a key at its monthly cap: 429 {"message": "This key reached its cap"}. */
    public static function isKeyCap(HttpResponse $resp): bool
    {
        if ($resp->status !== 429) { return false; }
        $m = $resp->json()['message'] ?? null;
        return is_string($m) && stripos($m, 'key reached its cap') !== false;
    }

    /** Visible events since the last call (e.g. "Ujeebu rate limit: waiting 60s"). @return list<string> */
    public function drainNotices(): array
    {
        $n = $this->notices;
        $this->notices = [];
        return $n;
    }

    /** @return list<string> paused keys: "<host>" or "<host> <target host>" */
    public function pausedHosts(): array
    {
        return array_keys($this->paused);
    }

    /**
     * @param callable():HttpResponse $call
     * @param bool $optional a 429 is returned at once: no retry, no pause (see withoutPausing)
     * @param ?array{0: string, 1: array<string, string>, 2: string} $request the call as the Go transport sends it (method, headers, body)
     */
    private function send(string $url, callable $call, bool $optional = false, ?array $request = null): HttpResponse
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $target = self::targetHost($url);
        if ($this->isPaused($host, $target)) {
            return self::pausedResponse($this->isPaused($host) ? $host : "{$target} via {$host}");
        }
        if ($request !== null && $this->go !== null && $this->go->routes($url)) {
            return $this->viaGo($url, $host, $target, $request, $optional);
        }
        if (isset($this->cooldownUntil[$host])) {
            $left = $this->cooldownUntil[$host] - ($this->clock)();
            if ($left > 0 && $optional) {
                return new HttpResponse(429, json_encode(['error' => "{$host} is cooling down after rate limiting"]) ?: '');
            }
            if ($left > 0) {
                $this->notices[] = sprintf('%s rate limit: waiting %ds', self::brand($host), (int) ceil($left));
                error_log('SJ http: ' . end($this->notices));
                ($this->sleep)($left);
                CallTimer::waited('cooldown', $left);
            }
            unset($this->cooldownUntil[$host]);
        }
        $timedOut = false;
        for ($attempt = 0; ; $attempt++) {
            // Each wait is said to the call's timing (CallTimer: observation only).
            CallTimer::waited('pace', $this->pacer?->wait($host) ?? 0.0);
            CallTimer::waited('target', $this->pace($target));
            // At most the host's cap of requests of this kind in flight at once, across workers.
            $slotWait = 0.0;
            $slot = $this->pacer?->enter($host, self::kindOf($url), $slotWait);
            CallTimer::waited('slot', (float) $slotWait);
            CallTimer::sent();
            try {
                $resp = $call();
            } catch (\RuntimeException $e) {
                // A timeout is retried once (slow SERP/maps answers); other transport errors are not.
                if ($optional || $timedOut || !stripos($e->getMessage(), 'timed out')) {
                    throw $e;
                }
                $timedOut = true;
                error_log("SJ http: {$host} timed out; retrying once");
                continue;
            } finally {
                $this->pacer?->leave($slot);
            }
            if ($resp->status === 400 && $target !== $host && self::targetRateLimited($resp)) {
                $this->paused[self::pairKey($host, $target)] = true;
                error_log("SJ http: {$target} rate-limited requests from {$host} (error_code 429); paused for this provider for the rest of the pass");
                return $resp;
            }
            if ($resp->status !== 429) {
                return $resp;
            }
            if ($this->keyCapStops && self::isKeyCap($resp)) {
                // The key's own monthly cap, not a rate limit: no retry, no wait, nothing more to this host this pass.
                $this->paused[$host] = true;
                if (!$this->keyCapped) {
                    $this->keyCapped = true;
                    $this->notices[] = 'Monthly limit reached for this ScourJet key: the pass stops here';
                    error_log('SJ http: ' . $host . ' answered that this key reached its monthly cap; the pass stops (not retried)');
                }
                return $resp;
            }
            if ($optional) {
                error_log("SJ http: {$host} busy (HTTP 429) on an optional call; not retried, host not paused");
                return $resp;
            }
            $retryAfter = self::retryAfter($resp, ($this->clock)());
            $wait = $retryAfter ?? (float) (2 ** $attempt);
            if ($retryAfter !== null && $retryAfter > self::MAX_WAIT_SECONDS) {
                error_log(sprintf('SJ http: %s rate limit (HTTP 429): Retry-After %ds exceeds %ds cap; cooling down', $host, (int) $retryAfter, (int) self::MAX_WAIT_SECONDS));
                $this->coolDown($host, $retryAfter);
                return $resp;
            }
            if ($attempt >= $this->maxRetries) {
                error_log("SJ http: {$host} still rate-limited (HTTP 429) after {$attempt} retries; cooling down");
                $this->coolDown($host, $retryAfter);
                return $resp;
            }
            ($this->sleep)($wait);
            CallTimer::waited('retry', $wait);
        }
    }

    /**
     * A call through the Go transport: it admits, paces, retries and cools the key down, shared by every pass on the key;
     * no wait, retry or cooldown here. What the answer means to this pass stays here, as in send(): a target that
     * rate-limited the provider is paused for the rest of the pass, the key's monthly cap stops the pass (hosted).
     *
     * @param array{0: string, 1: array<string, string>, 2: string} $request
     */
    private function viaGo(string $url, string $host, string $target, array $request, bool $optional): HttpResponse
    {
        [$method, $headers, $body] = $request;
        try {
            $resp = $this->go->send($method, $url, $headers, $body, $optional);
        } finally {
            foreach ($this->go->drainNotices() as $n) { $this->notices[] = $n; }
        }
        if ($resp->status === 400 && $target !== $host && self::targetRateLimited($resp)) {
            $this->paused[self::pairKey($host, $target)] = true;
            error_log("SJ http: {$target} rate-limited requests from {$host} (error_code 429); paused for this provider for the rest of the pass");
        } elseif ($resp->status === 429 && $this->keyCapStops && self::isKeyCap($resp)) {
            $this->paused[$host] = true;
            if (!$this->keyCapped) {
                $this->keyCapped = true;
                $this->notices[] = 'Monthly limit reached for this ScourJet key: the pass stops here';
                error_log('SJ http: ' . $host . ' answered that this key reached its monthly cap; the pass stops (not retried)');
            }
        }
        return $resp;
    }

    /** The kind of a provider request, for its host's in-flight cap: a search, or a page read (anything else). */
    private static function kindOf(string $url): string
    {
        return preg_match('#/(serp|search)\b#i', (string) parse_url($url, PHP_URL_PATH)) ? 'search' : 'pages';
    }

    private function coolDown(string $host, ?float $retryAfter): void
    {
        $secs = min(self::MAX_COOLDOWN_SECONDS, max($this->cooldownSeconds, $retryAfter ?? 0.0));
        $until = ($this->clock)() + $secs;
        $this->cooldownUntil[$host] = $until;
        $this->pacer?->holdUntil($host, $until);
    }

    private static function brand(string $host): string
    {
        return str_contains($host, 'ujeebu') ? 'Ujeebu' : $host;
    }

    private static function pairKey(string $host, string $target): string
    {
        return $host . ' ' . $target;
    }

    private static function targetRateLimited(HttpResponse $resp): bool
    {
        $code = $resp->json()['error_code'] ?? null;
        return is_numeric($code) && (int) $code === 429;
    }

    /** Spaces requests aimed at one target; the seconds it waited. */
    private function pace(string $host): float
    {
        $now = ($this->clock)();
        $waited = 0.0;
        if ($this->minIntervalSeconds > 0 && isset($this->lastSent[$host])) {
            $gap = $this->lastSent[$host] + $this->minIntervalSeconds - $now;
            if ($gap > 0) {
                ($this->sleep)($gap);
                $waited = $gap;
                $now = ($this->clock)();
            }
        }
        $this->lastSent[$host] = $now;
        return $waited;
    }

    /** Seconds from a Retry-After header (delta-seconds or HTTP-date); null when absent/unparseable. */
    private static function retryAfter(HttpResponse $resp, float $now): ?float
    {
        $v = trim((string) $resp->header('Retry-After'));
        if ($v === '') {
            return null;
        }
        if (is_numeric($v)) {
            return max(0.0, (float) $v);
        }
        $ts = strtotime($v, Clock::now());
        return $ts === false ? null : max(0.0, $ts - $now);
    }

    public static function targetHost(string $url): string
    {
        $q = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $target = is_string($q['url'] ?? null) ? parse_url($q['url'], PHP_URL_HOST) : null;
        $host = is_string($target) && $target !== '' ? $target : (string) parse_url($url, PHP_URL_HOST);
        return strtolower($host);
    }

    private static function pausedResponse(string $what): HttpResponse
    {
        return new HttpResponse(429, json_encode(['error' => "{$what} paused for the rest of the pass after rate limiting"]) ?: '');
    }
}
