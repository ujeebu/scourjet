<?php
namespace App\Lib\Account;

use App\Lib\Clock;

/**
 * Counts sign-in, sign-up and callback attempts per client address and per email in a sliding
 * window (<dir>/<keyed hash of key>.json, Secrets::keyedHash). hit() records one attempt; blockedFor() says how many seconds
 * remain before the key may try again (0: allowed).
 */
final class AttemptLimiter
{
    public function __construct(private readonly string $dir, private readonly int $windowSeconds = 900) {}

    public function blockedFor(string $key, int $max): int
    {
        $times = $this->recent((new JsonFile($this->file($key)))->read()['t'] ?? []);
        if (count($times) < $max) { return 0; }
        return max(1, min($times) + $this->windowSeconds - Clock::now());
    }

    public function hit(string $key): void
    {
        (new JsonFile($this->file($key)))->update(fn(array $d): array => ['t' => [...$this->recent($d['t'] ?? []), Clock::now()]]);
    }

    /** @param list<int> $t @return list<int> */
    private function recent(array $t): array
    {
        $from = Clock::now() - $this->windowSeconds;
        return array_values(array_filter(array_map('intval', $t), static fn(int $x): bool => $x > $from));
    }

    /** The key (an address or an email) never appears in the file name: an HMAC under SCOURJET_HASH_SALT when it is set. */
    private function file(string $key): string { return $this->dir . '/' . \App\Lib\Production\Secrets::keyedHash($key) . '.json'; }
}
