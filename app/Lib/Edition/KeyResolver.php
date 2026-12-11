<?php
namespace App\Lib\Edition;

use Taphra\Ai\ProviderInterface;

/**
 * Provider keys and routing: which keys and providers a search's calls use (its data APIs too), and how hard they may be
 * driven. Self-hosted (OwnKeys) a search uses the keys and providers the install was given (the environment, Settings), as
 * configured. The hosted overlay gives each workspace its own Ujeebu-managed key from the vault, routes every call
 * through Ujeebu, and paces and caps each account by its balance.
 */
interface KeyResolver
{
    /**
     * The variables a pass's providers are built from: $base (the process environment when null), as the edition allows
     * it for $workspaceId's searches. @param array<string, string>|null $base @return array<string, string>
     */
    public function providerEnv(string $workspaceId, ?array $base = null): array;

    /** A search's provider selection (endpoint => instance names) as the edition allows it. @param array<string, mixed> $selection @return array<string, mixed> */
    public function providerSelection(array $selection): array;

    /** What every process of the edition holds in its environment (a value set, false unset); [] for none. @return array<string, string|false> */
    public function serverEnvironment(): array;

    /**
     * A worker's start: why the search of the run or the dataset ($kind 'run' or 'dataset', $id, under $storageDir) has
     * no key to run with, the sentence the worker writes before it stops; null when it has one.
     */
    public function workerKeyMissing(string $storageDir, string $kind, string $id): ?string;

    /**
     * The in-flight numbers of a pass's provider transport and the scope its slots are shared in ('' the server's).
     * @param array<string, int> $configured harvester.yml http.in_flight @return array{in_flight: array<string, int>, scope: string}
     */
    public function pacing(?string $workspaceId, array $configured): array;

    /** The most AI a pass of $workspaceId may spend, given the search's own cap. */
    public function aiPassCap(string $workspaceId, float $searchCap): float;

    /** The edition's own client for the Anthropic API, built from Taphra's provider settings; null to use Taphra's. @param array<string, mixed> $config */
    public function anthropicProvider(array $config): ?ProviderInterface;

    /**
     * The AI provider's last verdict on the edition's own AI key (kept under $storageDir a while, else asked once); null
     * when the edition has no key of its own to check.
     * @return array{verdict: string, status: int, message: string}|null
     */
    public function aiKeyVerdict(string $storageDir): ?array;

    /**
     * The AI provider's verdict on the edition's own AI key asked now, whatever is kept (one call), and kept under $storageDir
     * as aiKeyVerdict keeps it: a refusal for a while, so the health check and new searches see it at once (Account\AiRefusal
     * asks it when a call of the app's own was refused). Null when the edition has no key of its own to check.
     * @return array{verdict: string, status: int, message: string}|null
     */
    public function aiKeyVerdictNow(string $storageDir): ?array;

    /**
     * The provider's refusal of the edition's own AI key kept under $storageDir (aiKeyVerdict's, still in force), with no
     * call; null when none is kept, or the edition has no key of its own.
     * @return array{verdict: string, status: int, message: string}|null
     */
    public function aiKeyRefusalKept(string $storageDir): ?array;

    /** $text without the edition's own AI key in it (nor any key's shape), on one line, at most 300 characters: safe for a log. */
    public function aiKeyScrubbed(string $text): string;

    /**
     * The data APIs the edition offers its searches (Engine\DataApi\DataApis::forEdition): self-hosted, the ones the person
     * turned on in Settings > Data sources (InstallSources: keyless ones on by default, keyed ones once their key is set);
     * hosted, the operator's approved list, never changed by a customer.
     */
    public function dataSources(): \App\Lib\Engine\DataApi\DataSourceChoice;
}
