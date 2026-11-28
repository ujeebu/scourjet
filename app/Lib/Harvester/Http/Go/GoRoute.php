<?php
namespace App\Lib\Harvester\Http\Go;

use App\Lib\Harvester\Http\CallTimer;
use App\Lib\Harvester\Http\HttpResponse;

/**
 * A pass's route to the Go transport (go/cmd/sjtransport) for its Ujeebu calls, used when the parked switch
 * go_transport is on and the socket answered as the pass started (TransportFactory). Every call to a host the
 * transport sends to goes there, as PHP makes it (its URL, key header and body unchanged), with who asks (the pass, its
 * account, this process), the reservation the provider made for it (CallReservation; a ledger-only one, at the call's
 * worst, when it is under no spend guard), its timeout (the curl transport's, by path), its send budget (one send and
 * three 429 retries; one for an optional call) and the latest it may start (the pass's deadline).
 *
 * The transport admits, sends, retries and logs; the answer comes back as today's HttpResponse, its Ujb-credits header
 * the credits every send of the call billed. What it could not send is NotSent (the reservation is given back); a send
 * that got no answer is a RuntimeException worded as the curl transport words it ("HTTP GET failed for <url>: ..."), so
 * the read classifiers (Engine\Access\ReadError, Read\TransientFailure) read it as they always did. There is never a
 * fallback to PHP's own transport inside a call: an answer lost on the socket is asked for again by the call's id (the
 * transport answers what it already got, never a second send), and a socket that stays down fails the call clearly.
 */
final class GoRoute
{
    /** Sends a call may take: one and PHP's three 429 retries. */
    public const MAX_SENDS = 4;

    private int $seq = 0;
    private readonly string $routeId;
    /** @var array<string, true> */
    private array $hosts = [];
    /** @var list<string> */
    private array $notices = [];
    /** @var array{pid: int, start: int} */
    private array $owner;

    /**
     * @param list<string> $hosts the hosts the transport sends to (its health answer)
     * @param array{default: int, paths: array<string, int>, post: array<string, int>} $timeouts seconds a send may take, as CurlHttpTransport's
     * @param ?array{search?: int, pages?: int} $limits the key's in-flight numbers as this pass knows them (hosted: the account's)
     */
    public function __construct(
        private readonly GoSocket $socket,
        array $hosts,
        private readonly string $passId,
        private readonly string $account,
        private readonly array $timeouts = ['default' => 45, 'paths' => ['/serp' => 120], 'post' => ['/scrape' => 100]],
        private readonly ?array $limits = null,
        private ?int $latestStart = null,
        private readonly float $lostAnswerPause = 1.0,
    ) {
        foreach ($hosts as $h) { $this->hosts[strtolower((string) $h)] = true; }
        $this->routeId = bin2hex(random_bytes(4));
        $this->owner = ProcessIdentity::self();
    }

    public function passId(): string { return $this->passId; }

    public function socket(): GoSocket { return $this->socket; }

    /** No call of the pass starts after $unix (its deadline); null: none. */
    public function latestStart(?int $unix): void { $this->latestStart = $unix; }

    /** Whether a call to $url goes through the transport. */
    public function routes(string $url): bool
    {
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['host'])) { return false; }
        $host = strtolower((string) $p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
        return isset($this->hosts[$host]);
    }

    /** What the transport said in passing since the last call (a key cooling down). @return list<string> */
    public function drainNotices(): array
    {
        $n = $this->notices;
        $this->notices = [];
        return $n;
    }

    /**
     * Sends one call through the transport and answers what Ujeebu answered.
     *
     * @param array<string, string> $headers
     * @throws NotSent nothing was sent (its reservation can be given back)
     * @throws \RuntimeException a send got no answer (it may have been billed), or the transport did not answer
     */
    public function send(string $method, string $url, array $headers = [], string $body = '', bool $optional = false): HttpResponse
    {
        $method = strtoupper($method);
        $path = (string) parse_url($url, PHP_URL_PATH);
        $r = CallReservation::current();
        $ticket = $r['ticket'] ?? null;
        $worst = $r !== null ? (int) $r['worst'] : self::worstOf($path, $url);
        $req = [
            'op_id' => $this->passId . '/' . $this->routeId . '/' . str_pad((string) ++$this->seq, 5, '0', STR_PAD_LEFT),
            'pass_id' => $this->passId,
            'account' => $this->account,
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
            'optional' => $optional,
            'max_sends' => $optional ? 1 : self::MAX_SENDS,
            'timeout_s' => $this->timeoutFor($path, $method === 'POST'),
            'reservation' => [
                'id' => $ticket ?? ('l' . bin2hex(random_bytes(8))),
                'worst' => $worst,
                'guard_file' => $ticket !== null ? ($r['guard_file'] ?? null) : null,
                'ticket' => $ticket,
                'owner_pid' => $this->owner['pid'],
                'owner_start' => $this->owner['start'],
            ],
        ] + ($this->latestStart !== null ? ['latest_start' => $this->latestStart] : [])
          + ($this->limits !== null ? ['limits' => $this->limits] : []);
        if ($ticket !== null) { GoLedgerLink::watch($ticket, $this->socket); }
        // The longest the answer may take: its queue up to the pass's deadline (else ten minutes), then its sends.
        $wait = ($this->latestStart !== null ? max(0, $this->latestStart - \App\Lib\Clock::now()) : 600) + $req['timeout_s'] * $req['max_sends'] + 60;
        $raw = $this->exchange($req, (float) $wait);
        return $this->answer($raw, $method, $url);
    }

    /** @param array<string, mixed> $req @return array{status: int, headers: array<string, string>, body: string} */
    private function exchange(array $req, float $wait): array
    {
        try {
            return $this->socket->request('POST', '/v1/call', $req, $wait);
        } catch (GoUnavailable $e) {
            // The answer may be lost on the way: asked again by the call's id, the transport answers what it got (one send).
            if ($this->lostAnswerPause > 0) { usleep((int) round($this->lostAnswerPause * 1_000_000)); }
            try {
                return $this->socket->request('POST', '/v1/call', $req, $wait);
            } catch (GoUnavailable $again) {
                throw new GoUnavailable('The Go transport did not answer for ' . self::safeUrl((string) $req['url']) . ': ' . $again->getMessage());
            }
        }
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $raw */
    private function answer(array $raw, string $method, string $url): HttpResponse
    {
        $meta = isset($raw['headers']['x-sj-result']) ? json_decode((string) base64_decode($raw['headers']['x-sj-result'], true), true) : null;
        if (!is_array($meta)) {
            $e = json_decode($raw['body'], true);
            $code = is_array($e) ? (string) ($e['code'] ?? '') : '';
            $msg = is_array($e) ? (string) ($e['error'] ?? '') : substr($raw['body'], 0, 200);
            throw new NotSent("The Go transport refused the call (HTTP {$raw['status']}" . ($code !== '' ? ", {$code}" : '') . "): {$msg}", $code !== '' ? $code : 'refused');
        }
        $this->timed($meta);
        foreach ((array) ($meta['notices'] ?? []) as $n) {
            if (is_string($n) && str_starts_with($n, 'Ujeebu rate limit')) { $this->notices[] = $n; }
        }
        $state = (string) ($meta['state'] ?? '');
        $status = (int) ($meta['status'] ?? 0);
        $headers = array_map('strval', (array) ($meta['headers'] ?? []));
        if ($state === 'answered' && empty($meta['body_expired'])) {
            return new HttpResponse($status, $raw['body'], $headers);
        }
        if ($state === 'not_sent' && $status > 0) {
            // A key at its monthly cap, an optional call while the key cools down: the 429 PHP's transport would have seen.
            return new HttpResponse($status, $raw['body'], $headers);
        }
        if ($state === 'not_sent') {
            throw new NotSent(self::notSentSaid((string) ($meta['not_sent'] ?? ''), (string) ($meta['reason'] ?? '')), (string) ($meta['not_sent'] ?? ''));
        }
        $verb = $method === 'POST' ? 'POST' : 'GET';
        if (!empty($meta['body_expired'])) {
            throw new \RuntimeException("HTTP {$verb} failed for {$url}: its answer was lost and is no longer kept (not fetched again)");
        }
        $err = is_array($meta['error'] ?? null) ? $meta['error'] : [];
        $message = "HTTP {$verb} failed for {$url}: " . (string) ($err['message'] ?? 'the transport got no answer');
        $sends = array_filter((array) ($meta['sends'] ?? []), 'is_array');
        if ($sends !== [] && array_filter($sends, static fn(array $s): bool => ($s['state'] ?? '') !== 'not_sent') === []) {
            throw new NotSent($message, (string) ($err['class'] ?? 'connect'));   // its connection was never made: nothing billed
        }
        throw new \RuntimeException($message);
    }

    /** The call's waits and sends, as the transport measured them, to its timing (observation only). @param array<string, mixed> $meta */
    private function timed(array $meta): void
    {
        CallTimer::waited('queue', (float) ($meta['wait_ms'] ?? 0) / 1000);
        CallTimer::waited('retry', (float) ($meta['retry_wait_ms'] ?? 0) / 1000);
        foreach ((array) ($meta['sends'] ?? []) as $s) {
            if (is_array($s) && ($s['state'] ?? '') !== '') { CallTimer::sent(); }
        }
    }

    private static function notSentSaid(string $why, string $reason): string
    {
        return 'Not sent through the Go transport: ' . match ($why) {
            'cancelled' => 'the pass was stopped',
            'expired' => 'the pass reached its deadline before the call\'s turn',
            'dropped' => 'its caller went away',
            'queue_full' => 'too many calls of the pass waiting',
            'shutting_down' => 'the transport is stopping',
            default => $reason !== '' ? $reason : ($why !== '' ? $why : 'refused'),
        };
    }

    private function timeoutFor(string $path, bool $post): int
    {
        foreach (($post ? (array) ($this->timeouts['post'] ?? []) : []) + (array) ($this->timeouts['paths'] ?? []) as $prefix => $secs) {
            if (str_starts_with($path, (string) $prefix)) { return (int) $secs; }
        }
        return (int) ($this->timeouts['default'] ?? 45);
    }

    /** A call made outside a provider's reservation (a crawl call): its worst as the catalog prices it, else nothing. */
    private static function worstOf(string $path, string $url): int
    {
        if (str_starts_with($path, '/crawl')) { return 0; }
        $q = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        try {
            $w = \App\Lib\Harvester\Money\WorstCost::installed();
            return (int) ($w->page($path, $q) ?? $w->maxPageRead());
        } catch (\Throwable) {
            return 0;
        }
    }

    private static function safeUrl(string $url): string
    {
        $q = strpos($url, '?');
        return $q === false ? $url : substr($url, 0, $q);
    }
}
