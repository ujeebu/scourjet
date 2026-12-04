<?php

use Taphra\TaphraString;
use Taphra\TaphraTimer;

error_reporting(E_ALL);

function _app_error_relayer($errorArr) {
    if (ini_get('display_errors')) {
        $base      = TaphraString::studlyCaps(APP_HANDLE) . 'ErrorController';
        $appErrCls = (defined('APP_NAMESPACE') && APP_NAMESPACE)
            ? APP_NAMESPACE . '\\Controllers\\' . $base
            : $base;
        (new $appErrCls())->onError($errorArr);
    }
    wa_log($errorArr['errstr'], $errorArr['errno'], 'Framework');
}

define('SEP',        DIRECTORY_SEPARATOR);
define('APP_HANDLE', basename(realpath(__DIR__ . SEP . '..')));
define('APP_PATH',   realpath(__DIR__ . SEP . '..' . SEP));

$_waVendor = realpath(__DIR__ . '/../../vendor/taphra/taphra/taphra');
$_waLocal  = realpath(__DIR__ . '/../../taphra');
define('TPHR_PATH',   $_waVendor ?: $_waLocal);
define('ROOT_PATH', realpath(__DIR__ . SEP . '..' . SEP . '..' . SEP));

define('TPHR_PRODUCTION',  'prod');
define('TPHR_STAGING',     'stg');
define('TPHR_DEVELOPMENT', 'dev');
define('DEFAULT_CACHING_METHOD', 'file');

define('APP_MDL_PATH',       APP_PATH . SEP . 'Models');
define('APP_CONFIG_PATH',    APP_PATH . SEP . 'Config');
define('APP_CTRL_PATH',      APP_PATH . SEP . 'Controllers');
define('APP_LYT_PATH',       APP_PATH . SEP . 'Layouts');
define('APP_TR_PATH',        APP_PATH . SEP . 'Translations');
define('APP_VIEW_PATH',      APP_PATH . SEP . 'Views');
define('APP_EMAIL_PATH',     APP_VIEW_PATH . SEP . 'Emails');
define('APP_ELEMENT_PATH',   APP_PATH . SEP . 'Elements');
define('APP_TMP_PATH',       APP_PATH . SEP . 'tmp');
define('APP_FILECACHE_PATH', APP_PATH . SEP . 'tmp' . SEP . 'Filecache');

if (!TPHR_PATH || !file_exists(TPHR_PATH . '/bootstrap.php')) {
    die(json_encode(['error' => 'Framework not found. Run: composer install']));
}

// Composer autoloader MUST load before the framework bootstrap — the latter references
// Taphra\* classes (e.g. PackageWiring). Tests load this via test/bootstrap.php; the real
// server entry (this file) must load it here or the bootstrap fatals on a missing class.
require_once ROOT_PATH . SEP . 'vendor' . SEP . 'autoload.php';

// Secrets and settings from the environment, or from the file outside the repository that
// SCOURJET_ENV_FILE names (App\Lib\Production\EnvFile); a refused file stops the startup check.
\App\Lib\Production\EnvFile::loadFromEnvironment();
// The mode comes from the environment (App\Lib\Production\AppMode), never from this file.
define('DEFAULT_MODE', \App\Lib\Production\AppMode::fromEnvironment());

require_once TPHR_PATH . SEP . 'bootstrap.php';
require_once realpath(APP_PATH . SEP . 'bootstrap.php');

ini_set('display_errors', 0);
ini_set('error_reporting', E_ALL);

// Production: errors go to the log, never to the page; no PHP banner; a session cookie made by
// anything other than HostedGate is still Secure, HttpOnly and SameSite=Lax.
if (\App\Lib\Production\AppMode::isProduction()) {
    ini_set('display_startup_errors', 0);
    ini_set('log_errors', 1);
    ini_set('html_errors', 0);
    ini_set('session.cookie_secure', 1);
    ini_set('session.cookie_httponly', 1);
    ini_set('session.cookie_samesite', 'Lax');
    header_remove('X-Powered-By');
}

// Convert genuine errors to a 500, but NEVER fatal on non-fatal notices — the framework
// emits deprecation notices, and turning those into a 500+exit makes every request fail.
set_error_handler(function ($errno, $errstr, $errfile = '', $errline = 0) {
    // Non-fatal levels: let PHP's default handler log them; execution continues.
    static $nonFatal = [E_DEPRECATED, E_USER_DEPRECATED, E_NOTICE, E_USER_NOTICE, E_WARNING, E_USER_WARNING];
    if (in_array($errno, $nonFatal, true)) { return false; }
    if (!(error_reporting() & $errno)) { return false; }
    \App\Lib\Production\ErrorLog::line('PHP error ' . $errno . ': ' . $errstr . ' at ' . $errfile . ':' . $errline);
    if (\App\Lib\Edition\Extensions::api()->handling()) {   // an API request: the catalog's internal_error with its request id, never a bare error
        $r = \App\Lib\Edition\Extensions::api()->problem('internal_error');
        while (ob_get_level() > 0) { ob_end_clean(); }
        http_response_code(500);
        foreach ($r->getHeaders() as $name => $values) { header($name . ': ' . implode(', ', $values)); }
        echo $r->getBody();
        exit;
    }
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['type' => 'about:blank', 'title' => 'Internal Server Error', 'status' => 500]);
    exit;
});

if (!is_writable(APP_TMP_PATH)) {
    die(json_encode(['error' => 'Temporary folder not writable. Run: chmod -R 775 app/tmp']));
}

// An exception nothing else caught: logged, and one plain sentence to the visitor.
set_exception_handler(function (\Throwable $e) {
    \App\Lib\Production\ErrorLog::exception($e, 'uncaught');
    if (!headers_sent()) { http_response_code(500); header('Content-Type: text/html; charset=utf-8'); }
    echo \App\Lib\Production\ErrorShield::page();
});

// Production refuses to serve until its secrets and addresses are set (one log line per problem).
if (\App\Lib\Production\StartupCheck::refuse()) {
    return;
}

TaphraTimer::start('__request__');

// Text a person writes (a new search, a change to one, over the UI, the API or MCP) goes through ScourJet's content
// check before anything is saved or planned (the side-panel and guardrails spec 4.3; RunService calls it). Built on its
// first use. The operator's scripts and the workers never come through here: they keep the check that allows all.
\App\Lib\Harvester\Policy\ContentChecks::install(\App\Lib\Harvester\Policy\PolicyCheck::forApp());

// ── PSR-15 pipeline ───────────────────────────────────────────────────────────
\Taphra\FrontController::$skipAutoDispatch = true;

$pipeline = (new \Taphra\Http\MiddlewarePipeline());

$pipeline
    // The edition's routes (Edition\Pages: hosted, the sign-in, billing, admin and API pages) join routes.yml's before anything
    // reads the router; self-hosted, none.
    ->pipe(new \App\Lib\Edition\EditionRoutes())
    ->pipe(new \Taphra\Http\CorsMiddleware([
        // Dev: any origin (as before; '*' carries no cookie). Production: security.json allowed_origins
        // or SCOURJET_ALLOWED_ORIGINS only, never '*' (App\Lib\Production\HttpSecurity::corsOrigins).
        'origins'  => \App\Lib\Production\HttpSecurity::corsOrigins(),
        'methods'  => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        'headers'  => ['Content-Type', 'Authorization', 'Accept', 'Last-Event-ID'],
    ]))
    // Security headers: self-hosted as before (plus HSTS in production over https); the hosted
    // edition's own CSP, no framing, no-store, HSTS in production (App\Lib\Production\HttpSecurity).
    ->pipe(new \App\Lib\Production\HttpSecurity())
    // Production: an error is logged and the visitor gets one plain sentence (dev: passes through).
    ->pipe(new \App\Lib\Production\ErrorShield())
    // A browser opening a page the app answers 403, 404 or 405 with no body: a readable page with a way back.
    ->pipe(new \App\Lib\Production\ErrorPages())
    ->pipe(new \Taphra\Http\JsonBodyMiddleware())
    // Hosted edition: the public pages in French and Spanish under /fr/ and /es/ (the prefix read and taken off, the page's
    // language set); every other address is English (App\Lib\I18n\LocaleRoutes).
    ->pipe(new \App\Lib\I18n\LocaleRoutes())
    // Production: only the routes routes.yml declares, and no /dev/* page (dev: passes through).
    ->pipe(new \App\Lib\Production\RouteGuard())
    // The edition's front door (Edition\AccountsProvider::middleware): self-hosted, Host, Origin and CSRF on every write, the
    // admin's signed session and setup until it is done (App\Lib\Local\LocalGate; dev mode without SCOURJET_LOCAL_GATE: passes
    // through); hosted, the session, CSRF, sign-in, workspace ownership and the API's key, then the public pages' visit counts,
    // without cookies, and their click beacon.
    ->pipe(new \App\Lib\Edition\EditionGate())
    // Taphra's dispatcher, logging an action's exception in production.
    ->pipe(new \App\Lib\Production\AppActionDispatcher());

$response = $pipeline->handle(\Taphra\Http\ServerRequestFactory::fromGlobals());

http_response_code($response->getStatusCode());
foreach ($response->getHeaders() as $name => $values) {
    // Set-Cookie can't be folded into one line: each cookie goes out as its own header.
    if (strcasecmp($name, 'Set-Cookie') === 0) {
        header_remove('Set-Cookie');
        foreach ($values as $v) { header('Set-Cookie: ' . $v, false); }
        continue;
    }
    header($name . ': ' . implode(', ', $values));
}
echo $response->getBody();
