<?php
namespace App\Lib\Harvester\Http\Go;

/**
 * The Go transport's local socket (go/cmd/sjtransport): HTTP/1.1 over a unix socket only the app user can open (mode
 * 0600). Curl with CURLOPT_UNIX_SOCKET_PATH, never a proxy (the socket is this machine's: the test suite's network guard
 * has nothing to refuse). The path is SCOURJET_GO_SOCKET, else /run/scourjet-transport/sjt.sock.
 *
 * request() answers whatever the service answered (status, headers, body); a socket that does not answer (no service,
 * a connection cut before the whole answer) throws GoUnavailable.
 */
final class GoSocket
{
    public const ENV = 'SCOURJET_GO_SOCKET';
    public const DEFAULT_PATH = '/run/scourjet-transport/sjt.sock';

    public function __construct(private readonly string $path, private readonly float $connectTimeout = 2.0) {}

    public static function fromEnv(): self
    {
        $p = getenv(self::ENV);
        return new self(is_string($p) && $p !== '' ? $p : self::DEFAULT_PATH);
    }

    public function path(): string { return $this->path; }

    /**
     * One exchange with the service.
     *
     * @param ?array<string, mixed> $json the request's JSON body (none: no body)
     * @return array{status: int, headers: array<string, string>, body: string}
     * @throws GoUnavailable when the socket does not answer, or the answer is cut
     */
    public function request(string $method, string $path, ?array $json = null, float $timeout = 10.0): array
    {
        if (!file_exists($this->path)) {
            throw new GoUnavailable("the Go transport's socket {$this->path} is not there");
        }
        \App\Lib\Net\NoNetwork::check('unix://' . $this->path, 'the Go transport\'s socket');   // this machine's: never refused
        $ch = curl_init('http://sjt' . $path);
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_UNIX_SOCKET_PATH => $this->path,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT_MS => (int) round($this->connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS => (int) round(max(0.5, $timeout) * 1000),
            CURLOPT_HTTPHEADER => $json !== null ? ['Content-Type: application/json', 'Expect:'] : ['Expect:'],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) { $headers[strtolower(trim($parts[0]))] = trim($parts[1]); }
                return strlen($line);
            },
        ]);
        if ($json !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        $body = curl_exec($ch);
        if ($body === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new GoUnavailable("the Go transport did not answer ({$err})");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'headers' => $headers, 'body' => (string) $body];
    }

    /** The service's health (ok, hosts, version), or null when it does not answer or is not ok. @return ?array<string, mixed> */
    public function health(float $timeout = 2.0): ?array
    {
        try {
            $r = $this->request('GET', '/v1/health', null, $timeout);
        } catch (GoUnavailable) {
            return null;
        }
        $j = json_decode($r['body'], true);
        return $r['status'] === 200 && is_array($j) && ($j['ok'] ?? false) === true ? $j : null;
    }

    /**
     * A JSON exchange: the decoded answer of a 200, else null (logged, never thrown: the callers are acknowledgements the
     * reconciler makes good, and a cancel the kill backs up).
     *
     * @param ?array<string, mixed> $json
     * @return ?array<string, mixed>
     */
    public function json(string $method, string $path, ?array $json = null, float $timeout = 5.0): ?array
    {
        try {
            $r = $this->request($method, $path, $json, $timeout);
        } catch (GoUnavailable $e) {
            error_log('SJ go transport: ' . $method . ' ' . $path . ': ' . $e->getMessage());
            return null;
        }
        $j = json_decode($r['body'], true);
        if ($r['status'] !== 200 || !is_array($j)) {
            error_log('SJ go transport: ' . $method . ' ' . $path . ' answered HTTP ' . $r['status'] . ': ' . substr($r['body'], 0, 200));
            return null;
        }
        return $j;
    }

    /** Commits the pass's cancel in the transport (no send of it starts after) and drops its queued calls. */
    public function cancelPass(string $passId, string $reason = 'cancelled'): bool
    {
        return $this->json('POST', '/v1/passes/' . rawurlencode($passId) . '/cancel', ['reason' => $reason], 3.0) !== null;
    }
}
