<?php
namespace Taphra\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Cross-Origin Resource Sharing (CORS) middleware.
 *
 * For a preflight request (OPTIONS with an Access-Control-Request-Method
 * header), returns a 204 immediately with the appropriate CORS headers.
 * Every other request, a plain OPTIONS included, goes to the next handler and
 * gets the CORS headers on its response. With a list of origins (not '*')
 * the headers depend on the request's Origin, so every response also carries
 * Vary: Origin for shared caches.
 *
 * Options (constructor array keys):
 *   origins  (array|string) — allowed origins, default ['*']
 *   methods  (array)        — allowed methods, default standard set
 *   headers  (array)        — allowed request headers
 *   max_age  (int)          — preflight cache seconds, default 3600
 */
class CorsMiddleware implements MiddlewareInterface
{
    /** @var string[] */
    private $allowedOrigins;
    /** @var string[] */
    private $allowedMethods;
    /** @var string[] */
    private $allowedHeaders;
    /** @var int */
    private $maxAge;

    /**
     * @param array<string, mixed> $options origins, methods, headers, max_age (see the class comment).
     */
    public function __construct(array $options = [])
    {
        $this->allowedOrigins = isset($options['origins'])
            ? (array) $options['origins']
            : ['*'];
        $this->allowedMethods = $options['methods']
            ?? ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];
        $this->allowedHeaders = $options['headers']
            ?? ['Content-Type', 'Authorization', 'X-Requested-With'];
        $this->maxAge = (int) ($options['max_age'] ?? 3600);
    }

    /**
     * Answer a preflight (OPTIONS with Access-Control-Request-Method) with a
     * 204 response (the inner handler does not run); pass other requests on
     * and add the CORS headers to their response.
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $origin = $request->getHeaderLine('Origin');

        // Preflight: return 204 immediately without calling the inner handler
        if (strtoupper($request->getMethod()) === 'OPTIONS' && $request->hasHeader('Access-Control-Request-Method')) {
            $factory  = new Psr17Factory();
            $response = $factory->createResponse(204);
            return $this->addCorsHeaders($response, $origin);
        }

        $response = $handler->handle($request);
        return $this->addCorsHeaders($response, $origin);
    }

    /**
     * Add the Access-Control-* headers: Allow-Origin is * when '*' is allowed,
     * else the request's Origin when it is listed. An origin that is not
     * listed gets no CORS headers, so the browser blocks the response. With a
     * list of origins, Vary: Origin is added either way.
     */
    private function addCorsHeaders(ResponseInterface $response, string $origin): ResponseInterface
    {
        $wildcard    = in_array('*', $this->allowedOrigins, true);
        $allowOrigin = $wildcard
            ? '*'
            : (in_array($origin, $this->allowedOrigins, true) ? $origin : '');
        if (!$wildcard) {
            $response = self::varyOnOrigin($response);
        }

        if ($allowOrigin === '') {
            return $response;
        }

        return $response
            ->withHeader('Access-Control-Allow-Origin', $allowOrigin)
            ->withHeader('Access-Control-Allow-Methods', implode(', ', $this->allowedMethods))
            ->withHeader('Access-Control-Allow-Headers', implode(', ', $this->allowedHeaders))
            ->withHeader('Access-Control-Max-Age', (string) $this->maxAge);
    }

    /** Add Origin to the response's Vary header unless it is already there (or Vary is *). */
    private static function varyOnOrigin(ResponseInterface $response): ResponseInterface
    {
        foreach ($response->getHeader('Vary') as $line) {
            foreach (explode(',', $line) as $name) {
                $name = strtolower(trim($name));
                if ($name === 'origin' || $name === '*') {
                    return $response;
                }
            }
        }
        return $response->withAddedHeader('Vary', 'Origin');
    }
}
