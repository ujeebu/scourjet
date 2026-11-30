<?php
/**
 * Taphra global helper functions.
 *
 * Automatically loaded via composer.json autoload.files.
 * Every function is guarded with function_exists() so an app or another
 * library can define its own first (symfony/var-dumper's dump() and dd(),
 * for example). Each one calls Taphra\Helpers (config() is Config::get(),
 * __() is L10n::tr()), which the framework itself uses, so its behaviour
 * does not depend on which global functions won.
 */

// ── Output escaping ───────────────────────────────────────────────────────────

if (!function_exists('e')) {
    /**
     * HTML-escape a value for safe output in templates.
     *
     * Strings are passed through htmlspecialchars(). A SafeString is returned
     * as is (trusted markup). A top-level view variable is already escaped by
     * the View, and e() recognises it and does not escape it a second time,
     * so `<?= e($title) ?>` prints it once. Other arrays and objects are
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
        return \Taphra\Helpers::e($value, $encoding);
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
        return \Taphra\Helpers::pr($value, $return);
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
        \Taphra\Helpers::vd(...$vars);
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
        \Taphra\Helpers::dump(...$vars);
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
        \Taphra\Helpers::dd(...$vars);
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
        return \Taphra\Helpers::old($key, $default);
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
        return \Taphra\Helpers::error($field, $wrap);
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
     * Base URL is read from config('app.base_url'). Outside production it
     * falls back to the request's Host header; in production base_url is
     * required (a ConfigurationException otherwise), because the Host header
     * is chosen by the client. Returns just the base URL when $path is empty.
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
        return \Taphra\Helpers::url($path);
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
        return \Taphra\Helpers::asset($path);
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
        return \Taphra\Helpers::classes($map);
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
        return \Taphra\Helpers::when($condition, $value, $else);
    }
}
