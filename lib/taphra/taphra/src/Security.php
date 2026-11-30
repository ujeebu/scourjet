<?php
namespace Taphra;

/*
Taphra (https://github.com/taphra/taphra)
*/

/**
 * Security utilities: input sanitisation, XSS cleaning, CSRF protection, and CSP nonces.
 *
 * All methods are static — no instantiation needed.
 *
 * ## Input sanitisation
 *   Security::sanitize($v)           // HTML-encode for safe output; accepts arrays
 *   Security::stripTags($v, $allow)  // Remove HTML tags; accepts arrays
 *   Security::cleanXSS($v)           // Strip common XSS vectors from HTML strings
 *
 * ## CSRF — synchronizer token (session-backed, for HTML forms)
 *   $token = Security::generateCsrfToken($formId);
 *   Security::validateCsrfToken($token, $formId);  // bool
 *
 * ## CSRF — double-submit cookie (stateless, for SPA / JWT APIs)
 *   Security::setCsrfCookie();
 *   if (!Security::validateCsrfHeader()) { /* 403 *​/ }
 *
 * ## CSP nonce (stable for the lifetime of one request)
 *   Security::nonce()        // use in <script nonce="..."> and CSP header value
 *   Security::resetNonce()   // call between requests in FrankenPHP worker mode
 */
class Security
{
    /** @var string|null  Per-request CSP nonce; null until first nonce() call. */
    private static ?string $nonce = null;

    // -------------------------------------------------------------------------
    // Input sanitisation
    // -------------------------------------------------------------------------

    /**
     * HTML-encode a value (or array of values) for safe output in an HTML context.
     *
     * Encodes `< > & " '` using htmlspecialchars with ENT_SUBSTITUTE so
     * malformed UTF-8 sequences are replaced rather than silently dropped.
     * Recurses into arrays.
     *
     * Use this whenever you echo untrusted input into HTML.  For output that
     * must remain raw HTML (e.g. a trusted rich-text field) wrap it in a
     * SafeString instead.
     *
     * @param  mixed $v  String, or array of strings (nested arrays supported).
     * @return mixed     Encoded value with the same shape as $v.
     */
    public static function sanitize(mixed $v): mixed
    {
        if (is_array($v)) {
            return array_map([self::class, 'sanitize'], $v);
        }
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Strip HTML tags from a value (or array of values).
     *
     * With $allowedTags the kept tags keep all their attributes (onclick,
     * href="javascript:..."), so the result is not safe HTML: use
     * HtmlSanitizer::clean() for that.
     *
     * @param  mixed    $v           String, or array of strings.
     * @param  string[] $allowedTags Tags to preserve, e.g. ['<b>', '<i>', '<a>'].
     * @return mixed
     */
    public static function stripTags(mixed $v, array $allowedTags = []): mixed
    {
        if (is_array($v)) {
            return array_map(fn($i) => self::stripTags($i, $allowedTags), $v);
        }
        return strip_tags((string) $v, $allowedTags);
    }

    /**
     * Strip a few known XSS patterns with regular expressions.
     *
     * @deprecated since 1.0. This is NOT a sanitiser and must not be used as
     * a security control: blocklist regexes are easy to bypass (nested tags,
     * `jav&#x09;ascript:`, unquoted handlers, entity-encoded text that is
     * decoded here and becomes markup). It is kept only so existing calls
     * keep working and may be removed in a later major version.
     *
     * Use instead:
     *  - e() (or Security::sanitize()) when the output must not contain HTML;
     *  - HtmlSanitizer::clean() when untrusted rich text must keep formatting.
     *
     * @param  mixed $v  String, or array of strings.
     * @return mixed
     */
    public static function cleanXSS(mixed $v): mixed
    {
        if (is_array($v)) {
            return array_map([self::class, 'cleanXSS'], $v);
        }
        if (!is_string($v)) {
            return $v;
        }

        // Decode entities so encoded attack vectors are visible.
        $v = html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Strip <script> blocks (handles whitespace / case variants).
        $v = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $v) ?? $v;

        // Strip other dangerous elements (both paired and self-closing forms).
        foreach (['iframe', 'object', 'embed', 'form', 'base', 'meta', 'link', 'style'] as $tag) {
            $v = preg_replace('/<' . $tag . '\b[^>]*>.*?<\/' . $tag . '>/is', '', $v) ?? $v;
            $v = preg_replace('/<' . $tag . '\b[^>]*\/?>/i', '', $v) ?? $v;
        }

        // Strip event-handler attributes: onclick=, onmouseover=, etc.
        $v = preg_replace('/\bon\w+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]*)/i', '', $v) ?? $v;

        // Strip dangerous URI schemes (including space-padded variants).
        $v = preg_replace('/(?:javascript|vbscript|data)\s*:/i', '', $v) ?? $v;

        return $v;
    }

    // -------------------------------------------------------------------------
    // CSRF — synchronizer token pattern (session-backed)
    // -------------------------------------------------------------------------

    /**
     * Generate a CSRF token and store it in the session under "__csrf_<formId>".
     *
     * @param  string $formId  Optional per-form identifier; allows parallel forms.
     * @return string          64-character hex token.
     */
    public static function generateCsrfToken(string $formId = ''): string
    {
        if (!Session::isActive()) {
            Session::start();
        }
        $key = '__csrf_' . ($formId !== '' ? $formId : 'default');
        // Reuse the existing token for this form ID within the same session.
        // Regenerating on every call overwrites the session value, so a layout
        // that embeds a token (e.g. for HTMX headers) after the view has already
        // embedded a different token in a form field would cause CSRF mismatches.
        $existing = Session::get($key);
        if ($existing !== null) {
            return $existing;
        }
        $token = bin2hex(random_bytes(32));
        Session::set($key, $token);
        return $token;
    }

    /**
     * Validate a CSRF token against the session-stored value.
     * Uses hash_equals() to prevent timing attacks.
     *
     * @param  mixed  $token   Token from the submitted form or header.
     * @param  string $formId  Must match the formId used in generateCsrfToken().
     * @return bool
     */
    public static function validateCsrfToken(mixed $token, string $formId = ''): bool
    {
        // The token lives in the session: resume it from the request's cookie
        // (nothing else may have started it yet). No cookie, no token.
        if (!is_string($token) || !Session::resume()) {
            return false;
        }
        $stored = Session::get('__csrf_' . ($formId !== '' ? $formId : 'default'));
        return $stored !== null && hash_equals($stored, $token);
    }

    // -------------------------------------------------------------------------
    // CSRF — double-submit cookie pattern (stateless, for SPA / JWT auth)
    // -------------------------------------------------------------------------

    /**
     * Generate a random CSRF token and set it as a readable browser cookie.
     *
     * The cookie is intentionally NOT HttpOnly so JavaScript can read it and
     * echo it back in a custom request header for server-side verification.
     *
     *   // Server bootstrap or middleware — set once per response:
     *   Security::setCsrfCookie();
     *
     *   // JavaScript (Axios interceptor):
     *   const token = document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1];
     *   if (token) config.headers['X-XSRF-Token'] = decodeURIComponent(token);
     *
     *   // Server — verify on every mutating request:
     *   if (!Security::validateCsrfHeader()) {
     *       return $this->apiError(403, 'CSRF token mismatch.');
     *   }
     *
     * @param  string $cookieName  Default 'XSRF-TOKEN' (compatible with Axios / Angular).
     * @param  int    $ttl         Lifetime in seconds; 0 = session cookie.
     * @return string              The generated token.
     */
    public static function setCsrfCookie(string $cookieName = 'XSRF-TOKEN', int $ttl = 0): string
    {
        $token = bin2hex(random_bytes(32));
        setcookie($cookieName, $token, [
            'expires'  => $ttl > 0 ? time() + $ttl : 0,
            'path'     => '/',
            'secure'   => \Taphra\Http\SecurityHeadersMiddleware::isHttps($_SERVER),
            'httponly' => false,
            'samesite' => 'Strict',
        ]);
        $_COOKIE[$cookieName] = $token;
        return $token;
    }

    /**
     * Validate the double-submit CSRF cookie against the incoming request header.
     * Uses hash_equals() to prevent timing attacks.
     *
     * @param  string $cookieName  Cookie name (default 'XSRF-TOKEN').
     * @param  string $headerName  Header sent by the JS client (default 'X-XSRF-Token').
     * @return bool
     */
    public static function validateCsrfHeader(
        string $cookieName = 'XSRF-TOKEN',
        string $headerName = 'X-XSRF-Token'
    ): bool {
        $cookie = $_COOKIE[$cookieName] ?? '';
        if ($cookie === '') {
            return false;
        }
        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $headerName));
        $header    = $_SERVER[$serverKey] ?? '';
        return $header !== '' && hash_equals($cookie, $header);
    }

    // -------------------------------------------------------------------------
    // CSP nonce
    // -------------------------------------------------------------------------

    /**
     * Return the per-request CSP nonce, generating it on first call.
     *
     * The same nonce is returned for the full lifetime of the request, so it
     * can be placed in both the Content-Security-Policy response header and
     * inline <script> / <style> tags without mismatch.
     *
     *   // In SecurityHeadersMiddleware config (evaluated before the response):
     *   new SecurityHeadersMiddleware([
     *       'Content-Security-Policy' =>
     *           "default-src 'self'; script-src 'nonce-" . Security::nonce() . "'",
     *   ]);
     *
     *   // In a view or layout:
     *   <script nonce="<?= Security::nonce() ?>">
     *       // inline JS here
     *   </script>
     *
     * In FrankenPHP worker mode call Security::resetNonce() at the top of each
     * per-request loop so a fresh nonce is generated per request.
     *
     * @return string  Base64-encoded 16-byte random nonce (~24 characters).
     */
    public static function nonce(): string
    {
        if (self::$nonce === null) {
            self::$nonce = base64_encode(random_bytes(16));
        }
        return self::$nonce;
    }

    /**
     * Reset the per-request nonce.
     *
     * Must be called between requests in FrankenPHP worker mode.
     * Also useful in tests to ensure each test gets a fresh nonce.
     */
    public static function resetNonce(): void
    {
        self::$nonce = null;
    }
}
