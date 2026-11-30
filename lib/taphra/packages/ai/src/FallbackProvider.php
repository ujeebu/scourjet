<?php
namespace Taphra\Ai;

/**
 * Provider that tries a list of providers in order, falling back on failure.
 *
 * All AiException errors cause the next provider to be tried; other Throwables
 * are re-thrown immediately.
 *
 * Usage:
 *   $provider = AI::fallback('anthropic', 'openai');
 *   $reply    = $provider->complete($messages);
 *
 *   // Or build manually:
 *   $provider = new FallbackProvider([
 *       AI::provider('anthropic'),
 *       AI::provider('openai'),
 *   ]);
 */
class FallbackProvider implements ProviderInterface
{
    /** @var ProviderInterface[] */
    private array $providers;

    /** @var array|null */
    private ?array $outputSchema = null;

    /** @var AiTool[] */
    private array $tools = [];

    /**
     * @param ProviderInterface[] $providers  Ordered list; first is tried first.
     */
    public function __construct(array $providers)
    {
        if (empty($providers)) {
            throw new \InvalidArgumentException('FallbackProvider requires at least one provider.');
        }
        $this->providers = $providers;
    }

    /**
     * The wrapped providers' names, as 'fallback(first,second,...)'.
     */
    public function getName(): string
    {
        return 'fallback(' . implode(',', array_map(fn($p) => $p->getName(), $this->providers)) . ')';
    }

    /**
     * The answer of the first provider that succeeds, tried in order. An AiException moves on
     * to the next provider; any other error is thrown at once.
     *
     * @throws AiException The last provider's error, when every provider failed
     */
    public function complete(array $messages, array $options = []): array
    {
        $lastException = null;
        foreach ($this->providers as $provider) {
            $p = $this->applyOverrides($provider);
            try {
                return $p->complete($messages, $options);
            } catch (AiException $e) {
                $lastException = $e;
            }
        }
        throw $lastException ?? new AiException('All providers in FallbackProvider failed.');
    }

    /**
     * Stream from the first provider that starts answering. A provider that fails before it
     * yields any text is skipped for the next one; a failure after text has been yielded is
     * thrown, since the caller has already received part of that answer.
     */
    public function stream(array $messages, array $options = []): \Generator
    {
        $lastException = null;
        foreach ($this->providers as $provider) {
            $started = false;
            try {
                foreach ($this->applyOverrides($provider)->stream($messages, $options) as $chunk) {
                    if ($chunk !== '' && $chunk !== null) {
                        $started = true;
                    }
                    yield $chunk;
                }
                return;
            } catch (AiException $e) {
                if ($started) {
                    throw $e;
                }
                $lastException = $e;
            }
        }
        throw $lastException ?? new AiException('All providers in FallbackProvider failed.');
    }

    /**
     * The embedding from the first provider that succeeds, tried in order. The output schema
     * and tools set on this instance play no part here.
     *
     * @throws AiException The last provider's error, when every provider failed
     */
    public function embed($input, array $options = [])
    {
        $lastException = null;
        foreach ($this->providers as $provider) {
            try {
                return $provider->embed($input, $options);
            } catch (AiException $e) {
                $lastException = $e;
            }
        }
        throw $lastException ?? new AiException('All providers in FallbackProvider failed.');
    }

    /**
     * The identities of the wrapped providers (see AbstractProvider::cacheIdentity()).
     *
     * @return array<string, mixed>
     */
    public function cacheIdentity(): array
    {
        return [
            'class'     => static::class,
            'providers' => array_map([CachedProvider::class, 'identityOf'], $this->providers),
            'schema'    => $this->outputSchema,
            'tools'     => array_map(static fn($t) => $t instanceof AiTool ? $t->name() : $t, $this->tools),
        ];
    }

    /**
     * Return a copy that sets this output schema on each provider when it is tried.
     */
    public function withOutputSchema(array $schema): ProviderInterface
    {
        $clone               = clone $this;
        $clone->outputSchema = $schema;
        return $clone;
    }

    /**
     * Return a copy that gives these tools to each provider when it is tried.
     */
    public function withTools(array $tools): ProviderInterface
    {
        $clone        = clone $this;
        $clone->tools = $tools;
        return $clone;
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private function applyOverrides(ProviderInterface $provider): ProviderInterface
    {
        if ($this->outputSchema !== null) {
            $provider = $provider->withOutputSchema($this->outputSchema);
        }
        if (!empty($this->tools)) {
            $provider = $provider->withTools($this->tools);
        }
        return $provider;
    }
}
