<?php
/**
 * FrankenPHP worker entry point for Taphra.
 *
 * When FrankenPHP runs this file in worker mode, it executes the outer scope
 * once (boot phase), then calls the handler closure for every HTTP request.
 * The PHP process stays alive across requests — no per-request process spawn,
 * no autoloading overhead, no config parsing after the first request.
 *
 * ## How to enable
 *
 * In your Caddyfile, point the php_server directive at this file:
 *
 *   :8080 {
 *       root * /var/www/myapp/app/Static
 *       php_server {
 *           worker frankenphp-worker.php
 *       }
 *   }
 *
 * Or with the FrankenPHP CLI:
 *
 *   frankenphp php-server --worker frankenphp-worker.php
 *
 * ## Performance tip
 *
 * Run `php taphra optimize` before starting the server. The frozen bootstrap
 * (tphr_frozen.php) is loaded once at worker start — routes and config are
 * compiled PHP arrays and never re-parsed while the worker is alive.
 *
 * ## Graceful shutdown
 *
 * FrankenPHP sends SIGTERM to the worker process when stopping. The worker
 * loop exits cleanly after the current request completes.
 *
 * ## Fallback (traditional PHP-FPM)
 *
 * If this file is served by PHP-FPM instead of FrankenPHP worker mode, it
 * detects the missing `frankenphp_handle_request()` function and falls back
 * to a standard single-request dispatch. This means the same file works in
 * both environments without code changes.
 */

// ── Boot-once phase ───────────────────────────────────────────────────────────
// Everything in the outer scope runs exactly once when the FrankenPHP worker
// process starts. Singletons (Router, ConfigManager, Cache) are built here
// and reused for every subsequent request — zero I/O, zero YAML parsing.

// Signal to indexcommon.php that we are in worker mode.
// Effect: register_shutdown_function() is skipped in indexcommon.php;
// we register it ourselves below so it fires once on process exit.
define('TPHR_WORKER_MODE', true);

// indexcommon.php defines all path constants, loads taphra/bootstrap.php,
// loads app/bootstrap.php, sets up error handlers, and runs TaphraTimer::start().
// In worker mode we call it once — the define() calls are no-ops on re-entry.
require_once __DIR__ . '/indexcommon.php';

// Register the shutdown handler once for the entire worker process lifetime.
// (indexcommon.php skips this when TPHR_WORKER_MODE is defined.)
if (getMode() === TPHR_PRODUCTION) {
    register_shutdown_function([\Taphra\ErrorHandling::class, 'handleShutdown']);
}

// ── Per-request handler ───────────────────────────────────────────────────────
// FrankenPHP repopulates $_GET, $_POST, $_COOKIE, $_SERVER, $_FILES, and
// php://input before each call to frankenphp_handle_request(). Static class
// variables and framework singletons persist — that is the point.

$handler = static function (): void {
    // Reset the per-request timing entry (static array — safe to overwrite).
    \Taphra\TaphraTimer::start('__request__');

    // Reset per-request statics so they don't bleed across requests.
    \Taphra\FrontController::$skipAutoDispatch = false;
    \Taphra\RequestId::reset();   // generate a fresh correlation ID each request

    try {
        new \Taphra\FrontController();
    } catch (\Taphra\TaphraException $e) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
        }
        if (getMode() !== TPHR_PRODUCTION) {
            echo 'Taphra error: ' . $e->getMessage() . "\n";
        }
    } catch (\Throwable $e) {
        if (!headers_sent()) {
            http_response_code(500);
        }
        if (getMode() !== TPHR_PRODUCTION) {
            echo 'Unhandled error: ' . $e->getMessage() . "\n";
        }
    }
};

// ── Worker loop / single-request fallback ────────────────────────────────────

if (function_exists('frankenphp_handle_request')) {
    // FrankenPHP worker mode: loop until the process is asked to stop.
    // Optional explicit GC pass between requests helps with cyclic references
    // in long-lived workers; PHP's reference-counting GC handles most cleanup.
    while (frankenphp_handle_request($handler)) {
        gc_collect_cycles();
    }
} else {
    // Fallback: traditional PHP-FPM / php -S (single request, then exit).
    // Allows the same file to work in both environments without modification.
    $handler();
}
