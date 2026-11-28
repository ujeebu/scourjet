<?php

// Dev router for PHP's built-in server (`php -S host:port -t app/Static app/Static/router.php`).
// 1) Serve real static files (css/js/images) directly.
// 2) For every other path, replicate the Apache .htaccess rewrite: expose the requested path
//    as the `__Uu__` query parameter so the Taphra Router resolves the route. The PSR-7
//    request factory (ServerRequestFactory::fromGlobals) builds query params from
//    $_SERVER['QUERY_STRING'] — NOT the $_GET superglobal — so we must rewrite QUERY_STRING
//    (and re-derive $_GET) here. Without this, every route is empty and dispatch 500s.

if (php_sapi_name() === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $file = __DIR__ . $path;
    if ($path !== '/' && is_file($file)) {
        return false; // let the built-in server serve the static asset
    }
}

$path     = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$origQs   = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY) ?? '';
$uu       = '__Uu__=' . rawurlencode(ltrim($path, '/'));
$_SERVER['QUERY_STRING'] = ($origQs === '' || $origQs === null) ? $uu : ($uu . '&' . $origQs);
parse_str($_SERVER['QUERY_STRING'], $_GET);
$_REQUEST = array_merge($_REQUEST ?? [], $_GET);

require __DIR__ . '/index.php';
