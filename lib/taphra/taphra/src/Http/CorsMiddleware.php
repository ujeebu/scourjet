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
 * For OPTIONS preflight requests, returns a 204 immediately with the
 * appropriate CORS headers. For all other methods, it passes the request
 * to the next handler and appends CORS headers to the response.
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

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $origin = $request->getHeaderLine('Origin');

        // Preflight: return 204 immediately without calling the inner handler
        if (strtoupper($request->getMethod()) === 'OPTIONS') {
            $factory  = new Psr17Factory();
            $response = $factory->createResponse(204);
            return $this->addCorsHeaders($response, $origin);
        }

        $response = $handler->handle($request);
        return $this->addCorsHeaders($response, $origin);
    }

    private function addCorsHeaders(ResponseInterface $response, string $origin): ResponseInterface
    {
        $allowOrigin = in_array('*', $this->allowedOrigins, true)
            ? '*'
            : (in_array($origin, $this->allowedOrigins, true) ? $origin : '');

        if ($allowOrigin === '') {
            return $response;
        }

        return $response
            ->withHeader('Access-Control-Allow-Origin', $allowOrigin)
            ->withHeader('Access-Control-Allow-Methods', implode(', ', $this->allowedMethods))
            ->withHeader('Access-Control-Allow-Headers', implode(', ', $this->allowedHeaders))
            ->withHeader('Access-Control-Max-Age', (string) $this->maxAge);
    }
}
