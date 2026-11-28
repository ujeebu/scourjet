<?php

declare(strict_types=1);

namespace App\Lib\Engine\Access;

use App\Lib\Clock;
use App\Lib\Engine\Thresholds;

/**
 * What the install has seen of reading each host's pages (the planner's phase 1, step 2; the parked read_failure_feedback):
 * scoped technical facts, shared across searches, never an address or a page's content and never a workspace's. One entry
 * per host, page type (PageType: its home page, its listings, its own search, a record's own page, a document), tool and
 * access context: how many reads failed in a row there and why, when, and when one last worked.
 *
 * A host is never avoided on one failure, and never as a whole: one failure of a page type makes it doubtful (its actions
 * rank lower); reads.avoid_after failures in a row, with no read of that page type working since, make it avoided (not
 * planned as a listing to read, not read by the action loop) until the failures expire (a time per reason: a block lasts
 * longer than a throttle), with one retry allowed once a share of that time has passed (reads.retry_share). A read that
 * works clears the page type's failures. Our own failures (an extraction bug, a cap) and an address that does not exist
 * (that address's, not the host's) are no facts about the host and are not kept.
 *
 * Kept in <storage>/knowledge/read-facts.json: a pass's observations are applied to the file under a lock at its end.
 */
final class ReadFacts
{
    public const OK = 'ok';
    public const DOUBT = 'doubt';
    public const AVOID = 'avoid';
    public const RETRY = 'retry';

    public const FILE = 'knowledge/read-facts.json';

    /** @var array<string, array<string, mixed>> key => entry */
    private array $entries;
    /** @var list<array{0: string, 1: string, 2: string, 3: string, 4: ?string, 5: int}> this pass's observations: host, type, tool, access, reason (null: it read), at */
    private array $seen = [];

    /** @param array<string, array<string, mixed>> $entries */
    private function __construct(private readonly ?string $file, array $entries)
    {
        $this->entries = $entries;
    }

    /** The install's facts in $storage (read now; written back by save()). */
    public static function inStorage(string $storage): self
    {
        $file = rtrim($storage, '/') . '/' . self::FILE;
        return new self($file, self::read($file));
    }

    /** Facts kept in memory only (a test, a plan-only run): save() writes nothing. @param array<string, array<string, mixed>> $entries */
    public static function inMemory(array $entries = []): self
    {
        return new self(null, $entries);
    }

    /** A read of $host's $pageType failed with $e: kept when it is a fact about the host. */
    public function failed(string $host, string $pageType, ReadError $e, ?int $at = null): void
    {
        if (!$e->hostFact() || $e->reason === ReadError::NOT_FOUND) { return; }
        $obs = [self::bare($host), $pageType, $e->tool !== '' ? $e->tool : 'read', $e->access, $e->reason, $at ?? Clock::now()];
        if ($obs[0] === '') { return; }
        $this->seen[] = $obs;
        $this->entries = self::applied($this->entries, $obs);
    }

    /** A read of $host's $pageType worked: its failures are cleared. */
    public function worked(string $host, string $pageType, ?int $at = null): void
    {
        $obs = [self::bare($host), $pageType, '', '', null, $at ?? Clock::now()];
        if ($obs[0] === '') { return; }
        $this->seen[] = $obs;
        $this->entries = self::applied($this->entries, $obs);
    }

    /** What is known of reading $host's $pageType now: ok, doubt (one failure), avoid, or retry (avoided, one retry due). */
    public function verdict(string $host, string $pageType, ?int $now = null): string
    {
        $now ??= Clock::now();
        $h = self::bare($host);
        $verdict = self::OK;
        foreach ($this->entries as $e) {
            if ($e['host'] !== $h || $e['page_type'] !== $pageType || (int) $e['expires_at'] <= $now || (int) $e['failures'] <= 0) { continue; }
            if ((int) $e['failures'] >= self::avoidAfter()) {
                return $now >= (int) $e['retry_at'] ? self::RETRY : self::AVOID;
            }
            $verdict = self::DOUBT;
        }
        return $verdict;
    }

    /**
     * The facts the planner is told (avoided and doubtful page types, the most recent first), in plain lines: the host, the
     * page type, the reason and how often, the tool and access tried, the day of the last failure.
     *
     * @return list<string>
     */
    public function lines(int $max = 20, ?int $now = null): array
    {
        $now ??= Clock::now();
        $live = array_filter($this->entries, static fn(array $e): bool => (int) $e['expires_at'] > $now && (int) $e['failures'] > 0);
        usort($live, static fn(array $a, array $b): int => [(int) $b['failures'] >= self::avoidAfter(), (int) $b['last_failed_at'], $a['host']]
            <=> [(int) $a['failures'] >= self::avoidAfter(), (int) $a['last_failed_at'], $b['host']]);
        $out = [];
        foreach ($live as $e) {
            $key = $e['host'] . '|' . $e['page_type'];
            if (isset($out[$key])) { continue; }
            $avoid = (int) $e['failures'] >= self::avoidAfter();
            $out[$key] = sprintf('%s, %s: %s, %s (last %s%s%s)%s', $e['host'], PageType::label($e['page_type']), ReadError::label((string) $e['last_reason']),
                (int) $e['failures'] === 1 ? 'once' : $e['failures'] . ' times in a row', gmdate('Y-m-d', (int) $e['last_failed_at']),
                $e['tool'] !== 'read' ? ', with ' . $e['tool'] : '', $e['access'] === 'advanced' ? ', also on the higher proxy tier' : '', $avoid ? ': avoid' : '');
            if (count($out) >= $max) { break; }
        }
        return array_values($out);
    }

    /** @return array<string, array<string, mixed>> the entries, by key */
    public function entries(): array
    {
        return $this->entries;
    }

    /** This pass's observations, applied to the file as it is now, under a lock; expired entries go. Nothing without a file. */
    public function save(?int $now = null): void
    {
        if ($this->file === null || $this->seen === []) { return; }
        $now ??= Clock::now();
        @mkdir(dirname($this->file), 0775, true);
        $h = @fopen($this->file, 'c+');
        if ($h === false) { return; }
        try {
            flock($h, LOCK_EX);
            $data = json_decode((string) stream_get_contents($h), true);
            $entries = is_array($data['entries'] ?? null) ? self::valid($data['entries']) : [];
            foreach ($this->seen as $obs) { $entries = self::applied($entries, $obs); }
            $entries = array_filter($entries, static fn(array $e): bool => (int) $e['expires_at'] > $now || (int) $e['failures'] === 0 && (int) ($e['last_ok_at'] ?? 0) > $now - 30 * 86400);
            ksort($entries);
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, (string) json_encode(['about' => 'Read facts (Engine\\Access\\ReadFacts): per host, page type, tool and access, the failed reads in a row and when one last worked. No address, no content, no workspace.',
                'version' => 1, 'entries' => $entries], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            fflush($h);
            $this->entries = $entries;
            $this->seen = [];
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /**
     * One observation applied: a failure counts on its scope's entry; a read that worked clears every entry of its host and
     * page type (it read, whichever tool the engine chose).
     *
     * @param array<string, array<string, mixed>> $entries
     * @param array{0: string, 1: string, 2: string, 3: string, 4: ?string, 5: int} $obs
     * @return array<string, array<string, mixed>>
     */
    private static function applied(array $entries, array $obs): array
    {
        [$host, $type, $tool, $access, $reason, $at] = $obs;
        if ($reason === null) {
            foreach ($entries as $k => $e) {
                if ($e['host'] === $host && $e['page_type'] === $type) { $entries[$k]['failures'] = 0; $entries[$k]['last_ok_at'] = $at; }
            }
            return $entries;
        }
        $key = $host . '|' . $type . '|' . $tool . '|' . $access;
        $e = $entries[$key] ?? ['host' => $host, 'page_type' => $type, 'tool' => $tool, 'access' => $access, 'failures' => 0, 'reasons' => [],
            'last_reason' => null, 'first_failed_at' => $at, 'last_failed_at' => $at, 'last_ok_at' => null, 'expires_at' => $at, 'retry_at' => $at];
        if ((int) $e['expires_at'] <= $at) { $e['failures'] = 0; $e['first_failed_at'] = $at; }
        $e['failures'] = (int) $e['failures'] + 1;
        $e['reasons'][$reason] = (int) ($e['reasons'][$reason] ?? 0) + 1;
        $e['last_reason'] = $reason;
        $e['last_failed_at'] = $at;
        $ttl = self::days($reason) * 86400;
        $e['expires_at'] = $at + $ttl;
        $e['retry_at'] = $at + (int) round($ttl * max(0.0, min(1.0, (float) Thresholds::get('reads.retry_share'))));
        $entries[$key] = $e;
        return $entries;
    }

    /** How long a failure of this kind is remembered, in days (a block longer than a throttle). */
    private static function days(string $reason): float
    {
        return (float) Thresholds::get('reads.' . $reason . '_days');
    }

    private static function avoidAfter(): int
    {
        return max(2, (int) Thresholds::get('reads.avoid_after'));
    }

    /** @return array<string, array<string, mixed>> */
    private static function read(string $file): array
    {
        if (!is_file($file)) { return []; }
        $h = @fopen($file, 'r');
        if ($h === false) { return []; }
        try {
            flock($h, LOCK_SH);
            $data = json_decode((string) stream_get_contents($h), true);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        return is_array($data['entries'] ?? null) ? self::valid($data['entries']) : [];
    }

    /** @param array<mixed> $entries @return array<string, array<string, mixed>> the well-formed ones */
    private static function valid(array $entries): array
    {
        $out = [];
        foreach ($entries as $k => $e) {
            if (!is_array($e) || !is_string($e['host'] ?? null) || !is_string($e['page_type'] ?? null) || !isset($e['failures'], $e['expires_at'], $e['retry_at'], $e['last_failed_at'])) { continue; }
            $e['tool'] = (string) ($e['tool'] ?? 'read');
            $e['access'] = (string) ($e['access'] ?? 'default');
            $e['reasons'] = is_array($e['reasons'] ?? null) ? $e['reasons'] : [];
            $out[(string) $k] = $e;
        }
        return $out;
    }

    private static function bare(string $host): string
    {
        $h = strtolower(trim($host));
        if (str_contains($h, '://')) { $h = strtolower((string) (parse_url($h, PHP_URL_HOST) ?: '')); }
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}
