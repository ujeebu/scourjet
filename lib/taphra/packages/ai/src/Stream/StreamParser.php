<?php
namespace Taphra\Ai\Stream;

/**
 * Turns a streamed response body, fed chunk by chunk, into decoded JSON events.
 *
 * Chunks can split a line or an event anywhere: a parser keeps the incomplete tail until the
 * next chunk completes it.
 */
interface StreamParser
{
    /**
     * Feed one chunk and return the events it completes.
     *
     * @return list<array<string, mixed>>
     */
    public function feed(string $chunk): array;

    /**
     * Signal the end of the body and return any event still pending.
     *
     * @return list<array<string, mixed>>
     */
    public function finish(): array;

    /**
     * True once the stream has said it is complete (for example SSE "data: [DONE]").
     */
    public function done(): bool;
}
