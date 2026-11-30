<?php
namespace Taphra\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Parses a JSON request body and attaches the decoded value as the parsed body.
 *
 * Only acts when the Content-Type header contains 'application/json'.
 * Non-JSON requests are passed through unchanged, and so is a JSON body
 * that is not an object or an array (a bare 5, "text", true or null).
 */
class JsonBodyMiddleware implements MiddlewareInterface
{
    /**
     * Decode a JSON object or array body into the parsed body (as arrays) and
     * pass the request on. Invalid JSON and a scalar or null JSON value are
     * left unparsed (a PSR-7 parsed body must be an array or an object); no
     * error response is sent.
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $contentType = $request->getHeaderLine('Content-Type');

        if (\Taphra\Request::isJsonContentType($contentType)) {
            $raw     = (string) $request->getBody();
            $decoded = json_decode($raw, true);

            if (is_array($decoded)) {
                $request = $request->withParsedBody($decoded);
            }
        }

        return $handler->handle($request);
    }
}
