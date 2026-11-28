<?php
namespace App\Lib\Harvester\Policy;

use App\Lib\Clock;

/**
 * How long the content check keeps what it logged (decision 15, pending legal flag 4), run once a day by the scheduler
 * (bin/scourjet-scheduler.php):
 *   - allowed checks (their digest alone) and checks that failed: 30 days;
 *   - refused and reviewed checks (their text): 12 months, and the review requests and the ops ledger alike;
 *   - a severe signal (severe_signal: sexual content involving minors): kept until the operator closes it, never pruned here;
 *     a severe refusal in another category is a refusal like the others, kept its 12 months;
 *   - the verdict cache: 30 days from when it was written;
 *   - Home's flashes (PolicyFlash): their TTL.
 * A line that cannot be read is kept. Each file is rewritten in place under its lock, so a line appended meanwhile waits
 * and is kept; a past month's file left empty is removed.
 */
final class PolicyRetention
{
    public const ALLOWED_DAYS = 30;
    public const REFUSED_DAYS = 365;
    public const CACHE_DAYS = 30;

    public function __construct(private readonly string $dir) {}

    public static function app(): self
    {
        return new self(ContentPolicy::storageDir());
    }

    /** @return array{lines: int, reviews: int, ledger: int, verdicts: int, flash: int} how many of each went */
    public function prune(?int $now = null): array
    {
        $now ??= Clock::now();
        $allowedBefore = $now - self::ALLOWED_DAYS * 86400;
        $refusedBefore = $now - self::REFUSED_DAYS * 86400;
        $lines = 0;
        foreach (glob($this->dir . '/decisions-*.jsonl') ?: [] as $f) {
            $lines += self::filter($f, static function (array $l) use ($allowedBefore, $refusedBefore): bool {
                // Kept until closed: sexual content involving minors only (severe_signal, N5). Other severe refusals keep 12 months.
                if (!empty($l['severe_signal'])) { return true; }
                $at = self::at($l);
                if ($at === null) { return true; }
                $kept = in_array($l['decision'] ?? '', [Verdict::REFUSE, Verdict::REVIEW], true) || isset($l['text']);
                return $at >= ($kept ? $refusedBefore : $allowedBefore);
            }, basename($f) !== 'decisions-' . gmdate('Y-m', $now) . '.jsonl');
        }
        $byAge = static fn(array $l): bool => ($at = self::at($l)) === null || $at >= $refusedBefore;
        $reviews = self::filter($this->dir . '/reviews.jsonl', $byAge, false);
        $ledger = self::filter($this->dir . '/ops-ledger.jsonl', $byAge, false);
        $verdicts = 0;
        foreach (glob($this->dir . '/verdicts/*.json') ?: [] as $f) {
            $m = @filemtime($f);
            if ($m !== false && $m < $now - self::CACHE_DAYS * 86400 && @unlink($f)) { $verdicts++; }
        }
        $flash = (new PolicyFlash($this->dir . '/flash'))->prune($now);
        return ['lines' => $lines, 'reviews' => $reviews, 'ledger' => $ledger, 'verdicts' => $verdicts, 'flash' => $flash];
    }

    /** A line's time (its ts), or null when it has none that reads. @param array<string, mixed> $l */
    private static function at(array $l): ?int
    {
        $t = is_string($l['ts'] ?? null) ? strtotime($l['ts'], Clock::now()) : false;
        return $t === false ? null : $t;
    }

    /**
     * Keeps the lines of $file that $keep accepts (and those that do not parse), rewriting it in place under its lock; with
     * $removeEmpty, a file left with no line is removed. How many lines went. @param \Closure(array<string, mixed>): bool $keep
     */
    private static function filter(string $file, \Closure $keep, bool $removeEmpty): int
    {
        if (!is_file($file)) { return 0; }
        $h = @fopen($file, 'r+');
        if ($h === false) { return 0; }
        try {
            if (!flock($h, LOCK_EX)) { return 0; }
            $out = [];
            $gone = 0;
            while (($raw = fgets($h)) !== false) {
                $l = json_decode($raw, true);
                if (is_array($l) && !$keep($l)) { $gone++; continue; }
                $out[] = rtrim($raw, "\n") . "\n";
            }
            if ($gone === 0) { return 0; }
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, implode('', $out));
            fflush($h);
            if ($out === [] && $removeEmpty) { @unlink($file); }
            return $gone;
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }
}
