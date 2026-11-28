<?php
namespace App\Lib\Edition;

use App\Lib\Account\Edition;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};

/**
 * The edition's front door in the app's pipeline, after the route guard and before the dispatcher: the middleware the
 * accounts point gives, in order (self-hosted, the install's LocalGate; hosted, the session, the form token, the sign-in,
 * each id's owner, the API's key). Self-hosted, a path of the overlay's routes that a hosted request of this process
 * added (EditionRoutes::outOfEdition) is "not found" first, as it would be without them.
 */
final class EditionGate implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!Edition::isHosted() && EditionRoutes::outOfEdition($request->getMethod(), self::path($request))) {
            $f = new Psr17Factory();
            return $f->createResponse(404)->withHeader('Content-Type', 'text/plain; charset=utf-8')->withBody($f->createStream('Not found'));
        }
        $next = $handler;
        foreach (array_reverse(Extensions::accounts()->middleware()) as $m) {
            $next = new class($m, $next) implements RequestHandlerInterface {
                public function __construct(private readonly MiddlewareInterface $m, private readonly RequestHandlerInterface $next) {}
                public function handle(ServerRequestInterface $request): ResponseInterface { return $this->m->process($request, $this->next); }
            };
        }
        return $next->handle($request);
    }

    /** The request path, from the router's __Uu__ parameter (the real server and the tests) or the URI. */
    public static function path(ServerRequestInterface $r): string
    {
        $q = $r->getQueryParams();
        $p = isset($q['__Uu__']) ? (string) $q['__Uu__'] : $r->getUri()->getPath();
        return '/' . trim($p, '/');
    }
}
