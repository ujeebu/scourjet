<?php

namespace App\Lib\I18n;

use App\Lib\Account\Edition;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The public pages' languages in the address (hosted edition): /fr/... and /es/... answer the page that English has at
 * the same address without the prefix (Lang::localized: the landing page, Why ScourJet, the examples, the usage policy,
 * the waitlist, sign-up and sign-in, and the two forms), in that language. The prefix is taken off before the route guard
 * and the gate run, so every later check reads the page's own path, and the language is set for the views. Any other
 * address keeps English, and an unknown /fr/... is not a route (404). Nothing is read from a cookie or Accept-Language,
 * and nothing redirects. Self-hosted: English only.
 */
final class LocaleRoutes implements MiddlewareInterface
{
    /** The request attribute that holds the page's language. */
    public const ATTRIBUTE = 'sj.lang';

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $locale = Lang::SOURCE;
        $q = $request->getQueryParams();
        $routed = isset($q['__Uu__']) && is_string($q['__Uu__']) ? $q['__Uu__'] : ltrim($request->getUri()->getPath(), '/');
        [$asked, $rest] = Lang::split($routed);
        if ($asked !== Lang::SOURCE && Edition::isHosted() && Lang::localized($rest, $request->getMethod()) && self::asRequested($request, $routed)) {
            $locale = $asked;
            $request = self::without($request, $rest);
        }
        Lang::set($locale);
        try {
            return $handler->handle($request->withAttribute(self::ATTRIBUTE, $locale));
        } finally {
            Lang::set(Lang::SOURCE);   // what runs after the page (and the next request in tests) is English again
        }
    }

    /** The routed path is the one the client asked for (RouteGuard::asRequested's rule), when the server says which. */
    private static function asRequested(ServerRequestInterface $r, string $routed): bool
    {
        $uri = $r->getServerParams()['REQUEST_URI'] ?? null;
        if (!is_string($uri) || $uri === '') { return true; }
        $norm = static fn(string $p): string => '/' . trim((string) preg_replace('#/+#', '/', $p), '/');
        $asked = explode('?', $uri, 2)[0];
        return $norm($routed) === $norm($asked) || $norm($routed) === $norm(rawurldecode($asked));
    }

    /** The same request for $path: the router's parameter, the URI's path and the server's REQUEST_URI without the prefix. */
    private static function without(ServerRequestInterface $r, string $path): ServerRequestInterface
    {
        $q = $r->getQueryParams();
        $q['__Uu__'] = ltrim($path, '/');
        $server = $r->getServerParams();
        if (isset($server['REQUEST_URI']) && is_string($server['REQUEST_URI'])) {
            $query = explode('?', $server['REQUEST_URI'], 2)[1] ?? null;
            $server['REQUEST_URI'] = $path . ($query !== null ? '?' . $query : '');
            $_SERVER['REQUEST_URI'] = $server['REQUEST_URI'];
        }
        $_GET['__Uu__'] = $q['__Uu__'];
        $out = (new ServerRequest($r->getMethod(), $r->getUri()->withPath($path), $r->getHeaders(), $r->getBody(), $r->getProtocolVersion(), $server))
            ->withQueryParams($q)->withCookieParams($r->getCookieParams())->withUploadedFiles($r->getUploadedFiles())
            ->withParsedBody($r->getParsedBody());
        foreach ($r->getAttributes() as $k => $v) { $out = $out->withAttribute($k, $v); }
        return $out;
    }
}
