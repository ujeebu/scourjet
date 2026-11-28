<?php
namespace Taphra\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\RequestId;

/**
 * Request correlation ID middleware.
 *
 * Reads the `X-Request-ID` header from the incoming request (if present) or
 * generates a new 16-character hex ID, then:
 *
 *  - Stores the ID in `RequestId` so every log entry for this request
 *    automatically carries the same `rid` field.
 *  - Stores it in `$_SERVER['HTTP_X_REQUEST_ID']` so non-PSR-15 code paths
 *    (controllers, legacy helpers) can read it without injecting this object.
 *  - Passes the request downstream with the ID set as a `request_id` attribute.
 *  - Adds `X-Request-ID` to the response so clients and proxies can correlate
 *    their logs with the server's.
 *
 * ## Position in the pipeline
 *
 * Place this as early as possible — before any middleware that logs:
 *
 *   $pipeline = (new MiddlewarePipeline())
 *       ->pipe(new RequestIdMiddleware())     // ← first
 *       ->pipe(new CorsMiddleware())
 *       ->pipe(new RateLimitMiddleware(...))
 *       ->pipe(new ActionDispatcherMiddleware());
 *
 * ## Accessing the ID downstream
 *
 *   // From a PSR-15 handler via the request attribute:
 *   $id = $request->getAttribute('request_id');
 *
 *   // From anywhere else (controllers, services, log callbacks):
 *   $id = RequestId::get();
 *
 * ## FrankenPHP worker mode
 *
 * Reset the ID at the top of the worker loop so each request starts fresh:
 *
 *   while (frankenphp_handle_request(function () {
 *       RequestId::reset();
 *       // ... dispatch ...
 *   }));
 */
class RequestIdMiddleware implements MiddlewareInterface
{
    /**
     * Header name to read from the request and write to the response.
     * Override via constructor to match your infrastructure (e.g. 'X-Correlation-ID').
     *
     * @var string
     */
    private $headerName;

    /**
     * @param string $headerName  Header name (default 'X-Request-ID').
     */
    public function __construct(string $headerName = 'X-Request-ID')
    {
        $this->headerName = $headerName;
    }

    /**
     * {@inheritdoc}
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Adopt upstream ID when present; generate a fresh one otherwise.
        $id = $request->getHeaderLine($this->headerName);
        if ($id === '') {
            $id = bin2hex(random_bytes(8));
        }

        // Make the ID available everywhere for the duration of this request.
        RequestId::set($id);
        $_SERVER['HTTP_X_REQUEST_ID'] = $id;

        $response = $handler->handle(
            $request->withAttribute('request_id', $id)
        );

        return $response->withHeader($this->headerName, $id);
    }
}
