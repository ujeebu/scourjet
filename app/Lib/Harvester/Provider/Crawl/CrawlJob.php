<?php
namespace App\Lib\Harvester\Provider\Crawl;

use App\Lib\Clock;

/**
 * A crawl job's status (GET /crawl/{id}, and the jobs of GET /crawl): its state, why it stopped,
 * its counts, credits used against its caps, pages by error class, and robots.txt per host.
 *
 * status: pending, processing, completed, failed or cancelled. `finished` once the pages in flight
 * have ended (a cancelled job reads cancelled at once and finished a little later). stop_reason:
 * completed, max_pages, max_credits, max_duration (6 hours), cancelled or failed.
 *
 * Seen live (2026-11-17): `errors` is [] when there are none; a robots entry gives host, status
 * (ok, missing) and http_status, with crawl_delay_ms and error only when set; `request` is the
 * service's own form of the request (seeds, flat scope keys, markdown_filter, credits_per_page,
 * respect_robots), not the POST body; the archive is a signed .tar.gz link whose expires_at is 72
 * hours after completion. A list entry (GET /crawl) also gives seeds and pages_scheduled.
 */
final class CrawlJob
{
    public const RUNNING = ['pending', 'processing'];

    /**
     * @param array<string,int> $counts discovered, pending, in_progress, done, failed, skipped, listed
     * @param array<string,int> $errors pages by error class
     * @param array<string, array{status: string, http_status: ?int, crawl_delay_ms: ?int, error: ?string}> $robots by host
     * @param array<string,mixed> $request the request as the job runs it, every default applied
     * @param array<string,mixed> $raw
     */
    public function __construct(
        public readonly string $jobId,
        public readonly string $status,
        public readonly bool $finished,
        public readonly ?string $stopReason = null,
        public readonly string $mode = 'crawl',
        public readonly string $format = 'markdown',
        public readonly array $counts = [],
        public readonly float $creditsUsed = 0.0,
        public readonly ?int $maxCredits = null,
        public readonly ?int $maxPages = null,
        public readonly ?int $maxDepth = null,
        public readonly array $errors = [],
        public readonly array $robots = [],
        public readonly ?string $error = null,
        public readonly ?int $createdAt = null,
        public readonly ?int $startedAt = null,
        public readonly ?int $completedAt = null,
        public readonly array $request = [],
        public readonly bool $idempotentReplay = false,
        public readonly ?int $expiresAt = null,
        public readonly array $raw = [],
    ) {}

    /** @param array<string,mixed> $j */
    public static function fromArray(array $j): self
    {
        $id = (string) ($j['job_id'] ?? $j['id'] ?? '');
        if ($id === '') { throw new CrawlError(CrawlError::UNAVAILABLE, 'crawl job answer without a job_id'); }
        $ints = static function (mixed $m): array {
            $out = [];
            foreach (is_array($m) ? $m : [] as $k => $v) { if (is_numeric($v)) { $out[(string) $k] = (int) $v; } }
            return $out;
        };
        $num = static fn(string $k): ?int => is_numeric($j[$k] ?? null) ? (int) $j[$k] : null;
        $status = strtolower((string) ($j['status'] ?? ''));
        return new self(
            jobId: $id,
            status: $status,
            finished: isset($j['finished']) ? (bool) $j['finished'] : in_array($status, ['completed', 'failed'], true),
            stopReason: is_string($j['stop_reason'] ?? null) && $j['stop_reason'] !== '' ? $j['stop_reason'] : null,
            mode: (string) ($j['mode'] ?? 'crawl'),
            format: (string) ($j['format'] ?? 'markdown'),
            counts: $ints($j['counts'] ?? []),
            creditsUsed: is_numeric($j['credits_used'] ?? null) ? (float) $j['credits_used'] : 0.0,
            maxCredits: $num('max_credits'),
            maxPages: $num('max_pages'),
            maxDepth: $num('max_depth'),
            errors: $ints($j['errors'] ?? []),
            robots: self::robots($j['robots'] ?? []),
            error: is_string($j['error'] ?? null) && $j['error'] !== '' ? $j['error'] : null,
            createdAt: self::time($j['created_at'] ?? null),
            startedAt: self::time($j['started_at'] ?? null),
            completedAt: self::time($j['completed_at'] ?? null),
            request: is_array($j['request'] ?? null) ? $j['request'] : [],
            idempotentReplay: (bool) ($j['idempotent_replay'] ?? false),
            // When its pages and archive go: the archive's expires_at (72 hours after completion, seen live).
            expiresAt: self::time(is_array($j['archive'] ?? null) ? ($j['archive']['expires_at'] ?? null) : null),
            raw: $j,
        );
    }

    public function isRunning(): bool { return in_array($this->status, self::RUNNING, true); }

    public function count(string $name): int { return (int) ($this->counts[$name] ?? 0); }

    /** Seconds the job ran (start to completion, or to $now while it runs); null before it started. */
    public function seconds(?int $now = null): ?int
    {
        $from = $this->startedAt ?? $this->createdAt;
        if ($from === null) { return null; }
        return max(0, ($this->completedAt ?? $now ?? Clock::now()) - $from);
    }

    /** Hosts whose robots.txt the job could not read or that disallow it (its status is not ok). @return list<string> */
    public function robotsTroubled(): array
    {
        return array_keys(array_filter($this->robots, static fn(array $r): bool => !in_array(strtolower($r['status']), ['ok', 'allowed', 'found', 'missing', 'none', ''], true)));
    }

    /** robots per host: the answer's list of {host, ...} (or an object keyed by host). */
    private static function robots(mixed $r): array
    {
        $out = [];
        foreach (is_array($r) ? $r : [] as $k => $v) {
            if (!is_array($v)) { continue; }
            $host = (string) ($v['host'] ?? (is_string($k) ? $k : ''));
            if ($host === '') { continue; }
            $out[strtolower($host)] = [
                'status' => (string) ($v['status'] ?? ''),
                'http_status' => is_numeric($v['http_status'] ?? null) ? (int) $v['http_status'] : null,
                'crawl_delay_ms' => is_numeric($v['crawl_delay_ms'] ?? null) ? (int) $v['crawl_delay_ms'] : null,
                'error' => is_string($v['error'] ?? null) && $v['error'] !== '' ? $v['error'] : null,
            ];
        }
        return $out;
    }

    private static function time(mixed $v): ?int
    {
        if (is_numeric($v)) { return (int) $v; }
        if (!is_string($v) || $v === '') { return null; }
        $t = strtotime($v, Clock::now());
        return $t === false ? null : $t;
    }
}
