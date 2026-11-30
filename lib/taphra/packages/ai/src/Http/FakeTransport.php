<?php
namespace Taphra\Ai\Http;

use Taphra\Ai\AiException;

/**
 * In-memory transport for tests: replays queued responses and records every request sent.
 *
 *   $http = (new FakeTransport())
 *       ->queueJson(['content' => [['type' => 'text', 'text' => 'Hi']], 'stop_reason' => 'end_turn']);
 *   $provider = (new AnthropicProvider(['api_key' => 'test']))->withTransport($http);
 *   $provider->complete([['role' => 'user', 'content' => 'Hello']]);
 *   $http->lastRequest()->json();   // the exact body that would have been sent
 *
 * Responses are consumed in order, whether they are read whole (post) or streamed (stream).
 */
final class FakeTransport implements HttpTransport
{
    /** @var list<array{status: int, chunks: iterable<string>}> */
    private array $queue = [];

    /** @var list<HttpRequest> */
    private array $requests = [];

    /**
     * Queue a JSON response.
     *
     * @param array<mixed>|object $body
     */
    public function queueJson(array|object $body, int $status = 200): self
    {
        return $this->queueRaw((string) json_encode($body), $status);
    }

    /**
     * Queue a response with a raw body.
     */
    public function queueRaw(string $body, int $status = 200): self
    {
        $this->queue[] = ['status' => $status, 'chunks' => [$body]];
        return $this;
    }

    /**
     * Queue a response delivered in chunks. A generator is consumed lazily, one chunk per read,
     * so a test can check that output reaches the caller before the response is complete.
     *
     * @param iterable<string> $chunks
     */
    public function queueStream(iterable $chunks, int $status = 200): self
    {
        $this->queue[] = ['status' => $status, 'chunks' => $chunks];
        return $this;
    }

    /**
     * Queue a connection failure (no HTTP response).
     */
    public function queueConnectionError(string $message = 'connection refused'): self
    {
        $this->queue[] = ['status' => 0, 'chunks' => [$message]];
        return $this;
    }

    /**
     * Record the request and return the next queued response, its chunks joined into one body.
     *
     * @throws AiException When the next queued response is a connection error
     * @throws \LogicException When nothing is queued
     */
    public function post(HttpRequest $request): HttpResponse
    {
        $next = $this->next($request);
        $body = '';
        foreach ($next['chunks'] as $chunk) {
            $body .= $chunk;
        }
        if ($next['status'] === 0) {
            throw new AiException("cURL error: $body");
        }
        return new HttpResponse($next['status'], $body);
    }

    /**
     * Record the request and yield the next queued response chunk by chunk, as a real transport
     * would.
     *
     * @throws HttpStatusException When the queued status is 400 or more
     * @throws AiException When the next queued response is a connection error
     * @throws \LogicException When nothing is queued
     */
    public function stream(HttpRequest $request): \Generator
    {
        $next = $this->next($request);
        if ($next['status'] === 0 || $next['status'] >= 400) {
            $body = '';
            foreach ($next['chunks'] as $chunk) {
                $body .= $chunk;
            }
            if ($next['status'] === 0) {
                throw new AiException("cURL error: $body");
            }
            throw new HttpStatusException($next['status'], $body);
        }
        foreach ($next['chunks'] as $chunk) {
            yield $chunk;
        }
    }

    /**
     * @return list<HttpRequest>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    /**
     * The most recent request sent through this transport.
     *
     * @throws \LogicException When no request has been sent yet
     */
    public function lastRequest(): HttpRequest
    {
        if ($this->requests === []) {
            throw new \LogicException('No request has been sent.');
        }
        return $this->requests[count($this->requests) - 1];
    }

    /** Number of queued responses not used yet. */
    public function pending(): int
    {
        return count($this->queue);
    }

    /**
     * @return array{status: int, chunks: iterable<string>}
     */
    private function next(HttpRequest $request): array
    {
        $this->requests[] = $request;
        if ($this->queue === []) {
            throw new \LogicException("FakeTransport has no queued response for {$request->url}");
        }
        return array_shift($this->queue);
    }
}
