<?php
namespace App\Lib\Production;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A page a person can read for an error answer that has none. The framework answers an unknown
 * address, a search that is not there (or not this account's) and a refused page with a bare
 * status and an empty body, so the browser showed its own blank error page with no way back.
 *
 * Only for a browser opening a page: a GET or HEAD that accepts text/html, not an HTMX request
 * (the HTMX failure toast handles those), not the API, not a stream, a download or a file. An
 * answer that already has a page of its own (an HTML document) passes unchanged, and so does any
 * status other than 403, 404 and 405 (a 500 in production is ErrorShield's, which uses page(500)). Styled with the app's own stylesheets, so it follows
 * the edition's look (hosted: the Ujeebu theme and lockup).
 */
final class ErrorPages implements MiddlewareInterface
{
    private const STATUSES = [403, 404, 405];

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $status = $response->getStatusCode();
        if (!in_array($status, self::STATUSES, true) || !self::wantsPage($request)) {
            return $response;
        }
        $body = (string) $response->getBody();
        if (stripos($body, '<html') !== false || stripos($body, '<!doctype') !== false) {
            return $response;
        }
        $f = new Psr17Factory();
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8')->withHeader('Cache-Control', 'no-store')
            ->withBody($f->createStream(self::page($status, !self::hasSession($request))));
    }

    /** The request carries a session cookie (read from the parsed cookies, else the Cookie header). */
    private static function hasSession(ServerRequestInterface $r): bool
    {
        $name = (string) \App\Lib\Edition\Extensions::accounts()->sessionCookie();
        if ($name === '') { return false; }   // an edition without sign-in has no session
        if (($r->getCookieParams()[$name] ?? '') !== '') { return true; }
        return preg_match('/(?:^|;\s*)' . preg_quote($name, '/') . '=[^;\s]+/', $r->getHeaderLine('Cookie')) === 1;
    }

    /** A browser opening a page (not HTMX, the API, a stream, a download or a static file). */
    public static function wantsPage(ServerRequestInterface $r): bool
    {
        if (!in_array(strtoupper($r->getMethod()), ['GET', 'HEAD'], true)) { return false; }
        if ($r->getHeaderLine('HX-Request') !== '') { return false; }
        if (!str_contains($r->getHeaderLine('Accept'), 'text/html')) { return false; }
        $q = $r->getQueryParams();
        $path = '/' . trim(isset($q['__Uu__']) ? (string) $q['__Uu__'] : $r->getUri()->getPath(), '/');
        if (str_ends_with($path, '/stream') || str_ends_with($path, '/export')) { return false; }
        if ($path === '/v2' || str_starts_with($path, '/v2/') || $path === '/mcp') { return false; }   // the API answers with problems (ApiGate)
        return preg_match('/\.[a-z0-9]{2,5}$/i', $path) !== 1;
    }

    /** The page for a status: its own heading, one sentence, one way back ($noSession: the request carried no session cookie). */
    public static function page(int $status, bool $noSession = false): string
    {
        [$title, $head, $text] = match ($status) {
            403 => ['Not allowed', 'You can\'t open this page', 'This page belongs to another account, or your session ended. Sign in again if you were signed out.'],
            500 => ['Something went wrong', 'Something went wrong', ErrorShield::SENTENCE],
            default => ['Page not found', 'This page isn\'t here', 'The address may be mistyped, or the search was deleted or belongs to another account.'],
        };
        $hosted = self::hosted();
        // Hosted and no session (the gate has let go of the identity by now, so the cookie says it):
        // the way back is the home page, not a list that asks to sign in first.
        $signedOut = $hosted && $noSession;
        $h = static fn(string $v): string => htmlspecialchars($v, ENT_COMPAT, 'UTF-8');
        $v = static fn(string $file): string => (string) (@filemtime(dirname(__DIR__, 2) . '/Static/css/' . $file) ?: '1');
        $logo = '<a class="logo" href="/"><svg viewBox="0 0 120 120" aria-hidden="true"><path class="logo-wedge" d="M60 60 L60 10 A50 50 0 0 1 103.3 35 Z"/>'
            . '<circle class="logo-ring" cx="60" cy="60" r="50" stroke-width="10"/><circle class="logo-ring" cx="60" cy="60" r="28" stroke-width="8"/>'
            . '<circle class="logo-dot" cx="60" cy="60" r="9"/></svg>scourjet</a>';
        $by = $hosted
            ? '<a class="by-uj lockup" href="https://ujeebu.com" target="_blank" rel="noopener">by <img class="uj-logo" src="/img/ujeebu-logo.png" alt="Ujeebu" width="59" height="14"></a>'
            : '<a class="by-uj" href="https://ujeebu.com" target="_blank" rel="noopener">by ujeebu</a>';
        return '<!DOCTYPE html><html lang="en"' . ($hosted ? ' data-edition="hosted"' : '') . '><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $h($title) . ' · ScourJet</title>'
            . '<link rel="icon" type="image/svg+xml" href="/favicon.svg">'
            . '<link rel="stylesheet" href="/css/sj.css?v=' . $v('sj.css') . '">'
            . ($hosted ? implode('', array_map(static fn(string $css): string => '<link rel="stylesheet" href="' . $h($css) . '">', \App\Lib\Edition\Extensions::pages()->look()['stylesheets'])) : '')
            . '</head><body class="errpage"><header class="err-top">' . $logo . $by . '</header>'
            . '<main class="err-main" id="main-content"><section class="err-card" aria-labelledby="err-title">'
            . '<p class="err-code n">Error ' . $status . '</p><h1 id="err-title">' . $h($head) . '</h1><p>' . $h($text) . '</p>'
            . '<p class="err-actions">' . ($signedOut ? '<a class="btn primary" href="/">Go to ScourJet</a>' : '<a class="btn primary" href="/searches">Go to your searches</a>') . '</p>'
            . '</section></main></body></html>';
    }

    private static function hosted(): bool
    {
        try {
            return \App\Lib\Account\Edition::isHosted();
        } catch (\Throwable) {
            return false;
        }
    }
}
