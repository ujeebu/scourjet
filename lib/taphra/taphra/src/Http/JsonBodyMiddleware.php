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
 * Non-JSON requests are passed through unchanged.
 */
class JsonBodyMiddleware implements MiddlewareInterface
{
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $contentType = $request->getHeaderLine('Content-Type');

        if (strpos($contentType, 'application/json') !== false) {
            $raw     = (string) $request->getBody();
            $decoded = json_decode($raw, true);

            if (json_last_error() === JSON_ERROR_NONE && $decoded !== null) {
                $request = $request->withParsedBody($decoded);
            }
        }

        return $handler->handle($request);
    }
}
