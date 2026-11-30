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
 * Only access tokens pass (Jwt::isAccessToken()): a token whose token_use
 * claim is "refresh" (or anything but "access") gets a 401, so the refresh
 * endpoint must be listed in $exclude and check Jwt::isRefreshToken() itself.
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
 * --- Reading the payload ---
 *
 *   // In middleware after this one (PSR-7 request attribute):
 *   $payload = $request->getAttribute('jwt_payload');
 *
 *   // In a controller (null when no token was verified for this request):
 *   $payload = JwtMiddleware::payload();
 *   $userId  = $payload['sub'] ?? null;
 *
 * Never read $_REQUEST['_jwt']: a client can send that parameter itself.
 * (This middleware removes any _jwt the request carries and sets it only
 * after a token is verified, for older code.)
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

    /** @var array<string, mixed>|null The payload verified for the current request. */
    private static ?array $verified = null;

    /** The payload of the token verified for this request, or null. */
    public static function payload(): ?array
    {
        return self::$verified;
    }

    /**
     * Forget the verified payload and any client-sent _jwt parameter. Runs at
     * the start of process(), on the default entry and between worker requests.
     */
    public static function reset(): void
    {
        self::$verified = null;
        unset($_REQUEST['_jwt'], $_GET['_jwt'], $_POST['_jwt']);
    }

    /**
     * @param string   $secret     HMAC signing secret, at least 32 bytes (keep in .env / Config)
     * @param string[] $exclude    Path prefixes/exact paths to bypass (no auth required)
     * @param string   $attribute  Request attribute name (default 'jwt_payload')
     * @throws \InvalidArgumentException When the secret is shorter than 32 bytes.
     */
    public function __construct(string $secret, array $exclude = [], string $attribute = 'jwt_payload')
    {
        Jwt::assertSecret($secret);
        $this->secret    = $secret;
        $this->exclude   = $exclude;
        $this->attribute = $attribute;
    }

    /**
     * Let excluded paths through untouched; otherwise require a valid Bearer
     * access token, store its payload (request attribute, payload()) and pass
     * on. A missing, invalid, expired or refresh token gets a 401 problem+json
     * response and the inner handler does not run.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // A client-supplied ?_jwt[sub]=1 must never look like a verified token,
        // on excluded paths too.
        self::reset();

        // The path the request is dispatched on (never a client-supplied __Uu__
        // that differs from it), matched on whole segments.
        $path = \Taphra\Http\RoutePath::fromRequest($request);
        foreach ($this->exclude as $prefix) {
            if (\Taphra\Http\RoutePath::isUnder($path, (string) $prefix)) {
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

        // A refresh token is only good at the refresh endpoint (list it in
        // $exclude); here it would be a long-lived access token.
        if (!Jwt::isAccessToken($payload)) {
            return $this->error(401, 'The token is not an access token.');
        }

        // Store payload as PSR-7 request attribute
        $request = $request->withAttribute($this->attribute, $payload);

        // For controllers (JwtMiddleware::payload()); $_REQUEST['_jwt'] is
        // kept for older code and is only ever set here, after verification.
        self::$verified   = $payload;
        $_REQUEST['_jwt'] = self::$verified;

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
