<?php
namespace Taphra\Ai;

/**
 * AI facade — single entry point for all AI operations.
 *
 *   AI::provider()                     → default provider
 *   AI::provider('anthropic')          → AnthropicProvider
 *   AI::provider('openai')             → OpenAiProvider
 *   AI::provider('ollama')             → OllamaProvider
 *
 *   AI::complete([...messages])        → shorthand on default provider
 *   AI::embed('text')                  → shorthand on default provider
 *   AI::agent()                        → AgentLoop on default provider
 *   AI::conversation('key')            → Conversation instance
 *   AI::fallback('anthropic','openai') → FallbackProvider (tries in order)
 *   AI::withCache('anthropic', 3600)   → CachedProvider (memoizes complete())
 */
class AI
{
    /** @var ProviderInterface[] */
    private static $instances = [];

    /**
     * The provider with this name from ai.yml (the default provider when null), built on first
     * use and then reused. A name other than anthropic, openai or ollama loads the class
     * {Name}Provider, in the global namespace or in Taphra\Ai.
     *
     * @throws AiException When no provider class matches the name
     */
    public static function provider(?string $name = null): ProviderInterface
    {
        $name = $name ?? AiConfig::defaultProvider();

        if (!isset(self::$instances[$name])) {
            self::$instances[$name] = self::make($name);
        }

        return self::$instances[$name];
    }

    /**
     * Send a request to the default provider; see ProviderInterface::complete() for the response.
     */
    public static function complete(array $messages, array $options = []): array
    {
        return self::provider()->complete($messages, $options);
    }

    /**
     * Stream the default provider's answer as text deltas.
     *
     * @return \Generator<int, string>
     */
    public static function stream(array $messages, array $options = []): \Generator
    {
        return self::provider()->stream($messages, $options);
    }

    /**
     * Embed one text or a list of texts with the default provider: one vector for a string, one
     * vector per text for a list.
     */
    public static function embed($input, array $options = [])
    {
        return self::provider()->embed($input, $options);
    }

    /**
     * A new AgentLoop on the named provider, or on the default one when null.
     */
    public static function agent(?string $providerName = null): AgentLoop
    {
        return new AgentLoop(self::provider($providerName));
    }

    /**
     * A Conversation stored under $key in the named backend ('session', 'cache', 'memory' ...).
     * A backend that is not registered falls back to memory.
     */
    public static function conversation(string $key, string $backend = 'session'): Conversation
    {
        return new Conversation($key, $backend);
    }

    /**
     * Return a FallbackProvider that tries the listed providers in order.
     *
     *   $provider = AI::fallback('anthropic', 'openai');
     *   $reply    = $provider->complete($messages);
     */
    public static function fallback(string ...$names): FallbackProvider
    {
        $providers = array_map(fn($n) => self::provider($n), $names);
        return new FallbackProvider($providers);
    }

    /**
     * Return a CachedProvider wrapping the named (or default) provider.
     *
     *   $provider = AI::withCache('anthropic', ttl: 3600);
     *   $reply    = $provider->complete($messages);  // cached for 1 hour
     *
     * @param  string|null  $name   Provider name; null = default
     * @param  int          $ttl    Cache TTL in seconds (0 = no expiry)
     * @param  \Psr\SimpleCache\CacheInterface|null $cache  PSR-16 cache; null = the framework cache when installed
     */
    public static function withCache(?string $name = null, int $ttl = 3600, ?\Psr\SimpleCache\CacheInterface $cache = null): CachedProvider
    {
        return new CachedProvider(self::provider($name), $ttl, $cache);
    }

    /**
     * Configure the AI layer from a plain PHP array — standalone alternative to ai.yml.
     *
     * Mirrors the DataStore::configure() pattern so every package has one consistent
     * bootstrap call when used outside the full Taphra framework.
     *
     *   AI::configure([
     *       'default_provider' => 'anthropic',
     *       'providers' => [
     *           'anthropic' => [
     *               'api_key' => 'sk-ant-...',
     *               'model'   => 'claude-opus-5-5',
     *           ],
     *           'openai' => [
     *               'api_key' => 'sk-...',
     *               'model'   => 'gpt-4o',
     *           ],
     *       ],
     *   ]);
     *
     * ${ENV_VAR} placeholders in values are still resolved against getenv() / $_ENV.
     * Calling configure() resets any cached provider instances.
     *
     * @param array $config  Full ai config array (same shape as ai.yml).
     */
    public static function configure(array $config): void
    {
        AiConfig::setConfigResolver(static fn() => $config);
        self::$instances = [];
    }

    /**
     * Reset cached provider instances (useful in tests).
     */
    public static function reset(): void
    {
        self::$instances = [];
    }

    // ── Factory ───────────────────────────────────────────────────────────────

    private static function make(string $name): ProviderInterface
    {
        $config = AiConfig::provider($name);

        switch ($name) {
            case 'anthropic':
                return new AnthropicProvider($config);
            case 'openai':
                return new OpenAiProvider($config);
            case 'ollama':
                return new OllamaProvider($config);
            default:
                // Allow app-level providers: class must be in global scope or namespaced
                $class = ucfirst($name) . 'Provider';
                if (class_exists($class)) {
                    return new $class($config);
                }
                $nsClass = 'Taphra\\Ai\\' . ucfirst($name) . 'Provider';
                if (class_exists($nsClass)) {
                    return new $nsClass($config);
                }
                throw new AiException("Unknown AI provider: $name");
        }
    }
}
