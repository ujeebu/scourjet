<?php
namespace Taphra;

/**
 * The namespaced form of the global helper functions (e(), old(), url(), dump()…).
 *
 * The global functions in taphra/src/helpers.php call these methods, and
 * are each skipped when an app or another library (symfony/var-dumper's
 * dump() and dd(), for example) defines that name first. Code that must
 * get Taphra's behaviour whatever the globals are calls these instead:
 *
 *   Helpers::e($user['name']);
 *   Helpers::url('/users/42');
 *
 * config() is Config::get() and __() is L10n::tr().
 */
final class Helpers
{
    /** Static methods only: the class is never instantiated. */
    private function __construct() {}

    /**
     * HTML-escape a value. A SafeString and a view variable the View already
     * escaped are returned as they are; arrays and objects are JSON-encoded
     * first. See the global e().
     */
    public static function e(mixed $value, string $encoding = 'UTF-8'): string
    {
        if ($value instanceof SafeString) {
            return (string) $value;
        }
        if (is_string($value) && View::isAutoEscaped($value)) {
            return $value;
        }
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, $encoding);
    }

    /** print_r() a value inside a <pre> block; returns it instead when $return is true. */
    public static function pr(mixed $value, bool $return = false): ?string
    {
        $out = '<pre>' . htmlspecialchars(print_r($value, true), ENT_QUOTES, 'UTF-8') . '</pre>';
        if ($return) {
            return $out;
        }
        echo $out;
        return null;
    }

    /** var_dump() values inside a <pre> block. */
    public static function vd(mixed ...$vars): void
    {
        echo '<pre>';
        foreach ($vars as $var) {
            var_dump($var);
        }
        echo '</pre>';
    }

    /** Styled var_dump() of each value; does not stop the script. */
    public static function dump(mixed ...$vars): void
    {
        $style = implode(';', [
            'background:#1e1e1e',
            'color:#d4d4d4',
            'padding:12px 16px',
            'margin:6px 0',
            'border-radius:4px',
            'font-family:monospace',
            'font-size:13px',
            'white-space:pre',
            'overflow:auto',
            'z-index:9999',
            'display:block',
            'text-align:left',
        ]);

        foreach ($vars as $var) {
            ob_start();
            var_dump($var);
            $raw = (string) ob_get_clean();
            echo '<pre style="' . $style . '">' . htmlspecialchars($raw, ENT_QUOTES, 'UTF-8') . '</pre>';
        }
    }

    /** dump() the values, then stop the script. */
    public static function dd(mixed ...$vars): never
    {
        self::dump(...$vars);
        exit(1);
    }

    /** The escaped flashed input of a field from the previous request, else $default. See the global old(). */
    public static function old(string $key, mixed $default = ''): string
    {
        $flashed = Http\FormFlash::oldValue($key);
        if ($flashed !== null) {
            return self::e($flashed);
        }
        return self::e((string) $default);
    }

    /** The first validation error of a field, sprintf()ed into $wrap; '' when none. See the global error(). */
    public static function error(string $field, string $wrap = '%s'): string
    {
        $msg = Http\ErrorBag::getCurrent()->first($field);
        if ($msg === '') {
            return '';
        }
        return $wrap === '%s' ? $msg : sprintf($wrap, $msg);
    }

    /**
     * An absolute URL on app.base_url. Outside production it falls back to
     * the request's Host header; production needs base_url. See the global url().
     *
     * @throws Exceptions\ConfigurationException In production without app.base_url.
     */
    public static function url(string $path = ''): string
    {
        $base = rtrim((string) Config::get('app.base_url', ''), '/');

        if ($base === '') {
            // The Host header comes from the client: a forged one would end up
            // in links such as password-reset emails. Production needs base_url.
            if (Framework::mode('') === Framework::PRODUCTION) {
                throw new Exceptions\ConfigurationException(
                    'url() needs app.base_url in production (for example base_url: https://example.com in app.yml).'
                );
            }
            if (isset($_SERVER['HTTP_HOST'])) {
                $scheme = Http\SecurityHeadersMiddleware::isHttps($_SERVER) ? 'https' : 'http';
                $base   = $scheme . '://' . $_SERVER['HTTP_HOST'];
            }
        }

        if ($path === '') {
            return $base;
        }

        return $base . '/' . ltrim($path, '/');
    }

    /** A public asset's URL on app.asset_url (a CDN, for example), else on url(). */
    public static function asset(string $path): string
    {
        $base = rtrim((string) Config::get('app.asset_url', ''), '/');
        if ($base === '') {
            $base = self::url();
        }
        return $base . '/' . ltrim($path, '/');
    }

    /** A space-separated class list: string entries always, 'class' => condition keys when truthy. */
    public static function classes(array $map): string
    {
        $out = [];
        foreach ($map as $class => $condition) {
            if (is_int($class)) {
                // Positional entry: the value itself is the class name (always included)
                if (is_string($condition) && $condition !== '') {
                    $out[] = $condition;
                }
            } elseif ($condition) {
                $out[] = $class;
            }
        }
        return implode(' ', $out);
    }

    /** $value when the condition is true, $else otherwise, as a string. */
    public static function when(bool $condition, mixed $value, mixed $else = ''): string
    {
        return $condition ? (string) $value : (string) $else;
    }
}
