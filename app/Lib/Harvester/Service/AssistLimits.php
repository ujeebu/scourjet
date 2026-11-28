<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Account\{Edition, JsonFile};
use App\Lib\Clock;

/**
 * The composer's limits (spec 5.2, P2), for the messages that use AI (a change in words; commands are not counted):
 * per search 30 an hour and 150 a day, per account 10 a minute and 400 a day, and at most 8 being answered at once on
 * the server. Each is a sliding window of the times counted, one file per window and subject under <limits>, named by
 * a hash of the subject (like the sign-in and API limits). A refused message counts nothing and says when to try
 * again, in plain words. The values are hosted.json's assistant.limits, else DEFAULTS.
 */
final class AssistLimits
{
    public const DEFAULTS = ['search_per_hour' => 30, 'search_per_day' => 150, 'account_per_minute' => 10, 'account_per_day' => 400, 'server_at_once' => 8];

    /** The line a message gets while the server answers as many as it takes at once. */
    public const BUSY = 'The search assistant is busy. Try again in a moment.';

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @param ?\Closure(): int $clock */
    public function __construct(private readonly string $dir, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn(): int => Clock::now();
    }

    /** Under the storage of the search service ($storage: its root, SCOURJET_STORAGE). */
    public static function under(string $storage): self
    {
        return new self(rtrim($storage, '/') . '/assist/limits');
    }

    public static function value(string $name): int
    {
        $v = Edition::get('assistant.limits.' . $name, null);
        return is_numeric($v) && (int) $v > 0 ? (int) $v : self::DEFAULTS[$name];
    }

    /**
     * Counts one AI message of $datasetId, sent by $accountId, when it fits every window; else counts nothing and returns
     * the line that says which limit and when to try again.
     */
    public function take(string $datasetId, string $accountId): ?string
    {
        $windows = [
            ['search_h', 'search:' . $datasetId, self::value('search_per_hour'), 3600],
            ['search_d', 'search:' . $datasetId, self::value('search_per_day'), 86400],
            ['account_m', 'account:' . $accountId, self::value('account_per_minute'), 60],
            ['account_d', 'account:' . $accountId, self::value('account_per_day'), 86400],
        ];
        $now = ($this->clock)();
        // Every window read first: a message one of them refuses is counted in none.
        foreach ($windows as [$name, $subject, $max, $span]) {
            $times = $this->times($name, $subject, $now, $span);
            if (count($times) >= $max) { return self::refusal($name, $max, max(1, min($times) + $span - $now)); }
        }
        foreach ($windows as [$name, $subject, , $span]) {
            (new JsonFile($this->file($name, $subject)))->update(static function (array $d) use ($now, $span): array {
                $t = array_values(array_filter(array_map('intval', (array) ($d['t'] ?? [])), static fn(int $x): bool => $x > $now - $span));
                $t[] = $now;
                return ['t' => $t];
            });
        }
        return null;
    }

    /**
     * One of the server's places for a message being answered (server_at_once of them): its open handle, held until
     * release(); null when every place is taken (BUSY).
     * @return resource|null
     */
    public function lease()
    {
        if (!is_dir($this->dir)) { @mkdir($this->dir, 0777, true); }
        for ($i = 0, $n = self::value('server_at_once'); $i < $n; $i++) {
            // Close-on-exec: a process this request starts never holds the place after it ends.
            $h = @fopen($this->dir . '/answering-' . $i . '.lock', 'ce');
            if ($h === false) { continue; }
            if (flock($h, LOCK_EX | LOCK_NB)) { return $h; }
            fclose($h);
        }
        return null;
    }

    /** @param resource|null $h */
    public function release($h): void
    {
        if (is_resource($h)) { flock($h, LOCK_UN); fclose($h); }
    }

    /** @return list<int> the times counted in the window $name of $subject that are still in it */
    private function times(string $name, string $subject, int $now, int $span): array
    {
        $d = (new JsonFile($this->file($name, $subject)))->read();
        return array_values(array_filter(array_map('intval', (array) ($d['t'] ?? [])), static fn(int $x): bool => $x > $now - $span && $x <= $now));
    }

    private function file(string $name, string $subject): string
    {
        return $this->dir . '/' . $name . '-' . hash('sha256', $name . '|' . $subject) . '.json';
    }

    /** "This search has had 30 messages in the last hour. Try again in 12 minutes." */
    private static function refusal(string $name, int $max, int $wait): string
    {
        $what = match ($name) {
            'search_h' => 'This search has had ' . number_format($max) . ' messages in the last hour.',
            'search_d' => 'This search has had ' . number_format($max) . ' messages in the last day.',
            'account_m' => 'You have sent ' . number_format($max) . ' messages in the last minute.',
            default => 'You have sent ' . number_format($max) . ' messages in the last day.',
        };
        return $what . ' Try again ' . self::in($wait) . '. Commands are not counted.';
    }

    /** "in under a minute", "in 12 minutes", "in 3 hours" */
    public static function in(int $seconds): string
    {
        if ($seconds < 60) { return 'in under a minute'; }
        $m = (int) ceil($seconds / 60);
        if ($m < 90) { return 'in ' . $m . ($m === 1 ? ' minute' : ' minutes'); }
        $h = (int) ceil($seconds / 3600);
        return 'in ' . $h . ' hours';
    }
}
