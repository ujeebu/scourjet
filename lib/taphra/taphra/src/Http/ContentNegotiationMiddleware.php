<?php
namespace Taphra\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Content negotiation middleware.
 *
 * Inspects the Accept request header and attaches a 'preferred_format'
 * attribute to the request so downstream controllers can adapt their output:
 *
 *   'json'  — Accept contains application/json (and no text/html preference)
 *   'html'  — Accept contains text/html, or is absent/wildcard
 *
 * If the response from the next handler has no Content-Type set and the
 * preferred format is JSON, this middleware sets Content-Type: application/json.
 *
 * Controllers that want format-aware responses can read:
 *   $request->getAttribute('preferred_format')  // 'json' | 'html'
 */
class ContentNegotiationMiddleware implements MiddlewareInterface
{
    /**
     * Set the 'preferred_format' attribute and pass the request on; a JSON
     * client's response gets Content-Type: application/json when the handler
     * set none.
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $accept = strtolower($request->getHeaderLine('Accept'));
        $format = $this->negotiate($accept);

        $request  = $request->withAttribute('preferred_format', $format);
        $response = $handler->handle($request);

        // If the handler left Content-Type unset and client prefers JSON, set it.
        if ($format === 'json' && $response->getHeaderLine('Content-Type') === '') {
            $response = $response->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        return $response;
    }

    /**
     * 'json' or 'html' for a lower-cased Accept header: the media types are
     * tried by q value, highest first, and the first of application/json,
     * text/html, text/* or *\/* decides. Anything else gives 'html'.
     */
    private function negotiate(string $accept): string
    {
        if ($accept === '') {
            return 'html';
        }

        // Parse quality values (q=...)
        $types = [];
        foreach (explode(',', $accept) as $part) {
            $part  = trim($part);
            $q     = 1.0;
            $parts = explode(';', $part);
            $mime  = trim(array_shift($parts));
            foreach ($parts as $param) {
                $param = trim($param);
                if (strpos($param, 'q=') === 0) {
                    $q = (float) substr($param, 2);
                }
            }
            $types[$mime] = $q;
        }

        arsort($types);

        foreach (array_keys($types) as $mime) {
            if ($mime === 'application/json') {
                return 'json';
            }
            if ($mime === 'text/html' || $mime === '*/*' || $mime === 'text/*') {
                return 'html';
            }
        }

        return 'html';
    }
}
