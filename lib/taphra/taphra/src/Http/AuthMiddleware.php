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
 * Paths at or below one of the $publicPaths are allowed through without
 * authentication, matching whole segments: '/login' covers '/login' and
 * '/login/reset' but not '/loginanything'. The path is the one the request is
 * dispatched on (RoutePath), so a client-supplied __Uu__ cannot make a check
 * look at one path while another one runs.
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
     * @param string[] $publicPaths Paths that skip authentication, with everything below them.
     */
    public function __construct(array $publicPaths = [])
    {
        $this->publicPaths = $publicPaths;
    }

    /**
     * Let public paths through as they are; otherwise answer 401 (JSON, with
     * WWW-Authenticate) when Auth::check() fails, or pass the request on with
     * the user_id and user attributes set.
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $path = RoutePath::fromRequest($request);

        foreach ($this->publicPaths as $prefix) {
            if (RoutePath::isUnder($path, (string) $prefix)) {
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
