<?php
namespace App\Lib\Harvester\Llm;

use App\Lib\Harvester\Http\HttpResponse;

/**
 * One search-provider request as a run's recording keys it: the endpoint (Ujeebu /serp of every
 * type, /serp/resolve, Serper's search), the method, the request parameters and body. The key is
 * the sha256 of those, normalised (parameter order, and a JSON body decoded with its keys
 * sorted); credential parameters and headers are never part of it nor stored. The body is kept
 * whole: a /serp/resolve body is the search answer being resolved. Which configured instance
 * answered (ujeebu-prod, ujeebu-qa, ...) is kept for reports only: a replay wires its own.
 */
final class SearchCall
{
    /** @param array<string,mixed> $params */
    public function __construct(
        public readonly string $provider,
        public readonly string $method,
        public readonly string $endpoint,
        public readonly array $params = [],
        public readonly string $body = '',
    ) {}

    /** The provider's answer, through the active run tape when there is one. @param callable(): HttpResponse $live */
    public static function through(self $call, callable $live): HttpResponse
    {
        $tape = ActiveLlmTape::get();
        // An answer the provider gave live is kept in the offline corpus too, when one is configured (Corpus::active()).
        $kept = static function () use ($call, $live): HttpResponse {
            $response = $live();
            \App\Lib\Harvester\Corpus\Corpus::active()?->keepProviderAnswer($call, $response);
            return $response;
        };
        return $tape instanceof RunTape ? $tape->search($call, $kept) : $kept();
    }

    /**
     * A page read (/scrape, /markdown, /extract), through the active run tape when there is one.
     * Only a read the search's saved pages will not hold is kept: one that failed (an error
     * status, a transport error) or gave a page the cache never saves (a block, captcha or empty
     * page: unsaved()). Its replay answers it the same way, so its credits, its error and what
     * the engine does next (a step-up, a host paused) are the run's; every other read is served
     * from the saved pages. @param callable(): HttpResponse $live
     */
    public static function page(self $call, callable $live): HttpResponse
    {
        $tape = ActiveLlmTape::get();
        // A read that failed live (or gave a page the cache never saves) is kept in the offline corpus with its raw answer,
        // when one is configured (Corpus::active()); a saved page reaches the corpus from the page cache (PageCache::put).
        $kept = static function () use ($call, $live): HttpResponse {
            try {
                $response = $live();
            } catch (\Throwable $e) {
                \App\Lib\Harvester\Corpus\Corpus::active()?->keepReadFailure($call, null, $e);
                throw $e;
            }
            if (self::unsaved($response)) { \App\Lib\Harvester\Corpus\Corpus::active()?->keepReadFailure($call, $response); }
            return $response;
        };
        return $tape instanceof RunTape ? $tape->page($call, $kept) : $kept();
    }

    /**
     * True when the search's saved pages will not hold this answer (Read\PageCache saves no block
     * page): a failed status, or a body (or a /markdown answer's full or fit copy) that is empty,
     * or a short block, captcha or error page.
     */
    public static function unsaved(HttpResponse $r): bool
    {
        if (!$r->ok()) { return true; }
        $json = json_decode($r->body, true);
        // A page API that answers the page in JSON with the site's own status (Zyte API's statusCode, Firecrawl's
        // data.metadata.statusCode): a site that answered an error is a failed read too.
        $site = is_array($json) ? ($json['statusCode'] ?? $json['data']['metadata']['statusCode'] ?? null) : null;
        if (is_numeric($site) && (int) $site >= 400) { return true; }
        // A page API that says the read's status and its own error in headers (Bright Data's x-brd-status-code, x-brd-error).
        if ($r->header('x-brd-error') !== null || (int) ($r->header('x-brd-status-code') ?? 0) >= 400) { return true; }
        if (is_array($json) && (array_key_exists('markdown', $json) || array_key_exists('fit_markdown', $json))) {
            foreach (['markdown', 'fit_markdown'] as $k) {
                if (array_key_exists($k, $json) && \App\Lib\Harvester\Read\PageCache::looksBlocked(is_string($json[$k]) ? $json[$k] : '')) { return true; }
            }
            return false;
        }
        return \App\Lib\Harvester\Read\PageCache::looksBlocked($r->body);
    }

    public function key(): string
    {
        return hash('sha256', (string) json_encode(['v' => 1, 'type' => 'search', 'method' => strtoupper($this->method), 'endpoint' => $this->endpoint,
            'params' => LlmCall::canonical($this->params()), 'body' => LlmCall::canonical($this->body())], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** Request parameters that carry a credential (left out of the key and the record); nothing else is. */
    private const CREDENTIAL_PARAMS = ['api_key', 'apikey', 'key', 'x-api-key', 'access_token', 'auth', 'authorization', 'password', 'secret'];

    /** @return array<string,mixed> the parameters, credential parameters left out, values as sent (strings) */
    public function params(): array
    {
        $out = [];
        foreach ($this->params as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), self::CREDENTIAL_PARAMS, true)) { continue; }
            $out[$k] = is_array($v) ? (string) json_encode($v) : (is_bool($v) ? (int) $v : $v);
        }
        return $out;
    }

    /** The body, whole: decoded when it is JSON (a /serp/resolve body is a search answer), else as sent. */
    public function body(): mixed
    {
        if ($this->body === '') { return null; }
        $json = json_decode($this->body, true);
        return is_array($json) ? $json : $this->body;
    }

    /** How a response is kept: status, the parsed body (or the raw one when not JSON), credits and the headers that matter. @return array<string,mixed> */
    public static function response(HttpResponse $r): array
    {
        $parsed = json_decode($r->body, true);
        $headers = [];
        // The credits a page API billed and the site's own status, where it says them in headers (ScrapingBee, ZenRows,
        // ScraperAPI), and Bright Data's status and its own word on the request: a replay meters and reads the answer as the
        // run did.
        foreach (['Content-Type', 'Ujb-credits', 'Retry-After', 'Spb-Cost', 'Spb-Initial-Status-Code', 'X-Request-Credits', 'sa-credit-cost', 'sa-statusCode',
                  'x-brd-status-code', 'x-brd-error', 'x-brd-error-code', 'x-brd-err-code', 'x-brd-err-msg'] as $h) {
            $v = $r->header($h);
            if ($v !== null) { $headers[$h] = $v; }
        }
        return ['status' => $r->status, 'credits' => (int) ($r->header('Ujb-credits') ?? 0)]
            + (is_array($parsed) ? ['parsed' => $parsed] : ['raw' => $r->body]) + ['headers' => $headers];
    }

    /** The response kept by response(), as the provider got it. */
    public static function fromRecord(array $a): HttpResponse
    {
        $body = array_key_exists('parsed', $a) ? (string) json_encode($a['parsed'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (string) ($a['raw'] ?? '');
        return new HttpResponse((int) ($a['status'] ?? 200), $body, array_map('strval', (array) ($a['headers'] ?? [])));
    }
}
