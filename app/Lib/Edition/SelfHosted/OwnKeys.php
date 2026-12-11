<?php
namespace App\Lib\Edition\SelfHosted;

use App\Lib\Edition\KeyResolver;
use App\Lib\Engine\DataApi\{DataSourceChoice, InstallSources};
use Taphra\Ai\ProviderInterface;

/**
 * Self-hosted keys: a search uses the keys and providers the install was given (the environment, Settings) as they are
 * configured, and the data APIs turned on in Settings > Data sources; the transport is paced by harvester.yml and a pass's AI
 * by the search's own cap.
 */
final class OwnKeys implements KeyResolver
{
    public function providerEnv(string $workspaceId, ?array $base = null): array { return $base ?? (getenv() ?: []); }
    /** The install's routing in force (Settings\Routing: one routing for every search), else the selection as it is. */
    public function providerSelection(array $selection): array { return \App\Lib\Settings\Routing::current()?->selection() ?? $selection; }
    public function serverEnvironment(): array { return []; }
    public function workerKeyMissing(string $storageDir, string $kind, string $id): ?string { return null; }
    public function pacing(?string $workspaceId, array $configured): array { return ['in_flight' => $configured, 'scope' => '']; }
    public function aiPassCap(string $workspaceId, float $searchCap): float { return $searchCap; }
    public function anthropicProvider(array $config): ?ProviderInterface { return null; }
    public function aiKeyVerdict(string $storageDir): ?array { return null; }
    public function aiKeyVerdictNow(string $storageDir): ?array { return null; }
    public function aiKeyRefusalKept(string $storageDir): ?array { return null; }
    /** The install's Anthropic key (ANTHROPIC_API_KEY) and any key's shape hidden, on one line, at most 300 characters. */
    public function aiKeyScrubbed(string $text): string
    {
        $key = (string) (getenv('ANTHROPIC_API_KEY') ?: '');
        if ($key !== '') { $text = str_replace($key, '[the key]', $text); }
        $text = (string) preg_replace('/sk-ant-[A-Za-z0-9_-]+/', '[a key]', $text);
        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $text)), 0, 300);
    }
    /** The data sources the install's Settings put in force (SelfHostedBoot), else each at its default. */
    public function dataSources(): DataSourceChoice { return InstallSources::current() ?? InstallSources::defaults(); }
}
