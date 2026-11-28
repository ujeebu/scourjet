<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Style\SymfonyStyle;
use Taphra\Ai\AiConfig;

/**
 * Interactive first-run wizard that creates app/Config/ai.yml when it doesn't exist.
 *
 * Used by AiBuildCommand and AiFixCommand. Call ensureAiConfig() right after
 * the project-root check, before AI::provider() is called.
 */
trait AiBootstrapTrait
{
    /**
     * Ensure app/Config/ai.yml exists and AiConfig is wired for the current process.
     *
     * Returns true if the config is (now) available; false if the user aborted,
     * in which case the calling command should return Command::FAILURE.
     */
    private function ensureAiConfig(SymfonyStyle $io, string $projectRoot): bool
    {
        $aiYml = $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Config' . DIRECTORY_SEPARATOR . 'ai.yml';

        if (file_exists($aiYml)) {
            return true;
        }

        $io->newLine();
        $io->writeln('  <fg=yellow>No AI configuration found</> <fg=gray>(app/Config/ai.yml)</>');
        $io->writeln('  <fg=gray>Quick setup — answer three questions and you\'re ready.</>');
        $io->newLine();

        // ── Provider ──────────────────────────────────────────────────────────
        $provider = $io->choice('  AI provider', ['anthropic', 'openai', 'ollama'], 'anthropic');

        $envVarMap = [
            'anthropic' => 'ANTHROPIC_API_KEY',
            'openai'    => 'OPENAI_API_KEY',
            'ollama'    => null,
        ];

        $defaultModelMap = [
            'anthropic' => 'claude-opus-4-6',
            'openai'    => 'gpt-4o',
            'ollama'    => 'llama3',
        ];

        $envVar  = $envVarMap[$provider] ?? null;
        $apiKey  = '';
        $baseUrl = '';

        if ($provider === 'ollama') {
            $baseUrl = $io->ask('  Ollama base URL', 'http://localhost:11434') ?? 'http://localhost:11434';
        } else {
            // Check environment first
            $existing = getenv($envVar) ?: ($_ENV[$envVar] ?? '');
            if ($existing) {
                $io->writeln("  <info>✓</info> Found <options=bold>$envVar</> already set in environment.");
                $apiKey = $existing;
            } else {
                $apiKey = $io->askHidden("  $envVar (input hidden)") ?? '';
                if (trim($apiKey) === '') {
                    $io->warning('No API key entered — aborting AI configuration.');
                    return false;
                }
            }
        }

        $model = $io->ask('  Model', $defaultModelMap[$provider]) ?? $defaultModelMap[$provider];

        // ── Write app/Config/ai.yml ───────────────────────────────────────────
        $configDir = $projectRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Config';
        if (!is_dir($configDir)) {
            mkdir($configDir, 0755, true);
        }

        file_put_contents($aiYml, $this->buildAiYaml($provider, $model, $envVar, $baseUrl));
        $io->writeln('  <info>✓</info> Created app/Config/ai.yml');

        // ── Persist API key to .env ───────────────────────────────────────────
        if ($envVar && !getenv($envVar) && $apiKey !== '') {
            $envPath    = $projectRoot . DIRECTORY_SEPARATOR . '.env';
            $envContent = file_exists($envPath) ? file_get_contents($envPath) : '';

            if (strpos($envContent, $envVar) === false) {
                $envContent  = rtrim($envContent) . "\n{$envVar}={$apiKey}\n";
                file_put_contents($envPath, $envContent);
                $io->writeln("  <info>✓</info> Added $envVar to .env");
            }

            // Make it available in the current process
            putenv("{$envVar}={$apiKey}");
            $_ENV[$envVar] = $apiKey;
        }

        // ── Wire AiConfig for the current process ─────────────────────────────
        // Build a resolved config array so AiConfig doesn't need to re-read the file.
        $providerCfg = $provider === 'ollama'
            ? ['base_url' => $baseUrl, 'model' => $model]
            : ['api_key' => $apiKey, 'model' => $model, 'max_tokens' => 4096];

        $configArray = [
            'default_provider' => $provider,
            'providers'        => [$provider => $providerCfg],
        ];

        AiConfig::setConfigResolver(fn() => $configArray);

        $io->newLine();
        return true;
    }

    /**
     * Generate ai.yml content for the given provider.
     */
    private function buildAiYaml(string $provider, string $model, ?string $envVar, string $baseUrl): string
    {
        if ($provider === 'ollama') {
            return <<<YAML
default_provider: ollama
providers:
  ollama:
    base_url: "{$baseUrl}"
    model: {$model}
YAML;
        }

        $placeholder = '${' . $envVar . '}';

        return <<<YAML
default_provider: {$provider}
providers:
  {$provider}:
    api_key: "{$placeholder}"
    model: {$model}
    max_tokens: 4096
YAML;
    }
}
