<?php
namespace App\Lib\Edition\SelfHosted;

use App\Lib\Edition\Operations;

/** Self-hosted: the core's startup and health checks are the whole story; the edition never holds a search back. */
final class NoOperations implements Operations
{
    /** The sentence a page shows for a search that could not start ('unavailable'), in both editions. */
    public const MESSAGE = 'Searches are not available right now. We have been told.';

    public function readinessRefuse(string $where): bool { return false; }
    public function readinessMessage(): string { return self::MESSAGE; }
    public function startupProblems(array $env): array { return []; }

    public function healthSearches(string $storageDir, ?callable $aiCheck, array $soFar): array
    {
        return ['problems' => [], 'warnings' => []];
    }

    public function healthOperations(string $storageDir, array $limits, callable $clock, ?callable $ping, bool $verificationAsWarning): array
    {
        return ['problems' => [], 'warnings' => [], 'info' => []];
    }
}
