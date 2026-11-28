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

    public function getName(): string
    {
        return 'fallback(' . implode(',', array_map(fn($p) => $p->getName(), $this->providers)) . ')';
    }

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

    public function stream(array $messages, array $options = []): \Generator
    {
        $lastException = null;
        foreach ($this->providers as $provider) {
            $p = $this->applyOverrides($provider);
            try {
                // Attempt to start the stream; failures during iteration are not caught.
                return $p->stream($messages, $options);
            } catch (AiException $e) {
                $lastException = $e;
            }
        }
        throw $lastException ?? new AiException('All providers in FallbackProvider failed.');
    }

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

    public function withOutputSchema(array $schema): ProviderInterface
    {
        $clone               = clone $this;
        $clone->outputSchema = $schema;
        return $clone;
    }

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
