<?php
namespace Taphra\Ai;

/**
 * A structured answer was missing, cut short, declined, or did not match its schema.
 *
 * When the provider did answer (and the call was billed), the exception carries
 * that answer: response() is the provider's normalised response, including its
 * usage, so a caller can still count the call or read the raw text.
 */
class AiStructuredOutputException extends AiException
{
    /** @var array<string, mixed>|null The provider's response whose answer failed the check, when there was one. */
    private ?array $response = null;

    /**
     * A copy of $e that carries $response, keeping its message and code, with $e as the previous exception.
     *
     * @param array<string, mixed> $response The provider's normalised response (content, usage, stop reason, ...)
     */
    public static function withResponse(self $e, array $response): self
    {
        $copy = new self($e->getMessage(), (int) $e->getCode(), $e);
        $copy->response = $response;
        return $copy;
    }

    /**
     * The provider's response whose answer failed the check, or null when the error came before any answer.
     *
     * @return array<string, mixed>|null
     */
    public function response(): ?array
    {
        return $this->response;
    }

    /**
     * The token usage of the failed call (the response's "usage", see Usage::make()), or null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public function usage(): ?array
    {
        $usage = $this->response['usage'] ?? null;
        return is_array($usage) ? $usage : null;
    }
}
