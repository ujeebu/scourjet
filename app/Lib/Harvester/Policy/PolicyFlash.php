<?php
namespace App\Lib\Harvester\Policy;

use App\Lib\Clock;

/**
 * What Home shows again after the content check refused a new search (or could not check it): the request as typed, its
 * limits and columns, and the refusal's category and check id. Kept on the server (<dir>/flash/<token>.json, mode 600),
 * never in the redirect's URL, so refused text stays out of access logs and the browser's history (review item 14). The
 * URL carries only a random token. A flash is read only by the workspace it was made for, as often as it is asked for while
 * it is fresh (a reload shows the text and the message again, review N4), and is gone after TTL seconds (PolicyRetention).
 */
final class PolicyFlash
{
    /** How long a flash waits for Home to read it, in seconds. */
    public const TTL = 600;

    public function __construct(private readonly string $dir) {}

    public static function app(): self
    {
        return new self(ContentPolicy::storageDir() . '/flash');
    }

    /**
     * Keeps $data for $workspace; the token to read it back with ('' when it could not be kept). $token: a fixed one (forPlanCard),
     * else a random one. @param array<string, mixed> $data
     */
    public function put(string $workspace, array $data, ?string $token = null): string
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) { return ''; }
        $token ??= bin2hex(random_bytes(16));
        if (preg_match('/^[0-9a-f]{32}$/', $token) !== 1) { return ''; }
        $old = umask(0077);
        try {
            $ok = @file_put_contents($this->file($token), (string) json_encode(['workspace' => $workspace, 'at' => Clock::now(), 'data' => $data],
                JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
        } finally {
            umask($old);
        }
        return $ok === false ? '' : $token;
    }

    /** $token's data for $workspace while it is fresh (TTL), however often it is read; null otherwise. @return array<string, mixed>|null */
    public function read(string $token, string $workspace): ?array
    {
        if (preg_match('/^[0-9a-f]{32}$/', $token) !== 1) { return null; }
        $raw = @file_get_contents($this->file($token));
        if ($raw === false) { return null; }
        $d = json_decode($raw, true);
        if (!is_array($d) || ($d['workspace'] ?? null) !== $workspace) { return null; }   // another workspace's: never shown here
        return Clock::now() - (int) ($d['at'] ?? 0) <= self::TTL && is_array($d['data'] ?? null) ? $d['data'] : null;
    }

    /** The fixed token of search $datasetId's plan card note: the refused answer to its question, shown when the card is next drawn. */
    public static function forPlanCard(string $datasetId): string
    {
        return substr(hash('sha256', "plan-card\n" . $datasetId), 0, 32);
    }

    /** Removes the flashes older than TTL; how many went. */
    public function prune(?int $now = null): int
    {
        $now ??= Clock::now();
        $n = 0;
        foreach (glob($this->dir . '/*.json') ?: [] as $f) {
            $d = json_decode((string) @file_get_contents($f), true);
            if ($now - (int) (is_array($d) ? ($d['at'] ?? 0) : 0) > self::TTL && @unlink($f)) { $n++; }
        }
        return $n;
    }

    private function file(string $token): string
    {
        return $this->dir . '/' . $token . '.json';
    }
}
