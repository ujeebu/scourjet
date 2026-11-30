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
 *   X-XSS-Protection: 0   (the old browser filter caused leaks; 0 turns it off)
 *   Strict-Transport-Security: max-age=31536000   (HTTPS requests only)
 *
 * The FrontController entry sends the same headers except the CSP, which would
 * block the inline styles and scripts existing pages use (see
 * sendDefaultHeaders()); set one in app.yml under security_headers.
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
 *   new SecurityHeadersMiddleware(['X-Frame-Options' => null]);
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
        'X-XSS-Protection'       => '0',
    ];

    /** Sent on HTTPS requests only. */
    public const HSTS = 'max-age=31536000';

    /**
     * @param array<string, string|null> $overrides  Header name → value; null disables the header.
     */
    public function __construct(array $overrides = [])
    {
        $this->headers = array_merge(self::$defaults, $overrides);
    }

    /**
     * Run the request, then set the configured headers on the response,
     * replacing any value the handler set (a disabled header is removed).
     * HSTS is added on HTTPS unless it was configured explicitly.
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $response = $handler->handle($request);

        $headers = $this->headers;
        if (!array_key_exists('Strict-Transport-Security', $headers) && self::isHttps($request->getServerParams())) {
            $headers['Strict-Transport-Security'] = self::HSTS;
        }

        foreach ($headers as $name => $value) {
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
     * Send the security headers on the FrontController entry (index.php without
     * the PSR-15 pipeline): the defaults without the CSP, HSTS on HTTPS, then
     * app.security_headers from app.yml (a name with null or false drops it).
     * Headers the app has already set are left alone.
     */
    public static function sendDefaultHeaders(): void
    {
        if (headers_sent() || PHP_SAPI === 'cli') {
            return;
        }
        $headers = self::$defaults;
        unset($headers['Content-Security-Policy']);
        if (self::isHttps($_SERVER)) {
            $headers['Strict-Transport-Security'] = self::HSTS;
        }
        $configured = \Taphra\Config::get('app.security_headers', []);
        if (is_array($configured)) {
            $headers = array_merge($headers, $configured);
        }

        $already = [];
        foreach (headers_list() as $line) {
            $already[strtolower(trim(explode(':', $line, 2)[0]))] = true;
        }
        foreach ($headers as $name => $value) {
            if ($value === null || $value === false || isset($already[strtolower((string) $name)])) {
                continue;
            }
            header($name . ': ' . $value);
        }
    }

    /**
     * Whether the request came over HTTPS: HTTPS=on, port 443, or an
     * X-Forwarded-Proto: https header from a proxy in app.trusted_proxies.
     *
     * @param array<string, mixed> $server  $_SERVER or PSR-7 server params
     */
    public static function isHttps(array $server): bool
    {
        $https = strtolower((string) ($server['HTTPS'] ?? ''));
        if (($https !== '' && $https !== 'off') || (string) ($server['SERVER_PORT'] ?? '') === '443') {
            return true;
        }
        if (strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')) !== 'https') {
            return false;
        }
        $proxies = \Taphra\Config::get('app.trusted_proxies', []);
        $proxies = is_array($proxies) ? array_values(array_map('strval', $proxies)) : [];
        return $proxies !== [] && \Taphra\Request::ipInRanges((string) ($server['REMOTE_ADDR'] ?? ''), $proxies);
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
