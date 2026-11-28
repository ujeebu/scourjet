<?php
namespace App\Lib\Edition;

/**
 * Operations: whether searches can run now, and the edition's own startup and health checks on top of the core's.
 * Self-hosted (NoOperations) the core's checks are the whole story: searches are always ready as far as the edition
 * goes (the providers' own answers say the rest). The hosted overlay refuses to serve without its key vault, its
 * partner credentials and its public address, and checks its billing outbox, key ledger and agent surface.
 */
interface Operations
{
    /** Whether a search cannot start now ($where: what was refused, for the log line): true once logged. */
    public function readinessRefuse(string $where): bool;

    /** What a person sees when a search cannot start for that reason. */
    public function readinessMessage(): string;

    /**
     * The edition's own reasons a production of $env refuses to serve, each one plain sentence; [] when fit.
     * @param array<string, string> $env @return list<string>
     */
    public function startupProblems(array $env): array;

    /**
     * The edition's health checks a search needs, after the startup check's: the readiness of the storage at $storageDir
     * and, when $aiCheck is given, the provider's answer about the edition's AI key (not said again when $soFar names it).
     * @param (callable(): array{verdict: string, status: int, message: string})|null $aiCheck @param list<string> $soFar
     * @return array{problems: list<string>, warnings: list<string>}
     */
    public function healthSearches(string $storageDir, ?callable $aiCheck, array $soFar): array;

    /**
     * The edition's health checks of its own operations, after the passes': billing, ledgers, its partner's $ping (when
     * given), its agent surface (a warning when $verificationAsWarning). $limits and $clock are the health check's.
     * @param array<string, int> $limits @param callable(): int $clock @param (callable(): void)|null $ping
     * @return array{problems: list<string>, warnings: list<string>, info: list<string>}
     */
    public function healthOperations(string $storageDir, array $limits, callable $clock, ?callable $ping, bool $verificationAsWarning): array;
}
