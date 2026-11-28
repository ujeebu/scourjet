<?php
namespace Taphra\Ai;

/**
 * Provider decorator that caches complete() responses.
 *
 * Identical message arrays and options produce the same cache key, so
 * repeated calls with the same prompt skip the API call entirely.
 *
 * Caching is applied to complete() only. stream() and embed() always
 * delegate to the underlying provider.
 *
 * Usage:
 *   $provider = AI::withCache('anthropic', ttl: 3600);
 *   $reply    = $provider->complete($messages);   // cached for 1 hour
 *
 *   // Or build manually:
 *   $provider = new CachedProvider(AI::provider('anthropic'), ttl: 300);
 *
 * Requires the Taphra Cache layer. When the cache is unavailable the call
 * falls through to the underlying provider silently.
 */
class CachedProvider implements ProviderInterface
{
    private ProviderInterface $inner;
    private int $ttl;

    public function __construct(ProviderInterface $provider, int $ttl = 3600)
    {
        $this->inner = $provider;
        $this->ttl   = $ttl;
    }

    public function getName(): string
    {
        return 'cached(' . $this->inner->getName() . ')';
    }

    public function complete(array $messages, array $options = []): array
    {
        $key = 'ai_cache_' . md5(serialize([$messages, $options, $this->inner->getName()]));

        try {
            $cache = \Taphra\Cache\Cache::getInstance();
            return $cache->remember($key, $this->ttl, fn() => $this->inner->complete($messages, $options));
        } catch (\Throwable $e) {
            // Cache unavailable — fall through
            return $this->inner->complete($messages, $options);
        }
    }

    public function stream(array $messages, array $options = []): \Generator
    {
        return $this->inner->stream($messages, $options);
    }

    public function embed($input, array $options = [])
    {
        return $this->inner->embed($input, $options);
    }

    public function withOutputSchema(array $schema): ProviderInterface
    {
        return new self($this->inner->withOutputSchema($schema), $this->ttl);
    }

    public function withTools(array $tools): ProviderInterface
    {
        return new self($this->inner->withTools($tools), $this->ttl);
    }
}
