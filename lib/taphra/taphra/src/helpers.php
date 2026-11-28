<?php
/**
 * Taphra global helper functions.
 *
 * Automatically loaded via composer.json autoload.files.
 * Every function is guarded with function_exists() so app code can override any of them.
 */

// ── Output escaping ───────────────────────────────────────────────────────────

if (!function_exists('e')) {
    /**
     * HTML-escape a value for safe output in templates.
     *
     * Strings are passed through htmlspecialchars(). Arrays and objects are
     * JSON-encoded first so they are still useful in debug output.
     *
     *   <?= e($user['name']) ?>
     *   <input value="<?= e($old) ?>">
     *
     * @param  mixed  $value
     * @param  string $encoding  Character set (default UTF-8)
     * @return string
     */
    function e($value, string $encoding = 'UTF-8'): string
    {
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, $encoding);
    }
}

// ── Debug helpers ─────────────────────────────────────────────────────────────

if (!function_exists('pr')) {
    /**
     * Pretty-print a value inside a <pre> block (CakePHP-style).
     *
     * @param  mixed $value
     * @param  bool  $return  True to return the string instead of echoing
     * @return string|null
     */
    function pr($value, bool $return = false)
    {
        $out = '<pre>' . htmlspecialchars(print_r($value, true), ENT_QUOTES, 'UTF-8') . '</pre>';
        if ($return) {
            return $out;
        }
        echo $out;
        return null;
    }
}

if (!function_exists('vd')) {
    /**
     * var_dump one or more values inside a <pre> block (CakePHP-style).
     *
     *   vd($user, $post);
     */
    function vd(...$vars): void
    {
        echo '<pre>';
        foreach ($vars as $var) {
            var_dump($var);
        }
        echo '</pre>';
    }
}

if (!function_exists('dump')) {
    /**
     * Styled variable dump — does NOT halt execution.
     *
     * Outputs each value in a dark-themed, scrollable block.
     * Use dd() to dump and die.
     *
     *   dump($request, $user);
     */
    function dump(...$vars): void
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
            $raw = ob_get_clean();
            echo '<pre style="' . $style . '">' . htmlspecialchars($raw, ENT_QUOTES, 'UTF-8') . '</pre>';
        }
    }
}

if (!function_exists('dd')) {
    /**
     * Dump one or more values and immediately halt execution ("dump and die").
     *
     * The Laravel / Symfony favourite — invaluable for quick debugging.
     *
     *   dd($query, $results);
     *
     * @return never
     */
    function dd(...$vars): void
    {
        dump(...$vars);
        exit(1);
    }
}

// ── Template helpers ──────────────────────────────────────────────────────────

if (!function_exists('old')) {
    /**
     * Retrieve a field value from the previous request's input (flash old input).
     *
     * Populated automatically by Controller::validate() on failure.
     * Also works with a current-request value: pass it as $default and it shows
     * the flash value when present, the current value otherwise.
     *
     *   <input name="email" value="<?= old('email') ?>">
     *   <input name="email" value="<?= old('email', $user['email']) ?>">
     *
     * @param  string $key      Field name
     * @param  mixed  $default  Current-request value (shown when no flash exists)
     * @return string
     */
    function old(string $key, $default = ''): string
    {
        if (isset($_SESSION['_wa_old'][$key])) {
            return e($_SESSION['_wa_old'][$key]);
        }
        return e((string) $default);
    }
}

if (!function_exists('error')) {
    /**
     * Return the first validation error for a field — empty string when none.
     *
     * Reads from the current ErrorBag (set automatically by Controller::validate()
     * and Controller::withErrors()).
     *
     * Without $wrap: returns the escaped message string (or '').
     * With $wrap:    sprintf()s the message into the template — nothing is output
     *                when there is no error, so the wrapping element disappears too.
     *
     *   <?= error('email') ?>
     *
     *   <?= error('email', '<p class="field-error">%s</p>') ?>
     *   <?= error('name',  '<span class="help text-danger">%s</span>') ?>
     *
     * @param  string $field  Form field name
     * @param  string $wrap   Optional sprintf template; must contain exactly one %s
     * @return string
     */
    function error(string $field, string $wrap = '%s'): string
    {
        $msg = \Taphra\Http\ErrorBag::getCurrent()->first($field);
        if ($msg === '') {
            return '';
        }
        return $wrap === '%s' ? $msg : sprintf($wrap, $msg);
    }
}

if (!function_exists('config')) {
    /**
     * Get a config value by dot-notation key.
     *
     * Shorthand for Config::get().
     *
     *   config('app.name')
     *   config('db.connections.app_master.host', 'localhost')
     *
     * @param  string $key
     * @param  mixed  $default
     * @return mixed
     */
    function config(string $key, $default = null)
    {
        return \Taphra\Config::get($key, $default);
    }
}

if (!function_exists('__')) {
    /**
     * Translate a string via the L10n engine.
     *
     * Shorthand for L10n::tr(): {placeholder} replacements, ICU plurals and
     * selects. The key is a dot-notation key or the source text itself; a
     * message no catalog has is the key, formatted.
     *
     *   __('welcome.greeting')
     *   __('user.created_at', ['date' => $date])
     *   __('{count, plural, one {# row} other {# rows}}', ['count' => $n])
     *   __('Run', [], 'verb')
     *
     * @param  string       $key      Translation key (dot-notation) or source text
     * @param  array        $replace  Placeholder values
     * @param  string|null  $context  Tells two meanings of the same source text apart
     * @return string
     */
    function __(string $key, array $replace = [], ?string $context = null): string
    {
        return \Taphra\L10n::tr($key, $replace, $context);
    }
}

if (!function_exists('url')) {
    /**
     * Generate an absolute URL.
     *
     * Base URL is read from config('app.base_url') or inferred from $_SERVER.
     * Returns just the base URL when $path is empty.
     *
     *   url()                → https://example.com
     *   url('/users/42')     → https://example.com/users/42
     *   url('images/logo.png')
     *
     * @param  string $path  Path to append (leading slash optional)
     * @return string
     */
    function url(string $path = ''): string
    {
        $base = rtrim(\Taphra\Config::get('app.base_url', ''), '/');

        if ($base === '' && isset($_SERVER['HTTP_HOST'])) {
            $scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base   = $scheme . '://' . $_SERVER['HTTP_HOST'];
        }

        if ($path === '') {
            return $base;
        }

        return $base . '/' . ltrim($path, '/');
    }
}

if (!function_exists('asset')) {
    /**
     * Generate a URL to a public asset.
     *
     * Uses config('app.asset_url') when set (e.g. a CDN prefix), otherwise
     * falls back to url().
     *
     *   asset('css/app.css')   → https://example.com/css/app.css
     *   asset('js/main.js')
     *
     * @param  string $path  Asset path relative to the public root
     * @return string
     */
    function asset(string $path): string
    {
        $base = rtrim(\Taphra\Config::get('app.asset_url', ''), '/');
        if ($base === '') {
            $base = url();
        }
        return $base . '/' . ltrim($path, '/');
    }
}

// ── Conditional helpers ───────────────────────────────────────────────────────

if (!function_exists('classes')) {
    /**
     * Build a conditional CSS class string (clsx-style, from the JS world).
     *
     * Pass an associative array where keys are class names and values are booleans.
     * Integer-keyed strings are always included.
     *
     *   classes([
     *     'btn',                          // always
     *     'btn-primary' => $isPrimary,    // only when truthy
     *     'disabled'    => !$isEnabled,   // only when truthy
     *     'hidden'      => false,         // omitted
     *   ])
     *   // → 'btn btn-primary'
     *
     * @param  array $map
     * @return string  Space-separated class list
     */
    function classes(array $map): string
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
}

if (!function_exists('when')) {
    /**
     * Return $value when the condition is true, $else otherwise.
     *
     * Useful for inline conditionals inside templates without breaking the flow:
     *
     *   <li class="<?= when($isActive, 'active') ?>">
     *   <button <?= when($isDisabled, 'disabled') ?>>Submit</button>
     *
     * @param  bool   $condition
     * @param  mixed  $value  Returned when true
     * @param  mixed  $else   Returned when false (default empty string)
     * @return string
     */
    function when(bool $condition, $value, $else = ''): string
    {
        return $condition ? (string) $value : (string) $else;
    }
}
