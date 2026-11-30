<?php
namespace Taphra\Ai\Http;

/**
 * A complete (not streamed) HTTP response: its status code and raw body.
 */
final class HttpResponse
{
    /**
     * A response as the transport received it.
     *
     * @param int    $status HTTP status code
     * @param string $body   Raw response body, as received
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
    ) {
    }
}
