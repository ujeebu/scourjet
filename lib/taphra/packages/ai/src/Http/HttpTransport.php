<?php
namespace Taphra\Ai\Http;

/**
 * Sends provider requests over HTTP.
 *
 * The default is CurlTransport. Swap it with AbstractProvider::withTransport(), for example
 * with FakeTransport in tests, or with your own client (proxy, retry policy, recording).
 */
interface HttpTransport
{
    /**
     * Send a request and return the whole response, whatever its status.
     *
     * @throws \Taphra\Ai\AiException On a connection error (no HTTP response at all)
     */
    public function post(HttpRequest $request): HttpResponse;

    /**
     * Send a request and yield the response body chunk by chunk, as it arrives.
     *
     * When the response status is 400 or more, nothing is yielded: the transport reads the error
     * body and throws HttpStatusException.
     *
     * @return \Generator<int, string>
     * @throws HttpStatusException On an HTTP error status
     * @throws \Taphra\Ai\AiException On a connection error
     */
    public function stream(HttpRequest $request): \Generator;
}
