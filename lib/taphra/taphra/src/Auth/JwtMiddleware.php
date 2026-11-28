<?php
namespace Taphra\Auth;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 middleware that validates a Bearer JWT on every request.
 *
 * On success, the decoded payload is stored as a request attribute so
 * downstream handlers (controllers, other middleware) can read it:
 *
 *   $payload = $request->getAttribute('jwt_payload');
 *   $userId  = $payload['sub'];
 *
 * On failure, returns a 401 JSON (RFC 7807) immediately without calling
 * the inner handler.
 *
 * --- Registration in the pipeline ---
 *
 *   $pipeline = (new MiddlewarePipeline())
 *       ->pipe(new JwtMiddleware(
 *           secret: $_ENV['JWT_SECRET'],
 *           exclude: ['/api/auth/login', '/api/auth/refresh'],
 *       ))
 *       ->pipe(new ActionDispatcherMiddleware());
 *
 * --- Reading the payload in a RestController ---
 *
 *   // Via $_REQUEST (set by this middleware for legacy compatibility):
 *   $userId = $_REQUEST['_jwt']['sub'] ?? null;
 *
 *   // Via the PSR-7 request (when using ActionDispatcherMiddleware):
 *   $payload = $this->request->getAttribute('jwt_payload');
 */
class JwtMiddleware implements MiddlewareInterface
{
    /** @var string */
    private $secret;

    /**
     * URL path prefixes or exact paths that bypass auth.
     * Prefix matching: '/api/auth' covers '/api/auth/login', '/api/auth/refresh', …
     *
     * @var string[]
     */
    private $exclude;

    /** @var string Name of the request attribute where the payload is stored */
    private $attribute;

    /**
     * @param string   $secret     HMAC signing secret (keep in .env / Config)
     * @param string[] $exclude    Path prefixes/exact paths to bypass (no auth required)
     * @param string   $attribute  Request attribute name (default 'jwt_payload')
     */
    public function __construct(string $secret, array $exclude = [], string $attribute = 'jwt_payload')
    {
        $this->secret    = $secret;
        $this->exclude   = $exclude;
        $this->attribute = $attribute;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();

        // Check exclusion list — prefix match
        foreach ($this->exclude as $prefix) {
            if ($path === $prefix || strpos($path, rtrim($prefix, '/') . '/') === 0) {
                return $handler->handle($request);
            }
        }

        $authHeader = $request->getHeaderLine('Authorization');

        if (!$authHeader || strncmp($authHeader, 'Bearer ', 7) !== 0) {
            return $this->error(401, 'Authorization header missing or not a Bearer token.');
        }

        $token = substr($authHeader, 7);

        try {
            $payload = Jwt::decode($token, $this->secret);
        } catch (\RuntimeException $e) {
            return $this->error(401, $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            return $this->error(401, 'Malformed token.');
        }

        // Store payload as PSR-7 request attribute
        $request = $request->withAttribute($this->attribute, $payload);

        // Also inject into $_REQUEST for controllers that don't have access to
        // the PSR-7 request object directly
        $_REQUEST['_jwt'] = $payload;

        return $handler->handle($request);
    }

    /**
     * Build an RFC 7807 401 response.
     */
    private function error(int $status, string $detail): ResponseInterface
    {
        $factory = new Psr17Factory();
        $body    = $factory->createStream((string) json_encode([
            'type'   => 'about:blank',
            'title'  => 'Unauthorized',
            'status' => $status,
            'detail' => $detail,
        ]));

        return $factory->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withBody($body);
    }
}
