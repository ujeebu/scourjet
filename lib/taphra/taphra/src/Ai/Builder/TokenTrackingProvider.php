<?php
namespace Taphra\Ai\Builder;

use Taphra\Ai\ProviderInterface;
use Taphra\Ai\AiTool;

/**
 * Transparent provider wrapper that forwards every call to an inner provider
 * and records token usage in a shared TokenTracker.
 *
 * Because withTools() / withOutputSchema() clone this wrapper (keeping the
 * same TokenTracker reference), all calls made by AgentLoop and
 * StructuredOutput are automatically captured.
 *
 * Default options (for example ['model' => 'gpt-4o'] from --model) are
 * merged into every complete() and stream() call; options passed to a
 * call win over the defaults.
 */
class TokenTrackingProvider implements ProviderInterface
{
    private ProviderInterface $inner;
    private TokenTracker $tracker;
    private array $defaultOptions;

    /**
     * Wrap $inner and report the usage of every complete() call to $tracker. $defaultOptions
     * are merged under each call's own options.
     */
    public function __construct(ProviderInterface $inner, TokenTracker $tracker, array $defaultOptions = [])
    {
        $this->inner          = $inner;
        $this->tracker        = $tracker;
        $this->defaultOptions = $defaultOptions;
    }

    /** Options merged into every call. */
    public function defaultOptions(): array
    {
        return $this->defaultOptions;
    }

    /**
     * The inner provider's name.
     */
    public function getName(): string
    {
        return $this->inner->getName();
    }

    /**
     * Forward to the inner provider with the default options merged in, then add the call's
     * input and output tokens and its duration to the tracker.
     */
    public function complete(array $messages, array $options = []): array
    {
        $start    = microtime(true);
        $response = $this->inner->complete($messages, array_merge($this->defaultOptions, $options));
        $this->tracker->add(
            $response['usage']['input_tokens']  ?? 0,
            $response['usage']['output_tokens'] ?? 0,
            microtime(true) - $start
        );
        return $response;
    }

    /**
     * Forward to the inner provider with the default options merged in. Streamed calls are not
     * counted, since the stream reports no usage.
     */
    public function stream(array $messages, array $options = []): \Generator
    {
        return $this->inner->stream($messages, array_merge($this->defaultOptions, $options));
    }

    /**
     * Forward to the inner provider. Embeddings are not counted and get no default options.
     */
    public function embed($input, array $options = [])
    {
        return $this->inner->embed($input, $options);
    }

    /**
     * Return a copy over the inner provider with this output schema, recording into the same tracker.
     */
    public function withOutputSchema(array $schema): ProviderInterface
    {
        $clone        = clone $this;
        $clone->inner = $this->inner->withOutputSchema($schema);
        return $clone;
    }

    /**
     * Return a copy over the inner provider with these tools, recording into the same tracker.
     */
    public function withTools(array $tools): ProviderInterface
    {
        $clone        = clone $this;
        $clone->inner = $this->inner->withTools($tools);
        return $clone;
    }
}
