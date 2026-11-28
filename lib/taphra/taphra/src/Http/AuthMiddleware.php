<?php
namespace Taphra\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Auth;

/**
 * PSR-15 authentication gate middleware.
 *
 * Blocks unauthenticated requests with a 401 JSON response.
 * Paths that start with any of the $publicPaths prefixes are allowed through
 * without authentication.
 *
 * On success, attaches `user_id` and `user` to the request as PSR-7 attributes
 * so downstream middleware and controllers can read them:
 *
 *   $userId = $request->getAttribute('user_id');
 *   $user   = $request->getAttribute('user');
 *
 * Relies on the Auth facade — configure the driver before the pipeline runs:
 *
 *   Auth::setDriver(new \Taphra\Auth\SessionAuth());
 *   // or for JWT:
 *   Auth::setDriver(new \Taphra\Auth\JwtAuth(['secret' => getenv('JWT_SECRET')]));
 */
class AuthMiddleware implements MiddlewareInterface
{
    /** @var string[] */
    private $publicPaths;

    /**
     * @param string[] $publicPaths URI prefixes that skip authentication.
     */
    public function __construct(array $publicPaths = [])
    {
        $this->publicPaths = $publicPaths;
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $uri = $request->getUri()->getPath();

        foreach ($this->publicPaths as $prefix) {
            if (strpos($uri, $prefix) === 0) {
                return $handler->handle($request);
            }
        }

        if (!Auth::check()) {
            $factory = new Psr17Factory();
            return $factory->createResponse(401)
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('WWW-Authenticate', 'Bearer realm="Taphra"')
                ->withBody($factory->createStream(json_encode([
                    'error'   => 'Unauthorized',
                    'message' => 'Authentication required.',
                ])));
        }

        return $handler->handle(
            $request
                ->withAttribute('user_id', Auth::id())
                ->withAttribute('user', Auth::user())
        );
    }
}
