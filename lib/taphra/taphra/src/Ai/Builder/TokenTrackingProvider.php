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
 */
class TokenTrackingProvider implements ProviderInterface
{
    private ProviderInterface $inner;
    private TokenTracker $tracker;

    public function __construct(ProviderInterface $inner, TokenTracker $tracker)
    {
        $this->inner   = $inner;
        $this->tracker = $tracker;
    }

    public function getName(): string
    {
        return $this->inner->getName();
    }

    public function complete(array $messages, array $options = []): array
    {
        $start    = microtime(true);
        $response = $this->inner->complete($messages, $options);
        $this->tracker->add(
            $response['usage']['input_tokens']  ?? 0,
            $response['usage']['output_tokens'] ?? 0,
            microtime(true) - $start
        );
        return $response;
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
        $clone        = clone $this;
        $clone->inner = $this->inner->withOutputSchema($schema);
        return $clone;
    }

    public function withTools(array $tools): ProviderInterface
    {
        $clone        = clone $this;
        $clone->inner = $this->inner->withTools($tools);
        return $clone;
    }
}
