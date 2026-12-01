<?php
namespace App\Lib\Local;

use App\Lib\Clock;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The self-hosted edition's front door: one local admin, always a password. It sits in the pipeline where HostedGate does,
 * runs whenever the edition is not hosted and the gate is active (LocalConfig::active: production always; development only
 * with SCOURJET_LOCAL_GATE=1), and checks every request in this order:
 *
 *  1. Forwarded headers: dropped unless the peer is a trusted proxy by exact address (ProxyTrust); then whether the browser
 *     used https.
 *  2. Host: compared exactly with the configured names (HostPolicy): 400 otherwise. X-Forwarded-Host is never read.
 *  3. Its state (the setup state, the app key, the sessions): one that cannot be read answers 503 to everything (fail closed).
 *  4. Every write (any method but GET, HEAD and OPTIONS), sign-in and setup-token redemption included: the Origin must be the
 *     configured origin, a wrong one refused outright; with none, Sec-Fetch-Site must say same-origin (403). Then the CSRF
 *     token (X-CSRF-Token or the _csrf field, as sj.js sends it) bound to the session cookie's id (403). GET routes change
 *     nothing. The CLI never comes through HTTP.
 *  5. The session: a signed cookie (SignedCookie; __Host-sj_local, Secure, over https; sj_local over plain http on
 *     loopback), Path /, no Domain, HttpOnly, SameSite=Strict, 14 days, and listed server side (SessionList: sign-out ends
 *     it, a password change or `scourjet logout-all` ends all, live streams at their next reconnect).
 *     - /setup and /setup/*: only until setup is done, then "not found" for good (SetupController checks the setup session).
 *     - /login: once setup is done; before, to /setup.
 *     - /health, /privacy and /robots.txt (GET): open.
 *     - Everything else: before setup, to /setup; after, an admin session or /login?next= (HTMX: HX-Redirect; the API,
 *       JSON and the live stream: 401).
 *  6. A signed-in write that starts a pass or a plan: refused while maintenance is on ("ScourJet is being updated"); a new
 *     search, refused while the AI or a way to read pages is missing (LocalKeys::missing(); setup's "Later": the demo and
 *     every page stay open).
 * Then the action runs with LocalSession set, and the gate writes the cookie it asked for (a visitor with none gets a
 * pre-sign-in one on /setup and /login, for the form's CSRF token). Answers say no-store unless they set their own caching.
 */
final class LocalGate implements MiddlewareInterface
{
    public const COOKIE = 'sj_local';
    public const SECURE_COOKIE = '__Host-sj_local';
    public const PRE_TTL = 2 * 3600;

    private const OPEN = ['/health', '/privacy', '/robots.txt'];

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!LocalConfig::active()) {
            return $handler->handle($request);
        }
        $proxies = ProxyTrust::fromConfig();
        $server = $request->getServerParams();
        $remote = (string) ($server['REMOTE_ADDR'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
        // What the proxy said, from the request's headers (the server's variables carry the same where it fills them).
        foreach (['X-Forwarded-Proto' => 'HTTP_X_FORWARDED_PROTO', 'X-Forwarded-For' => 'HTTP_X_FORWARDED_FOR'] as $hdr => $var) {
            if ($request->hasHeader($hdr)) { $server[$var] = $request->getHeaderLine($hdr); }
        }
        // 1. Forwarded headers only from a trusted proxy, for this request and for everything that reads $_SERVER after it.
        foreach ($proxies->droppedHeaders($remote) as $h) { $request = $request->withoutHeader($h); }
        $_SERVER = $proxies->scrub($_SERVER);
        $server = $proxies->scrub(['REMOTE_ADDR' => $remote] + $server);
        $https = $proxies->isHttps($server);
        $scheme = $https ? 'https' : 'http';

        // 2. Host.
        // One Host: the request built from the server's variables can carry the same one twice; two that differ are refused.
        $hosts = array_values(array_unique(array_map('trim', $request->getHeader('Host'))));
        $host = count($hosts) === 1 ? $hosts[0] : ($hosts === [] ? (string) ($server['HTTP_HOST'] ?? '') : '');
        $cfg = LocalConfig::hosts();
        if (!HostPolicy::hostAllowed($host, $scheme, $cfg)) {
            return self::plain(400, 'ScourJet does not answer on this address. Open it at the address the installer printed.');
        }

        // 3. The state; unreadable: closed.
        $now = Clock::now();
        try {
            $signer = new SignedCookie(LocalConfig::appKey());
            $setup = SetupState::app();
            $initialized = $setup->initialized();
            $raw = $signer->open(self::cookieValue($request, $https), $now);
            $claims = $raw;
            if ($claims !== null && $claims['k'] === 'admin' && (!$initialized || !SessionList::app()->has((string) $claims['sid'], $now))) { $claims = null; }
            if ($claims !== null && $claims['k'] === 'setup' && ($initialized || !$setup->setupSessionValid((string) $claims['sid'], $now))) { $claims = null; }
        } catch (\Throwable $e) {
            \App\Lib\Production\ErrorLog::line('SJ local gate: its state cannot be read (' . $e::class . '): every request is refused');
            return self::plain(503, 'ScourJet cannot read its sign-in state, so it is closed. The server log says why.');
        }

        $method = strtoupper($request->getMethod());
        $path = self::path($request);
        $write = !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);

        // 4. Writes: Origin, then the CSRF token of the cookie's own session.
        if ($write) {
            $origin = $request->hasHeader('Origin') ? $request->getHeaderLine('Origin') : null;
            $site = $request->hasHeader('Sec-Fetch-Site') ? $request->getHeaderLine('Sec-Fetch-Site') : null;
            if (!HostPolicy::originAllowed($origin, $site, HostPolicy::expectedOrigin($host, $scheme, $cfg))) {
                return self::answer($request, $path, 403, 'This request came from another site, so ScourJet refused it.');
            }
            if ($raw === null || !$signer->csrfOk((string) $raw['sid'], self::csrfToken($request))) {
                return self::answer($request, $path, 403, 'This form expired. Reload the page and try again.');
            }
        }

        // 5. Where the request may go.
        $pre = null;
        if ($path === '/setup' || str_starts_with($path, '/setup/')) {
            if ($initialized) { return self::answer($request, $path, 404, 'Not found'); }
            if ($claims === null && !$write) { $pre = self::preClaims($now); }
        } elseif ($path === '/login') {
            if (!$initialized) { return self::redirect($request, $path, '/setup'); }
            if (!$write && ($claims['k'] ?? null) === 'admin') { return self::redirect($request, $path, '/'); }
            if ($claims === null && !$write) { $pre = self::preClaims($now); }
        } elseif (!(in_array($path, self::OPEN, true) && !$write)) {
            if (!$initialized) { return self::redirect($request, $path, '/setup', 'Finish setup first.'); }
            if (($claims['k'] ?? null) !== 'admin') { return self::toLogin($request, $path); }
        }

        // 6. Nothing new starts during maintenance, nor a new search without its keys.
        if ($write && ($claims['k'] ?? null) === 'admin') {
            $body = $request->getParsedBody();
            $body = is_array($body) ? $body : (array) $_POST;
            if (Maintenance::startsWork($method, $path, $body) && Maintenance::app()->isOn()) {
                return self::refuseStart($request, $path, $body, 'maintenance', Maintenance::MESSAGE);
            }
            if ($path === '/searches' && LocalKeys::missing() !== []) {
                return self::refuseStart($request, $path, $body, 'keys_missing', 'Add your keys first.');
            }
        }

        LocalSession::begin($claims ?? $pre, $signer, $proxies->client($server));
        try {
            $response = $handler->handle($request);
            $issue = LocalSession::pending();
            $end = LocalSession::ending();
        } finally {
            LocalSession::clear();
        }
        if ($end) {
            $response = $response->withAddedHeader('Set-Cookie', self::cookieName($https) . '=deleted; Max-Age=0' . self::attrs($https));
        } elseif (($set = $issue ?? $pre) !== null) {
            $response = $response->withAddedHeader('Set-Cookie', self::cookieName($https) . '=' . $signer->seal($set)
                . '; Max-Age=' . max(1, $set['exp'] - $now) . self::attrs($https));
        }
        if (!$response->hasHeader('Cache-Control')) { $response = $response->withHeader('Cache-Control', 'no-store'); }
        return $response;
    }

    /** The request path, from the router's __Uu__ parameter (real server and tests) or the URI, as the dispatcher routes it. */
    public static function path(ServerRequestInterface $r): string
    {
        $q = $r->getQueryParams();
        $p = isset($q['__Uu__']) && is_string($q['__Uu__']) ? $q['__Uu__'] : $r->getUri()->getPath();
        return '/' . trim($p, '/');
    }

    public static function cookieName(bool $https): string
    {
        return $https ? self::SECURE_COOKIE : self::COOKIE;
    }

    private static function attrs(bool $https): string
    {
        return '; Path=/; HttpOnly; SameSite=Strict' . ($https ? '; Secure' : '');
    }

    /** @return array{k: string, sid: string, exp: int} */
    private static function preClaims(int $now): array
    {
        return ['k' => 'pre', 'sid' => SignedCookie::newSid(), 'exp' => $now + self::PRE_TTL];
    }

    /** The cookie of this scheme only: over https the __Host- one, over http the plain one. */
    private static function cookieValue(ServerRequestInterface $r, bool $https): string
    {
        $name = self::cookieName($https);
        $c = $r->getCookieParams()[$name] ?? null;
        if (is_string($c) && $c !== '') { return $c; }
        foreach (explode(';', $r->getHeaderLine('Cookie')) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === $name) { return $v; }
        }
        return '';
    }

    private static function csrfToken(ServerRequestInterface $r): string
    {
        $t = $r->getHeaderLine('X-CSRF-Token');
        if ($t !== '') { return $t; }
        $b = $r->getParsedBody();
        if (is_array($b) && is_string($b['_csrf'] ?? null)) { return $b['_csrf']; }
        return is_string($_POST['_csrf'] ?? null) ? $_POST['_csrf'] : '';
    }

    private static function isApi(ServerRequestInterface $r, string $path): bool
    {
        return $path === '/v2' || str_starts_with($path, '/v2/') || $path === '/mcp' || str_ends_with($path, '.json') || $path === '/notifications'
            || str_contains($r->getHeaderLine('Accept'), 'application/json') || str_contains($r->getHeaderLine('Accept'), 'text/event-stream')
            || preg_match('#^/datasets/[^/]+/stream$#', $path) === 1;
    }

    private static function toLogin(ServerRequestInterface $r, string $path): ResponseInterface
    {
        $q = $r->getQueryParams();
        unset($q['__Uu__']);
        $next = $r->getMethod() === 'GET' && $path !== '/' && $r->getHeaderLine('HX-Request') === ''
            ? '?next=' . rawurlencode($path . ($q === [] ? '' : '?' . http_build_query($q))) : '';
        return self::redirect($r, $path, '/login' . $next, 'Sign in first.');
    }

    private static function redirect(ServerRequestInterface $r, string $path, string $to, string $apiText = 'Sign in first.'): ResponseInterface
    {
        $f = new Psr17Factory();
        if ($r->getHeaderLine('HX-Request') !== '') { return $f->createResponse(200)->withHeader('HX-Redirect', $to)->withHeader('Cache-Control', 'no-store'); }
        if (self::isApi($r, $path)) { return self::answer($r, $path, 401, $apiText); }
        return $f->createResponse(302)->withHeader('Location', $to)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * A start refused (maintenance, keys missing): a new search goes back to Home with what was typed and the reason, a
     * search's action back to its page with the reason (?err=), anything else gets the sentence.
     * @param array<string,mixed> $body
     */
    private static function refuseStart(ServerRequestInterface $r, string $path, array $body, string $why, string $text): ResponseInterface
    {
        if ($path === '/searches') { return self::redirect($r, $path, \App\Controllers\SearchesController::backUrl($why, $body), $text); }
        if (($ds = Maintenance::datasetOf($path)) !== '') { return self::redirect($r, $path, '/datasets/' . rawurlencode($ds) . '?err=' . $why, $text); }
        return self::answer($r, $path, 503, $text);
    }

    private static function answer(ServerRequestInterface $r, string $path, int $status, string $text): ResponseInterface
    {
        if (self::isApi($r, $path)) {
            $f = new Psr17Factory();
            return $f->createResponse($status)->withHeader('Content-Type', 'application/problem+json')->withHeader('Cache-Control', 'no-store')
                ->withBody($f->createStream((string) json_encode(['type' => 'about:blank', 'title' => $text, 'status' => $status])));
        }
        return self::plain($status, $text);
    }

    private static function plain(int $status, string $text): ResponseInterface
    {
        $f = new Psr17Factory();
        return $f->createResponse($status)->withHeader('Content-Type', 'text/plain; charset=utf-8')->withHeader('Cache-Control', 'no-store')
            ->withBody($f->createStream($text));
    }
}
