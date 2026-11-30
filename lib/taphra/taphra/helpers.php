<?php
/**
 * Taphra global helpers.
 *
 * Loaded once from taphra/bootstrap.php after the Composer autoloader.
 * Defines the global-namespace functions and the global Taphra class (an
 * alias of Taphra\Framework). Each one is skipped when the app or another
 * library already defines that name; the framework itself calls the
 * namespaced classes, never these globals.
 */

// ── Legacy application singleton ─────────────────────────────────────────────
// The global class Taphra is an alias of Taphra\Framework, unless the app
// already has a class of that name. New code: use Taphra\Framework, or the
// Taphra\Container\Container directly.
if (!class_exists('Taphra')) {
    class_alias(\Taphra\Framework::class, 'Taphra');
}

if (!function_exists('getInstance')) {
    function getInstance(): \Taphra\Framework { return \Taphra\Framework::getInstance(); }
}
if (!function_exists('getContainer')) {
    function getContainer(): mixed { return \Taphra\Framework::getInstance()->getContainer(); }
}

// ── Mode helpers ──────────────────────────────────────────────────────────────
if (!function_exists('getMode')) {
    /** The app mode: $GLOBALS['APP_MODE'], else DEFAULT_MODE. See Taphra\Framework::mode(). */
    function getMode(): string
    {
        return \Taphra\Framework::mode();
    }
}

if (!function_exists('modeFromEnvironment')) {
    /**
     * The app mode for an APP_ENV value: dev, development or local give
     * TPHR_DEVELOPMENT; stg, stage or staging give TPHR_STAGING; anything else,
     * an unset APP_ENV included, gives TPHR_PRODUCTION, so a server that forgot
     * to set it never shows debug pages. IS_PRODUCTION (truthy) forces production.
     * `php taphra serve` sets APP_ENV=dev for its server.
     *
     *   $GLOBALS['APP_MODE'] = modeFromEnvironment(getenv('APP_ENV'));
     */
    function modeFromEnvironment(string|false|null $appEnv, mixed $isProduction = null): string
    {
        return \Taphra\Framework::modeFromEnvironment($appEnv, $isProduction);
    }
}

// ── Logging shims ─────────────────────────────────────────────────────────────
// Procedural logging helpers. New code can use $this->log() from a
// TaphraObject subclass or inject a PSR-3 logger directly.
if (!function_exists('tphr_log')) {
    function tphr_log(string $message, string $type = \Taphra\Logger::TYPE_NOTICE, string $category = ''): void
    {
        \Taphra\TaphraObject::getInstance()->log($message, $type, $category);
    }
}
if (!function_exists('tphr_dbg')) {
    function tphr_dbg(string $message): void { \Taphra\TaphraObject::getInstance()->dbg($message); }
}
if (!function_exists('tphr_warning')) {
    function tphr_warning(string $message): void { \Taphra\TaphraObject::getInstance()->warning($message); }
}
if (!function_exists('tphr_notice')) {
    function tphr_notice(string $message): void { \Taphra\TaphraObject::getInstance()->notice($message); }
}
if (!function_exists('tphr_err')) {
    function tphr_err(string $errdesc, ?int $errtype = null): mixed
    {
        return \Taphra\TaphraObject::getInstance()->err($errdesc, $errtype ?? E_USER_ERROR);
    }
}

// Old names of the logging helpers, kept until 2.0.
if (!function_exists('wa_log')) {
    /** @deprecated since 1.0, use tphr_log(); removed in 2.0. */
    function wa_log(string $message, string $type = \Taphra\Logger::TYPE_NOTICE, string $category = ''): void
    {
        tphr_log($message, $type, $category);
    }
}
if (!function_exists('wa_dbg')) {
    /** @deprecated since 1.0, use tphr_dbg(); removed in 2.0. */
    function wa_dbg(string $message): void { tphr_dbg($message); }
}
if (!function_exists('wa_warning')) {
    /** @deprecated since 1.0, use tphr_warning(); removed in 2.0. */
    function wa_warning(string $message): void { tphr_warning($message); }
}
if (!function_exists('wa_notice')) {
    /** @deprecated since 1.0, use tphr_notice(); removed in 2.0. */
    function wa_notice(string $message): void { tphr_notice($message); }
}
if (!function_exists('wa_err')) {
    /** @deprecated since 1.0, use tphr_err(); removed in 2.0. */
    function wa_err(string $errdesc, ?int $errtype = null): mixed
    {
        return tphr_err($errdesc, $errtype);
    }
}
