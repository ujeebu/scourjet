<?php
namespace App\Lib\Harvester\Provider\Crawl;

use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Provider\ProviderInstance;

/**
 * Ujeebu's crawl jobs (internal, version 1; docs/crawl-tool.md): a site walked breadth-first by
 * Ujeebu's batch service, each page read with one /markdown or /scrape call made with the
 * caller's own key, so each page costs what a direct call costs.
 *
 *     POST   /crawl/quote               what a job would cost (creates nothing)       quote()
 *     POST   /crawl                     start a job (Idempotency-Key)                  start(), listSitemap()
 *     GET    /crawl/{id}                its status, counts, credits, robots per host   status()
 *     GET    /crawl/{id}/pages          page records, resumable cursor (after)         pages(), content()
 *     DELETE /crawl/{id}                cancel: nothing new starts                     cancel()
 *     GET    /crawl                     the account's recent jobs                       jobs(), hasAccess()
 *
 * Limits enforced before a call (CrawlRequest): 1 to 20 start addresses, max_pages 1 to 1,000,
 * and no crawl-mode job without max_credits. Surfaced from the answers: 429 (two jobs already run
 * on the account, Retry-After) as CrawlError BUSY, never retried or waited out here; a page list
 * stops before 8 MB of content with has_more; a page over 2 MB comes as a signed content_url
 * (content(), fetched without the key); page records and the job's status are kept 7 days from its
 * creation, page contents and the archive 72 hours from its completion (CrawlJobRecord).
 *
 * Access is a separate grant (Ujeebu, 2026-11-17): GET /crawl answers 200 with access and a
 * plain-text 404 ("Cannot GET /crawl") without it; the gateway may also answer 403. A 403, a 404
 * on the account's own routes (quote, start, the jobs list), or a 404 that is not the API's JSON
 * error on any route, means the account has none. It is noted once (CrawlAccess), and no crawl
 * call is sent for that account again within the recheck time. The API's JSON 404
 * ({"error":"not found"}) on a job's own route is that job gone (unknown, or past its 7-day
 * record retention): CrawlError GONE.
 *
 * The key travels in the ApiKey header only: never in a message, a log line or a record.
 */
final class UjeebuCrawlClient
{
    /** Most page records one page list asks for (the API takes 1 to 50). */
    public const PAGE_LIMIT = 50;
    /** Seconds to wait after a 429 that names no Retry-After. */
    public const DEFAULT_RETRY_AFTER = 5;

    public function __construct(
        private readonly CrawlTransport $http,
        private readonly string $baseUri,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $keyName = 'ApiKey',
        private readonly ?CrawlAccess $access = null,
        private readonly string $account = 'default',
    ) {}

    /** The client of a provider instance of type ujeebu (its base address), with that instance's key. */
    public static function forInstance(ProviderInstance $inst, #[\SensitiveParameter] string $key, ?CrawlTransport $http = null, ?CrawlAccess $access = null, string $account = 'default'): self
    {
        if ($inst->type !== 'ujeebu' || $inst->baseUri === null) {
            throw new \InvalidArgumentException("crawl jobs are Ujeebu's: instance {$inst->name} is {$inst->type}");
        }
        return new self($http ?? new CurlCrawlTransport(), $inst->baseUri, $key, 'ApiKey', $access, $account);
    }

    /** What the job would cost: credits a page, the ceiling, and with sitemaps the in-scope addresses. */
    public function quote(CrawlRequest $request): CrawlQuote
    {
        return CrawlQuote::fromArray($this->call('POST', '/crawl/quote', 'POST /crawl/quote', $request->toArray()));
    }

    /**
     * Start a job. The same Idempotency-Key from the same account returns the same job (its answer
     * then says idempotent_replay), so a start sent again after a lost answer pays nothing twice.
     * A crawl-mode job is never started without max_credits: it is the job's hard bound.
     */
    public function start(CrawlRequest $request, string $idempotencyKey): CrawlJob
    {
        if (!$request->isSitemap() && $request->maxCredits === null) {
            throw new \InvalidArgumentException('a crawl job is never started without max_credits');
        }
        if (!preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $idempotencyKey)) {
            throw new \InvalidArgumentException('an idempotency key is 8 to 128 letters, digits or ._:-');
        }
        $j = $this->call('POST', '/crawl', 'POST /crawl', $request->toArray(), ['Idempotency-Key' => $idempotencyKey]);
        return CrawlJob::fromArray($j + ['mode' => $request->mode, 'format' => $request->format]);
    }

    /** The sitemap-only listing of a request's scope: a job whose pages are `listed` addresses, no page call, no credit. */
    public function listSitemap(CrawlRequest $request, string $idempotencyKey): CrawlJob
    {
        return $this->start($request->sitemap(), $idempotencyKey);
    }

    public function status(string $jobId): CrawlJob
    {
        return CrawlJob::fromArray($this->call('GET', '/crawl/' . self::id($jobId), 'GET /crawl/{id}', null, [], true));
    }

    /**
     * Page records after $after (the cursor: 0 from the start, then the batch's settledCursor()),
     * at most $limit (1 to 50), with their markdown or html when $content.
     */
    public function pages(string $jobId, int $after = 0, int $limit = self::PAGE_LIMIT, bool $content = true): CrawlPageBatch
    {
        $limit = max(1, min(self::PAGE_LIMIT, $limit));
        $query = http_build_query(['after' => max(0, $after), 'limit' => $limit] + ($content ? ['content' => 'true'] : []));
        $j = $this->call('GET', '/crawl/' . self::id($jobId) . '/pages?' . $query, 'GET /crawl/{id}/pages', null, [], true);
        return CrawlPageBatch::fromArray($j, max(0, $after));
    }

    /**
     * A page's content from its signed content_url (a page over 2 MB), fetched without the key: the
     * link is signed, and the key never goes to another address. Past the retention the record says
     * content_expired, or the link is refused: CrawlError EXPIRED.
     */
    public function content(CrawlPage $page, string $format): CrawlPage
    {
        if ($page->hasContent()) { return $page; }
        if ($page->contentExpired) { throw new CrawlError(CrawlError::EXPIRED, 'page ' . $page->seq . ': its content is past the 72-hour retention'); }
        $url = (string) $page->contentUrl;
        if (!preg_match('#^https?://#i', $url)) { throw new CrawlError(CrawlError::UNAVAILABLE, 'page ' . $page->seq . ': no content and no content_url'); }
        try {
            $resp = $this->http->send('GET', $url);
        } catch (\RuntimeException $e) {
            throw new CrawlError(CrawlError::UNAVAILABLE, 'page ' . $page->seq . ': content link did not answer');
        }
        if (in_array($resp->status, [401, 403, 404, 410], true)) {
            throw new CrawlError(CrawlError::EXPIRED, 'page ' . $page->seq . ': its content link is past its time (HTTP ' . $resp->status . ')', $resp->status);
        }
        if (!$resp->ok()) { throw new CrawlError(CrawlError::UNAVAILABLE, 'page ' . $page->seq . ': content link answered HTTP ' . $resp->status, $resp->status); }
        $j = str_contains(strtolower((string) $resp->header('Content-Type')), 'json') ? $resp->json() : null;
        $body = is_array($j) ? (string) ($j[$format] ?? $j['content'] ?? $resp->body) : $resp->body;
        return $page->withContent($body, $format);
    }

    /**
     * Cancel: nothing new starts, pages in flight finish, then the job ends as cancelled. A job that
     * has already finished answers 409 with its status (seen live): that is its state, not an error.
     */
    public function cancel(string $jobId): CrawlJob
    {
        $j = $this->call('DELETE', '/crawl/' . self::id($jobId), 'DELETE /crawl/{id}', null, [], true, [409]);
        if (isset($j['error'])) {
            unset($j['error']);
            return CrawlJob::fromArray($j + ['job_id' => $jobId, 'finished' => true]);
        }
        return CrawlJob::fromArray($j + ['job_id' => $jobId, 'status' => 'cancelled']);
    }

    /** The account's recent jobs. @return list<CrawlJob> */
    public function jobs(): array
    {
        $j = $this->call('GET', '/crawl', 'GET /crawl');
        $list = array_is_list($j) ? $j : (array) ($j['jobs'] ?? $j['items'] ?? []);
        $out = [];
        foreach ($list as $row) {
            if (is_array($row) && (isset($row['job_id']) || isset($row['id']))) { $out[] = CrawlJob::fromArray($row); }
        }
        return $out;
    }

    /**
     * Whether this account can use crawl jobs: what is known (CrawlAccess), else GET /crawl, the
     * jobs list (it creates nothing and costs nothing): 200 is access, 404 (plain text) none. A
     * refusal is noted once and not asked again within the recheck time.
     */
    public function hasAccess(): bool
    {
        $known = $this->access?->known($this->account);
        if ($known !== null) { return $known; }
        try {
            $this->jobs();
            return true;
        } catch (CrawlError $e) {
            if ($e->kind === CrawlError::NO_ACCESS) { return false; }
            throw $e;
        }
    }

    /**
     * One call. $jobRoute: a route of one job (its 404 is that job gone, not the account's access).
     * $accept: statuses whose JSON answer is the call's answer, not an error.
     *
     * @param ?array<string,mixed> $body JSON body
     * @param array<string,string> $headers
     * @return array<mixed> the decoded answer
     */
    private function call(string $method, string $path, string $route, ?array $body = null, array $headers = [], bool $jobRoute = false, array $accept = []): array
    {
        if ($this->access?->known($this->account) === false) {
            $r = $this->access->record($this->account);
            throw new CrawlError(CrawlError::NO_ACCESS, "{$route}: this account has no crawl access (HTTP " . (int) ($r['status'] ?? 0) . ', noted; not asked again)', (int) ($r['status'] ?? 0));
        }
        $url = rtrim($this->baseUri, '/') . $path;
        $headers = [$this->keyName => $this->apiKey] + ($body !== null ? ['Content-Type' => 'application/json'] : []) + $headers;
        try {
            $resp = $this->http->send($method, $url, $headers, $body !== null ? (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '');
        } catch (\RuntimeException $e) {
            throw new CrawlError(CrawlError::UNAVAILABLE, "{$route}: no answer");
        }
        if (in_array($resp->status, $accept, true) && is_array($resp->json())) {
            $this->access?->noteAccess($this->account);
            return (array) $resp->json();
        }
        return $this->read($resp, $route, $jobRoute);
    }

    /** @return array<mixed> */
    private function read(HttpResponse $resp, string $route, bool $jobRoute): array
    {
        $s = $resp->status;
        $text = self::errorText($resp);
        // No access: the gateway's 403; a 404 on the account's own routes; a 404 that is not the API's own JSON error on
        // any route (the routes answer "Cannot GET /crawl" as plain text for an account without the grant).
        if ($s === 403 || ($s === 404 && (!$jobRoute || !self::apiError($resp)))) {
            $this->access?->noteNoAccess($this->account, $s, $route);
            throw new CrawlError(CrawlError::NO_ACCESS, "{$route}: this account has no crawl access (HTTP {$s}" . ($text !== '' ? ": {$text}" : '') . ')', $s);
        }
        if ($s === 404) {
            $this->access?->noteAccess($this->account);
            throw new CrawlError(CrawlError::GONE, "{$route}: no such job for this account (unknown, or past its 7-day retention)", 404);
        }
        if ($s === 429) {
            $wait = trim((string) $resp->header('Retry-After'));
            throw new CrawlError(CrawlError::BUSY, "{$route}: busy (HTTP 429" . ($text !== '' ? ": {$text}" : '') . ')', 429, is_numeric($wait) ? max(0, (int) $wait) : self::DEFAULT_RETRY_AFTER);
        }
        if ($s >= 400 && $s < 500) {
            throw new CrawlError(CrawlError::REFUSED, "{$route}: refused (HTTP {$s}" . ($text !== '' ? ": {$text}" : '') . ')', $s);
        }
        if (!$resp->ok()) {
            throw new CrawlError(CrawlError::UNAVAILABLE, "{$route}: HTTP {$s}" . ($text !== '' ? ": {$text}" : ''), $s);
        }
        $j = $resp->json();
        if ($j === null) { throw new CrawlError(CrawlError::UNAVAILABLE, "{$route}: the answer is not JSON", $s); }
        $this->access?->noteAccess($this->account);
        return $j;
    }

    /** True when the answer is the API's own JSON error ({"error": ...}): a job route's 404 that names the job gone. */
    private static function apiError(HttpResponse $resp): bool
    {
        $j = $resp->json();
        return is_array($j) && is_string($j['error'] ?? null);
    }

    /** The API's own error text ({"error": ...} or {"message": ...}), short. */
    private static function errorText(HttpResponse $resp): string
    {
        if ($resp->ok()) { return ''; }
        $j = $resp->json();
        $t = is_array($j) ? (string) ($j['error'] ?? $j['message'] ?? '') : '';
        return mb_substr(trim($t), 0, 200);
    }

    private static function id(string $jobId): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $jobId)) { throw new \InvalidArgumentException('not a crawl job id'); }
        return $jobId;
    }
}
