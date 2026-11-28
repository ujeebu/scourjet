<?php
namespace App\Lib\Harvester\Provider\Crawl;

/**
 * ScourJet's own record of a crawl job, kept beside the search (CrawlJobStore) so the job outlives
 * the pass that started it: a pass that stops (its time, its budget, a crash) leaves the job id,
 * what it reads, the quote, the credits used and the reader's cursor, and a later pass of the same
 * search reads on from that cursor instead of starting (and paying for) the same job again.
 *
 * Retention (Ujeebu, 2026-11-17): the API keeps a job's page records and its status 7 days from
 * its creation, and the pages' contents and the archive 72 hours from its completion (the
 * archive's expires_at; a page past it reads content_expired). A record is resumable while both
 * hold: within 7 days of the creation, and, once the job completed, within 72 hours of the
 * completion (the archive's expires_at when a status gave it). A job still running has no
 * completion yet, so only the 7 days bound it (its own 6-hour cap ends it long before). The
 * idempotency key is the pass's, the host's and what the job reads (the request's fingerprint): a
 * start sent twice in one pass (a lost answer) gets the same job back, and two different jobs on
 * one host in one pass (a sitemap listing, then a crawl) stay two jobs.
 */
final class CrawlJobRecord
{
    /** Hours the API keeps the pages' contents and the archive, from the job's completion. */
    public const RETENTION_HOURS = 72;
    /** Days the API keeps a job's page records and status, from its creation. */
    public const RECORD_DAYS = 7;

    /** @param array<string,mixed> $request @param list<string> $passes */
    public function __construct(
        public readonly string $owner,
        public readonly string $host,
        public readonly string $fingerprint,
        public readonly string $idempotencyKey,
        public readonly string $jobId,
        public readonly string $mode,
        public readonly string $format,
        public readonly array $request,
        public readonly ?float $quotedCreditsPerPage,
        public readonly ?float $quotedCeiling,
        public readonly string $status,
        public readonly bool $finished,
        public readonly ?string $stopReason,
        public readonly float $creditsUsed,
        public readonly int $cursor,
        public readonly int $pagesHandled,
        public readonly bool $exhausted,
        public readonly bool $cancelAsked,
        public readonly int $createdAt,
        public readonly int $updatedAt,
        public readonly array $passes = [],
        public readonly ?int $expiresAt = null,
        public readonly ?int $completedAt = null,
        public readonly float $creditsHandled = 0.0,
        public readonly float $creditsMetered = 0.0,
    ) {}

    /** The Idempotency-Key of a start: the pass, the host and what the job reads. */
    public static function idempotencyKey(string $passId, string $host, string $fingerprint): string
    {
        return 'sj-' . substr(hash('sha256', $passId . "\n" . strtolower($host) . "\n" . $fingerprint), 0, 40);
    }

    /** The record of a job a pass has just started (its start answer). */
    public static function started(string $owner, string $passId, CrawlRequest $request, CrawlJob $job, string $idempotencyKey, ?CrawlQuote $quote, int $now): self
    {
        return new self(
            owner: $owner, host: $request->host(), fingerprint: $request->fingerprint(), idempotencyKey: $idempotencyKey,
            jobId: $job->jobId, mode: $request->mode, format: $request->format, request: $request->toArray(),
            quotedCreditsPerPage: $quote?->creditsPerPage, quotedCeiling: $quote?->creditsCeiling,
            status: $job->status !== '' ? $job->status : 'pending', finished: $job->finished, stopReason: $job->stopReason,
            creditsUsed: $job->creditsUsed, cursor: 0, pagesHandled: 0, exhausted: false, cancelAsked: false,
            createdAt: $job->createdAt ?? $now, updatedAt: $now, passes: [$passId],
        );
    }

    /** When the API drops the job's page records and status: 7 days after its creation. */
    public function recordsExpireAt(): int
    {
        return $this->createdAt + self::RECORD_DAYS * 86400;
    }

    /**
     * When the pages' contents go: the archive's expires_at a status gave, else 72 hours after the
     * completion, else (still running, completion not known) the records' own end.
     */
    public function contentsExpireAt(): int
    {
        return $this->expiresAt ?? ($this->completedAt !== null ? $this->completedAt + self::RETENTION_HOURS * 3600 : $this->recordsExpireAt());
    }

    /** The first of the two: past it a later pass cannot read on from this record. */
    public function expiresAt(): int
    {
        return min($this->recordsExpireAt(), $this->contentsExpireAt());
    }

    /** True while a later pass can read on from this record: within retention, not failed, pages left or still running. */
    public function resumable(int $now): bool
    {
        return $now < $this->expiresAt() && $this->status !== 'failed' && !$this->exhausted;
    }

    /** The record after a status read: its state, credits, completion and the archive's expiry. */
    public function withJob(CrawlJob $job, int $now): self
    {
        return $this->with(['status' => $job->status, 'finished' => $job->finished, 'stopReason' => $job->stopReason,
            'creditsUsed' => max($this->creditsUsed, $job->creditsUsed), 'updatedAt' => $now,
            'expiresAt' => $job->expiresAt ?? $this->expiresAt, 'completedAt' => $job->completedAt ?? $this->completedAt]);
    }

    /** The record after a page list was read: the cursor past its settled records, exhausted once nothing more will come. */
    public function withPages(CrawlPageBatch $batch, int $now): self
    {
        $settled = count($batch->settled());
        $all = $settled === count($batch->pages);
        return $this->with(['cursor' => max($this->cursor, $batch->settledCursor()), 'pagesHandled' => $this->pagesHandled + $settled,
            'exhausted' => $all && $batch->isLast(), 'status' => $batch->status !== '' ? $batch->status : $this->status,
            'finished' => $batch->finished || $this->finished, 'updatedAt' => $now]);
    }

    /**
     * Credits put on a pass's meter for this job, each once across passes: a handled page's credits
     * as it is handled, and at a pass's end what the job used past them (pages in flight, pages after
     * the cursor). Returns the record and the credits to meter now.
     *
     * @return array{0: self, 1: float}
     */
    public function meter(float $handled, ?float $used = null): array
    {
        $handledNow = $this->creditsHandled + max(0.0, $handled);
        $due = max($handledNow, $used ?? 0.0) - $this->creditsMetered;
        $due = max(0.0, $due);
        return [$this->with(['creditsHandled' => $handledNow, 'creditsMetered' => $this->creditsMetered + $due]), $due];
    }

    public function withPass(string $passId, int $now): self
    {
        return $this->with(['passes' => array_values(array_unique([...$this->passes, $passId])), 'updatedAt' => $now]);
    }

    public function withCancelAsked(int $now): self
    {
        return $this->with(['cancelAsked' => true, 'updatedAt' => $now]);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'owner' => $this->owner, 'host' => $this->host, 'fingerprint' => $this->fingerprint, 'idempotency_key' => $this->idempotencyKey,
            'job_id' => $this->jobId, 'mode' => $this->mode, 'format' => $this->format, 'request' => $this->request,
            'quote' => ['credits_per_page' => $this->quotedCreditsPerPage, 'credits_ceiling' => $this->quotedCeiling],
            'status' => $this->status, 'finished' => $this->finished, 'stop_reason' => $this->stopReason, 'credits_used' => $this->creditsUsed,
            'cursor' => $this->cursor, 'pages_handled' => $this->pagesHandled, 'exhausted' => $this->exhausted, 'cancel_asked' => $this->cancelAsked,
            'created_at' => $this->createdAt, 'updated_at' => $this->updatedAt, 'completed_at' => $this->completedAt,
            'contents_expire_at' => $this->expiresAt, 'expires_at' => $this->expiresAt(), 'passes' => $this->passes,
            'credits_handled' => $this->creditsHandled, 'credits_metered' => $this->creditsMetered,
        ];
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        $q = (array) ($a['quote'] ?? []);
        return new self(
            owner: (string) ($a['owner'] ?? ''), host: (string) ($a['host'] ?? ''), fingerprint: (string) ($a['fingerprint'] ?? ''),
            idempotencyKey: (string) ($a['idempotency_key'] ?? ''), jobId: (string) ($a['job_id'] ?? ''),
            mode: (string) ($a['mode'] ?? 'crawl'), format: (string) ($a['format'] ?? 'markdown'), request: (array) ($a['request'] ?? []),
            quotedCreditsPerPage: is_numeric($q['credits_per_page'] ?? null) ? (float) $q['credits_per_page'] : null,
            quotedCeiling: is_numeric($q['credits_ceiling'] ?? null) ? (float) $q['credits_ceiling'] : null,
            status: (string) ($a['status'] ?? ''), finished: (bool) ($a['finished'] ?? false),
            stopReason: is_string($a['stop_reason'] ?? null) ? $a['stop_reason'] : null, creditsUsed: (float) ($a['credits_used'] ?? 0),
            cursor: (int) ($a['cursor'] ?? 0), pagesHandled: (int) ($a['pages_handled'] ?? 0), exhausted: (bool) ($a['exhausted'] ?? false),
            cancelAsked: (bool) ($a['cancel_asked'] ?? false), createdAt: (int) ($a['created_at'] ?? 0), updatedAt: (int) ($a['updated_at'] ?? 0),
            passes: array_values(array_map('strval', (array) ($a['passes'] ?? []))),
            // The archive's expiry as a status gave it (contents_expire_at); a record written before it was kept apart gives none.
            expiresAt: is_numeric($a['contents_expire_at'] ?? null) ? (int) $a['contents_expire_at'] : null,
            completedAt: is_numeric($a['completed_at'] ?? null) ? (int) $a['completed_at'] : null,
            creditsHandled: (float) ($a['credits_handled'] ?? 0), creditsMetered: (float) ($a['credits_metered'] ?? 0),
        );
    }

    /** @param array<string,mixed> $changes */
    private function with(array $changes): self
    {
        $args = get_object_vars($this);
        foreach ($changes as $k => $v) { $args[$k] = $v; }
        return new self(...$args);
    }
}
