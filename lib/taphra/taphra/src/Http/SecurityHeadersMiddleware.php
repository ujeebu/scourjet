<?php
namespace Taphra\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Adds standard security headers to every response.
 *
 * Default headers applied:
 *   X-Content-Type-Options: nosniff
 *   X-Frame-Options: SAMEORIGIN
 *   Referrer-Policy: strict-origin-when-cross-origin
 *   Content-Security-Policy: default-src 'self'
 *   X-XSS-Protection: 1; mode=block
 *
 * Override or disable individual headers via the constructor:
 *
 *   new SecurityHeadersMiddleware([
 *       'Content-Security-Policy' => "default-src 'self'; script-src 'self' cdn.example.com",
 *       'X-Frame-Options'         => 'DENY',
 *       'Permissions-Policy'      => 'geolocation=()',   // extra header
 *   ]);
 *
 *   // Disable a default header by setting it to null or false:
 *   new SecurityHeadersMiddleware(['X-XSS-Protection' => null]);
 */
class SecurityHeadersMiddleware implements MiddlewareInterface
{
    /** @var array<string, string|null> */
    private $headers;

    /** @var array<string, string> */
    private static $defaults = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options'        => 'SAMEORIGIN',
        'Referrer-Policy'        => 'strict-origin-when-cross-origin',
        'Content-Security-Policy'=> "default-src 'self'",
        'X-XSS-Protection'       => '1; mode=block',
    ];

    /**
     * @param array<string, string|null> $overrides  Header name → value; null disables the header.
     */
    public function __construct(array $overrides = [])
    {
        $this->headers = array_merge(self::$defaults, $overrides);
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $response = $handler->handle($request);

        foreach ($this->headers as $name => $value) {
            if ($value === null || $value === false) {
                // Remove if the response already has it
                $response = $response->withoutHeader($name);
                continue;
            }
            $response = $response->withHeader($name, (string) $value);
        }

        return $response;
    }

    /**
     * Return the full set of headers this instance will apply.
     * Null values indicate headers that will be removed/skipped.
     *
     * @return array<string, string|null>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }
}
