<?php
namespace Taphra;

/**
 * View helper that provides URL and request-location utilities to templates.
 *
 * Injected into views automatically when listed in a controller's $helpers array:
 *   public $helpers = ['Location'];
 *
 * Then available in templates as $location->here(), $location->makeUrl(...), etc.
 *
 * All methods read from $_SERVER so they work in both web and CLI-test contexts
 * (provide a mock $_SERVER array in tests).
 */
class LocationHelper extends ViewHelper
{
    /**
     * @param View $view The view this helper is attached to.
     */
    public function __construct(View &$view)
    {
        parent::__construct($view);
    }

    /**
     * Build a URL from a route name/pattern or a raw URL, appending optional query params.
     *
     * When $routeOrUrl begins with 'http' it is treated as an absolute URL and
     * params are appended as a query string.  Otherwise the value is treated as a
     * relative path (e.g. '/users/show') and $absolute controls whether the scheme
     * and host are prepended.
     *
     * @param  string       $routeOrUrl Relative path or absolute URL.
     * @param  array|false  $params     Associative array to encode as a query string.
     * @param  bool         $absolute   Prepend scheme + host to relative paths.
     * @return string
     */
    public function makeUrl(string $routeOrUrl, array|bool $params = false, bool $absolute = false): string
    {
        $url = $routeOrUrl;

        if ($absolute && !$this->isAbsolute($routeOrUrl)) {
            $url = $this->protocol() . '://' . $this->domain() . '/' . ltrim($routeOrUrl, '/');
        }

        if ($params && is_array($params)) {
            $sep  = strpos($url, '?') !== false ? '&' : '?';
            $url .= $sep . http_build_query($params);
        }

        return $url;
    }

    /**
     * Return the current request URI (path + query string, no scheme/host).
     *
     * @return string e.g. '/users/show?page=2'
     */
    public function here(): string
    {
        return Request::uri();
    }

    /**
     * Return the current request scheme ('http' or 'https').
     *
     * @return string
     */
    public function protocol(): string
    {
        return $this->isSecure() ? 'https' : 'http';
    }

    /**
     * Determine whether the current request is served over HTTPS.
     *
     * @return bool
     */
    public function isSecure(): bool
    {
        $https = Request::server('HTTPS', '');
        $port  = (int) Request::server('SERVER_PORT', 80);
        return ($https !== '' && strtolower($https) !== 'off') || $port === 443;
    }

    /**
     * Return the current request host (without port).
     *
     * @return string e.g. 'example.com'
     */
    public function domain(): string
    {
        $host = Request::server('HTTP_HOST', '')
             ?: Request::server('SERVER_NAME', 'localhost');
        // Strip port suffix if present
        return preg_replace('/:\d+$/', '', $host);
    }

    /**
     * Return the raw query string of the current request (without leading '?').
     *
     * @return string e.g. 'page=2&sort=name'
     */
    public function querystring(): string
    {
        return Request::server('QUERY_STRING', '');
    }

    /**
     * Return the full current URL including scheme, host, path, and query string.
     *
     * @return string e.g. 'https://example.com/users?page=2'
     */
    public function current(): string
    {
        $base = $this->protocol() . '://' . $this->domain();
        $uri  = $this->here();
        return $base . ($uri ? '/' . ltrim($uri, '/') : '');
    }

    /**
     * Return the HTTP Referer header value, or an empty string if not set.
     *
     * @return string
     */
    public function referer(): string
    {
        return Request::server('HTTP_REFERER', '');
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    /**
     * @param  string $url
     * @return bool
     */
    private function isAbsolute(string $url): bool
    {
        return preg_match('#^[a-zA-Z][a-zA-Z0-9+\-.]*://#', $url) === 1;
    }
}
