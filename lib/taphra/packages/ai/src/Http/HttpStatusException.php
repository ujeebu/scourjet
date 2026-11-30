<?php
namespace Taphra\Ai\Http;

use Taphra\Ai\AiException;

/**
 * Raised by a transport when a streamed response comes back with an HTTP error status.
 * It carries the status and the error body so the provider can report the provider's own message.
 */
class HttpStatusException extends AiException
{
    /**
     * The message shows the status and the first 500 characters of the body; the whole body
     * stays in $responseBody.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $responseBody,
    ) {
        parent::__construct("HTTP $status: " . self::excerpt($responseBody));
    }

    /**
     * The trimmed body, cut to 500 characters with "..." when longer.
     */
    private static function excerpt(string $body): string
    {
        $body = trim($body);
        return strlen($body) > 500 ? substr($body, 0, 500) . '...' : $body;
    }
}
