<?php
namespace Taphra;

/**
 * Per-request state that must not leak from one request to the next when one
 * PHP process serves many requests (FrankenPHP worker mode, or any long-running
 * server). frankenphp-worker.php calls reset() before each request.
 *
 * Reset here: the request timer, FrontController's dispatch flag, the request
 * ID, shared database connections, the Auth driver's per-request user (a
 * JwtAuth decoded token), the session of the previous request and its id,
 * the CSP nonce, the validation error bag and flashed form data, the parsed
 * Request, pending response headers, the query log, a verified JWT payload,
 * event listeners added during a request and the request's locale (L10n).
 */
final class RequestState
{
    /**
     * Clear everything listed above so the next request starts clean. Closes
     * (writes) an open session and forgets its id while headers can still change.
     */
    public static function reset(): void
    {
        TaphraTimer::start('__request__');
        FrontController::$skipAutoDispatch = false;
        RequestId::reset();

        if (class_exists(DataStore::class)) {
            DataStore::flushConnections();
        }
        if (class_exists(QueryLog::class, false)) {
            QueryLog::reset();
        }

        Auth::resetRequestState();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        // session_write_close() keeps session_id(): the next visitor's
        // session_start() (no cookie) would open this visitor's session.
        // It can only change before headers are sent, as session_start().
        if (session_id() !== '' && !headers_sent()) {
            session_id('');
        }
        $_SESSION = [];

        Security::resetNonce();
        Http\ErrorBag::reset();
        Http\FormFlash::reset();
        Auth\JwtMiddleware::reset();
        // Listeners and the locale a request added or set stay with it.
        Event::resetToBoot();
        if (class_exists(L10n::class)) {
            L10n::resetLocale();
        }
        Request::reset();
        RestController::flushPendingHeaders();
    }
}
