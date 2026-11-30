<?php
namespace Taphra\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\L10n;

/**
 * Detects and sets the active locale before the controller executes.
 *
 * Detection priority (first match wins):
 *   1. URL query parameter  (?lang=fr)        — explicit user override
 *   2. Cookie               (taphra_locale)  — remembered preference
 *   3. Accept-Language      (request header)  — browser preference
 *   4. Config default       (app.locale)      — site fallback
 *
 * The resolved locale is stored in a cookie so subsequent requests skip
 * Accept-Language negotiation entirely. It is also available to controllers
 * via the PSR-7 request attribute "locale".
 *
 * Supported locales can be restricted via the constructor or by setting
 * app.supported_locales in app.yml. An empty list means "accept any locale".
 *
 * ── Add to your PSR-15 pipeline before ActionDispatcherMiddleware ─────────────
 *
 *   // Accept any locale the browser sends:
 *   $pipeline->pipe(new LocaleMiddleware());
 *
 *   // Restrict to specific locales; drop to fallback for anything else:
 *   $pipeline->pipe(new LocaleMiddleware(['en', 'fr', 'es', 'de']));
 *
 *   // Disable cookie persistence (e.g. for stateless APIs):
 *   $pipeline->pipe(new LocaleMiddleware([], false));
 *
 * ── Read in a controller ──────────────────────────────────────────────────────
 *
 *   $locale = $this->request->getAttribute('locale');   // e.g. "fr"
 *   L10n::locale();                                     // same value
 */
class LocaleMiddleware implements MiddlewareInterface
{
    /** Cookie name used to persist locale preference. */
    const COOKIE_NAME = 'taphra_locale';

    /** Query parameter name for explicit locale override. */
    const QUERY_PARAM = 'lang';

    /** @var string[] Allowlist of locale tags; empty = accept all */
    private $supported;

    /** @var bool Persist the resolved locale in a Set-Cookie header */
    private $setCookie;

    /** @var int Cookie Max-Age in seconds (default: 1 year) */
    private $cookieTtl;

    /**
     * @param string[] $supported  Optional allowlist, e.g. ['en', 'fr', 'es']
     * @param bool     $setCookie  Whether to emit a Set-Cookie header
     * @param int      $cookieTtl  Cookie lifetime in seconds
     */
    public function __construct(array $supported = [], bool $setCookie = true, int $cookieTtl = 31536000)
    {
        $this->supported = $supported;
        $this->setCookie = $setCookie;
        $this->cookieTtl = $cookieTtl;

        // Merge supported locales from app config if no explicit list given
        if (empty($this->supported) && class_exists('Taphra\\Config', false)) {
            $cfgList = \Taphra\Config::get('app.supported_locales', []);
            if (is_array($cfgList)) {
                $this->supported = $cfgList;
            }
        }
    }

    /**
     * Detect the locale, make it the active L10n locale and the request's
     * "locale" attribute, then (when enabled) remember it in a cookie on the
     * response.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $locale = $this->detect($request);

        L10n::setLocale($locale);

        // Expose via request attribute for controllers / downstream middleware
        $request = $request->withAttribute('locale', $locale);

        $response = $handler->handle($request);

        if ($this->setCookie) {
            $response = $response->withAddedHeader(
                'Set-Cookie',
                sprintf(
                    '%s=%s; Path=/; Max-Age=%d; SameSite=Lax',
                    self::COOKIE_NAME,
                    rawurlencode($locale),
                    $this->cookieTtl
                )
            );
        }

        return $response;
    }

    // =========================================================================
    // Detection logic
    // =========================================================================

    private function detect(ServerRequestInterface $request): string
    {
        // 1. Explicit query parameter (?lang=fr)
        $params = $request->getQueryParams();
        if (!empty($params[self::QUERY_PARAM])) {
            $candidate = $this->normalise((string) $params[self::QUERY_PARAM]);
            if ($this->isAccepted($candidate)) {
                return $candidate;
            }
        }

        // 2. Persisted cookie
        $cookies = $request->getCookieParams();
        if (!empty($cookies[self::COOKIE_NAME])) {
            $candidate = $this->normalise((string) $cookies[self::COOKIE_NAME]);
            if ($this->isAccepted($candidate)) {
                return $candidate;
            }
        }

        // 3. Accept-Language header negotiation
        $header = $request->getHeaderLine('Accept-Language');
        if ($header !== '') {
            foreach ($this->parseAcceptLanguage($header) as $tag) {
                $full = $this->normalise($tag);
                if ($this->isAccepted($full)) {
                    return $full;
                }
                // Try language-only prefix: fr_CA → fr
                $lang = explode('_', $full)[0];
                if ($lang !== $full && $this->isAccepted($lang)) {
                    return $lang;
                }
            }
        }

        // 4. Config/L10n default
        return L10n::locale();
    }

    /**
     * Parse an Accept-Language header value and return locale tags sorted by
     * descending q-factor.
     *
     * "fr-CA,fr;q=0.9,en-US;q=0.8,en;q=0.7"  →  ['fr-CA', 'fr', 'en-US', 'en']
     *
     * @return string[]
     */
    private function parseAcceptLanguage(string $header): array
    {
        $weighted = [];
        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $segments = explode(';', $part);
            $tag      = trim($segments[0]);
            $q        = 1.0;
            foreach (array_slice($segments, 1) as $param) {
                $param = trim($param);
                if (strncasecmp($param, 'q=', 2) === 0) {
                    $q = (float) substr($param, 2);
                }
            }
            $weighted[] = [$tag, $q];
        }
        usort($weighted, static function (array $a, array $b): int {
            return $b[1] <=> $a[1];
        });
        return array_column($weighted, 0);
    }

    /**
     * Normalise a locale tag to internal underscore form and strip
     * any characters that are not alphanumeric or underscore.
     */
    private function normalise(string $tag): string
    {
        return (string) preg_replace('/[^a-zA-Z0-9_]/', '', str_replace('-', '_', trim($tag)));
    }

    /**
     * Return true if $locale is in the supported list (or no list is configured).
     * Also accepts a language-only prefix when the full locale is in the list
     * (e.g. list has "fr_FR" and candidate is "fr").
     */
    private function isAccepted(string $locale): bool
    {
        if ($locale === '' || !\Taphra\L10n::isValidLocale($locale)) {
            return false;
        }
        if (empty($this->supported)) {
            return true;
        }
        foreach ($this->supported as $s) {
            $s = $this->normalise((string) $s);
            if ($s === $locale) {
                return true;
            }
            // "fr" is accepted when "fr_FR" is in the list
            if (strpos($s, '_') !== false && explode('_', $s)[0] === $locale) {
                return true;
            }
        }
        return false;
    }
}
