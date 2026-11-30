<?php
namespace Taphra\Ai;

/**
 * Provider decorator that caches complete() responses.
 *
 * The cache key covers everything that changes the answer: the messages,
 * the call's options, and the provider's identity (class, model and other
 * settings, output schema, tools; see AbstractProvider::cacheIdentity()).
 * Repeated calls with the same request skip the API call entirely.
 *
 * Caching is applied to complete() only. stream() and embed() always
 * delegate to the underlying provider.
 *
 * Usage:
 *   $provider = AI::withCache('anthropic', ttl: 3600);
 *   $reply    = $provider->complete($messages);   // cached for 1 hour
 *
 *   // Any PSR-16 cache (Symfony Cache, a Redis or APCu adapter, ...):
 *   $provider = new CachedProvider(AI::provider('anthropic'), 300, $psr16Cache);
 *
 * Which cache is used: the PSR-16 cache passed to the constructor; without
 * one, the Taphra framework cache when the framework is installed; without
 * either, nothing is cached and every call goes to the provider. A cache
 * that fails is skipped the same way. Errors from the provider itself are
 * never retried or hidden.
 */
class CachedProvider implements ProviderInterface
{
    private ProviderInterface $inner;
    private int $ttl;

    /** @var \Psr\SimpleCache\CacheInterface|null */
    private ?object $cache;

    /** @var array<mixed>|null output schema set through withOutputSchema() (part of the key) */
    private ?array $schema = null;

    /** @var array<mixed> tools set through withTools() (part of the key) */
    private array $tools = [];

    /**
     * @param ProviderInterface                    $provider  Provider to wrap.
     * @param int                                  $ttl       Seconds to keep a response; 0 = no expiry.
     * @param \Psr\SimpleCache\CacheInterface|null $cache     PSR-16 cache; null = framework cache when present.
     */
    public function __construct(ProviderInterface $provider, int $ttl = 3600, ?\Psr\SimpleCache\CacheInterface $cache = null)
    {
        $this->inner = $provider;
        $this->ttl   = $ttl;
        $this->cache = $cache;
    }

    /**
     * The wrapped provider's name, as 'cached(name)'.
     */
    public function getName(): string
    {
        return 'cached(' . $this->inner->getName() . ')';
    }

    /**
     * The cached response for this exact request, else the wrapped provider's response, which
     * is then cached for $ttl seconds. Errors from the provider are thrown and never cached; a
     * cache that fails is skipped and the provider is called directly.
     */
    public function complete(array $messages, array $options = []): array
    {
        $key = 'ai_cache_' . hash('sha256', serialize(self::normalize([$messages, $options, self::identityOf($this->inner)])));

        if ($this->cache !== null) {
            return $this->completeWithPsr16($this->cache, $key, $messages, $options);
        }

        $frameworkCache = $this->frameworkCache();
        if ($frameworkCache === null) {
            return $this->inner->complete($messages, $options);
        }

        $found  = false;
        $cached = null;
        try {
            $cached = $frameworkCache->read($key);
            $found  = is_array($cached);
        } catch (\Throwable $e) {
            // Cache unavailable: call the provider directly.
        }
        if ($found) {
            return $cached;
        }

        $reply = $this->inner->complete($messages, $options);
        try {
            $frameworkCache->write($key, $reply, max(0, $this->ttl));
        } catch (\Throwable $e) {
            // Could not store the reply: return it uncached.
        }
        return $reply;
    }

    /**
     * What makes a provider answer differently, for the cache key: its
     * cacheIdentity() when it has one (every built-in provider), else its
     * class and name plus the output schema and tools set through this
     * decorator.
     *
     * @return array<string, mixed>
     */
    public static function identityOf(ProviderInterface $provider): array
    {
        if ($provider instanceof self) {
            return ['cached' => self::identityOf($provider->inner), 'schema' => $provider->schema, 'tools' => $provider->tools];
        }
        if (method_exists($provider, 'cacheIdentity')) {
            return (array) $provider->cacheIdentity();
        }
        return ['class' => get_class($provider), 'name' => $provider->getName()];
    }

    /** Objects (tools, closures in a config) become their class name: serialize() would fail or vary. */
    private static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map([self::class, 'normalize'], $value);
        }
        if ($value instanceof AiTool) {
            return ['tool' => $value->name(), 'description' => $value->description(), 'input' => $value->inputSchema()];
        }
        if ($value instanceof \JsonSerializable) {
            return self::normalize($value->jsonSerialize());
        }
        return is_object($value) ? get_class($value) : $value;
    }

    /**
     * complete() through the PSR-16 cache given to the constructor. A TTL of 0 is stored as
     * null (no expiry), since PSR-16 reads 0 as already expired.
     */
    private function completeWithPsr16(object $cache, string $key, array $messages, array $options): array
    {
        try {
            $cached = $cache->get($key);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (\Throwable $e) {
            // Cache unavailable: call the provider directly.
        }

        $reply = $this->inner->complete($messages, $options);
        try {
            // PSR-16 treats a TTL of 0 as "already expired"; null means no expiry.
            $cache->set($key, $reply, $this->ttl > 0 ? $this->ttl : null);
        } catch (\Throwable $e) {
            // Could not store the reply: return it uncached.
        }
        return $reply;
    }

    /**
     * The Taphra framework cache, or null when the framework is not
     * installed or its cache cannot be created.
     */
    private function frameworkCache(): ?object
    {
        if (!class_exists('Taphra\\Cache\\Cache')) {
            return null;
        }
        try {
            return \Taphra\Cache\Cache::getInstance();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Stream from the wrapped provider. Streams are never cached.
     */
    public function stream(array $messages, array $options = []): \Generator
    {
        return $this->inner->stream($messages, $options);
    }

    /**
     * Embed with the wrapped provider. Embeddings are never cached.
     */
    public function embed($input, array $options = [])
    {
        return $this->inner->embed($input, $options);
    }

    /**
     * Return a cached provider over the wrapped provider with this output schema set. The
     * schema is part of the cache key, so structured and plain answers never mix.
     */
    public function withOutputSchema(array $schema): ProviderInterface
    {
        $clone         = new self($this->inner->withOutputSchema($schema), $this->ttl, $this->cache);
        $clone->tools  = $this->tools;
        $clone->schema = $schema;
        return $clone;
    }

    /**
     * Return a cached provider over the wrapped provider with these tools set. The tools (name,
     * description, input schema) are part of the cache key.
     */
    public function withTools(array $tools): ProviderInterface
    {
        $clone         = new self($this->inner->withTools($tools), $this->ttl, $this->cache);
        $clone->schema = $this->schema;
        $clone->tools  = (array) self::normalize($tools);
        return $clone;
    }
}
