<?php
namespace App\Lib\Local;

/**
 * Maintenance mode for upgrades and backups: a flag in <storage>/meta/maintenance.json. While it is on, the app refuses
 * new passes and plan starts ("ScourJet is being updated") and the scheduler dispatches nothing; pages still open.
 * `scourjet maintenance on|off|status` sets and shows it. A flag file that cannot be read counts as on (fail closed:
 * nothing new starts while the state is unknown).
 */
final class Maintenance
{
    public const MESSAGE = 'ScourJet is being updated, so nothing new can start right now. Pages still open, and searches start again once the update is done.';

    public function __construct(private readonly string $metaDir) {}

    public static function app(): self
    {
        return new self(LocalConfig::metaDir());
    }

    private function file(): string
    {
        return $this->metaDir . '/maintenance.json';
    }

    public function isOn(): bool
    {
        try {
            return (bool) (PrivateFile::readJson($this->file())['on'] ?? false);
        } catch (\RuntimeException) {
            return true;
        }
    }

    public function set(bool $on, int $now, string $note = ''): void
    {
        PrivateFile::update($this->file(), static fn(array $d): array => $on
            ? ['v' => 1, 'on' => true, 'since' => (bool) ($d['on'] ?? false) ? (int) ($d['since'] ?? $now) : $now, 'note' => mb_substr($note, 0, 200)]
            : ['v' => 1, 'on' => false, 'since' => null, 'note' => '']);
    }

    /** @return array{on: bool, since: ?int, note: string} */
    public function status(): array
    {
        try {
            $d = PrivateFile::readJson($this->file());
        } catch (\RuntimeException) {
            return ['on' => true, 'since' => null, 'note' => 'the maintenance file cannot be read'];
        }
        return ['on' => (bool) ($d['on'] ?? false), 'since' => isset($d['since']) ? (int) $d['since'] : null, 'note' => (string) ($d['note'] ?? '')];
    }

    /**
     * Whether a request starts a pass or a plan (refused in maintenance): a new search, a search's approve, resume, find more,
     * fill, retry, repeat weekly and start over, a change saved with "Stop and start over with it" (apply=restart, as the
     * hosted edition's PassFunds::startsPass reads the same routes), drafting or approving a plan, a review cycle, and the
     * command center's assistant. Stop, pause and every read stay open.
     * @param array<string,mixed> $body
     */
    public static function startsWork(string $method, string $path, array $body): bool
    {
        if ($method !== 'POST') { return false; }
        if ($path === '/searches') { return true; }
        if (($body['apply'] ?? null) === 'restart'
            && preg_match('#^/(datasets/[A-Za-z0-9_-]{1,64}/(settings|schema|steer|assist)|plans/[A-Za-z0-9_-]{1,64}/edit)$#', $path) === 1) { return true; }
        return preg_match('#^/datasets/[A-Za-z0-9_-]{1,64}/(search/(approve|resume|find-more|fill|retry|repeat-weekly)|start-over|plan/draft|review|assist)$#', $path) === 1
            || preg_match('#^/plans/[A-Za-z0-9_-]{1,64}/approve$#', $path) === 1;
    }

    /** The search a refused request was about ('' for a new search or none). */
    public static function datasetOf(string $path): string
    {
        return preg_match('#^/datasets/([A-Za-z0-9_-]{1,64})/#', $path, $m) === 1 ? $m[1] : '';
    }
}
