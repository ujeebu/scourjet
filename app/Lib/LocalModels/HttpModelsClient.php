<?php

declare(strict_types=1);

namespace App\Lib\LocalModels;

/**
 * The models sidecar over HTTP (deploy/models: /embed, /rerank, /gliner), on this machine (SCOURJET_MODELS_URL,
 * http://127.0.0.1:8097 in production). Each call is bounded: a connect timeout, a total timeout per kind of call, and the
 * same deadline sent to the sidecar (timeout_ms, a little shorter) so it stops working on an answer nobody waits for.
 *
 * A sidecar that does not answer (refused, timed out, 5xx) is left alone for $cooldown seconds by every client of this
 * process: a pass never waits on a dead sidecar call after call. A 400 (a request past its limits) is the caller's and
 * leaves it up. Large lists are sent in chunks the sidecar accepts.
 */
final class HttpModelsClient implements ModelsClient
{
    /** Texts a request carries at most (the sidecar takes 512 embeds, 200 documents, 64 GLiNER texts). */
    private const CHUNK = ['embed' => 128, 'rerank' => 50, 'gliner' => 16];

    /**
     * Seconds a call waits by default: the connect, then each kind of call (a pass start embeds its stored rows' names, up
     * to 128 a request at about 8 to 15 a second on 4 CPUs; a search's results are reranked at about 1 to 3 a second; a
     * row's passages read at 2 to 3 a second: deploy/models/README.md).
     */
    public const TIMEOUTS = ['connect' => 1.0, 'embed' => 60.0, 'rerank' => 30.0, 'gliner' => 20.0];

    /** @var array<string, float> base URL => until when it is left alone (this process) */
    private static array $downUntil = [];

    private string $failure = '';

    /**
     * @param array{connect?: float, embed?: float, rerank?: float, gliner?: float} $timeouts seconds
     * @param ?\Closure(): float $now the clock (tests)
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly array $timeouts = [],
        private readonly int $cooldown = 60,
        private readonly ?\Closure $now = null,
    ) {}

    public function embed(array $texts, ?string $instruction = null): ?array
    {
        $out = [];
        foreach (array_chunk(array_values(array_map('strval', $texts)), self::CHUNK['embed']) as $chunk) {
            $r = $this->post('/embed', ['texts' => $chunk] + ($instruction !== null ? ['instruction' => $instruction] : []), 'embed');
            $vectors = is_array($r['vectors'] ?? null) ? $r['vectors'] : null;
            if ($vectors === null || count($vectors) !== count($chunk)) { return $this->fail($r === null ? $this->failure : 'the sidecar answered no vectors'); }
            foreach ($vectors as $v) { $out[] = array_map('floatval', (array) $v); }
        }
        return $out;
    }

    public function rerank(string $query, array $documents, ?string $instruction = null): ?array
    {
        $out = [];
        foreach (array_chunk(array_values(array_map('strval', $documents)), self::CHUNK['rerank']) as $chunk) {
            $r = $this->post('/rerank', ['query' => $query, 'documents' => $chunk] + ($instruction !== null ? ['instruction' => $instruction] : []), 'rerank');
            $scores = is_array($r['scores'] ?? null) ? $r['scores'] : null;
            if ($scores === null || count($scores) !== count($chunk)) { return $this->fail($r === null ? $this->failure : 'the sidecar answered no scores'); }
            foreach ($scores as $s) { $out[] = (float) $s; }
        }
        return $out;
    }

    public function gliner(array $texts, array $entities, array $relations = [], float $threshold = 0.5): ?array
    {
        $out = [];
        foreach (array_chunk(array_values(array_map('strval', $texts)), self::CHUNK['gliner']) as $chunk) {
            $body = ['texts' => $chunk, 'threshold' => $threshold] + ($entities !== [] ? ['entities' => $entities] : []) + ($relations !== [] ? ['relations' => array_values($relations)] : []);
            $r = $this->post('/gliner', $body, 'gliner');
            $results = is_array($r['results'] ?? null) ? $r['results'] : null;
            if ($results === null || count($results) !== count($chunk)) { return $this->fail($r === null ? $this->failure : 'the sidecar answered no results'); }
            foreach ($results as $x) { $out[] = is_array($x) ? $x : []; }
        }
        return $out;
    }

    public function lastFailure(): string
    {
        return $this->failure;
    }

    /** Whether this process leaves the sidecar alone now (it failed less than the cooldown ago). */
    public function resting(): bool
    {
        return ($this->clock()) < (self::$downUntil[$this->baseUrl] ?? 0.0);
    }

    /** Forget every sidecar's rest (tests). */
    public static function wake(): void
    {
        self::$downUntil = [];
    }

    /** @return ?array<string, mixed> the decoded answer, null on any failure (lastFailure() says which) */
    private function post(string $path, array $body, string $kind): ?array
    {
        $this->failure = '';
        if ($this->resting()) { return $this->fail('the sidecar did not answer a moment ago'); }
        $total = (float) ($this->timeouts[$kind] ?? self::TIMEOUTS[$kind] ?? 20.0);
        $connect = (float) ($this->timeouts['connect'] ?? self::TIMEOUTS['connect']);
        // The sidecar's own deadline: a little before ours, so its answer (or its 504) arrives in time.
        $body['timeout_ms'] = (int) max(100, $total * 1000 - 500);
        $url = rtrim($this->baseUrl, '/') . $path;
        // Never thrown at the caller: a process that may open no connection (a frozen replay's guard, the suite's refusal,
        // both of which keep their own record of the attempt) gets null, as a sidecar that is down.
        try {
            \App\Lib\Net\NoNetwork::check($url, "ScourJet's models sidecar");
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => (int) ($connect * 1000),
                CURLOPT_TIMEOUT_MS => (int) ($total * 1000),
                CURLOPT_NOSIGNAL => true,
            ]);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
        } catch (\Throwable $e) {
            return $this->down('the models sidecar could not be asked (' . $e->getMessage() . ')');
        }
        if ($raw === false || $status === 0) { return $this->down('no answer from the models sidecar (' . ($err !== '' ? $err : 'connection failed') . ')'); }
        $data = json_decode((string) $raw, true);
        if ($status >= 500) { return $this->down('the models sidecar answered ' . $status . (is_array($data) && is_string($data['error'] ?? null) ? ' ' . $data['error'] : '')); }
        if ($status !== 200 || !is_array($data)) { return $this->fail('the models sidecar refused the request (' . $status . (is_array($data) && is_string($data['message'] ?? null) ? ': ' . $data['message'] : '') . ')'); }
        return $data;
    }

    private function down(string $why): null
    {
        self::$downUntil[$this->baseUrl] = $this->clock() + $this->cooldown;
        return $this->fail($why);
    }

    private function fail(string $why): null
    {
        $this->failure = $why;
        return null;
    }

    private function clock(): float
    {
        return $this->now !== null ? (float) ($this->now)() : \App\Lib\Clock::micro();
    }
}
