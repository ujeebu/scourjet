<?php
/**
 * Router script for PHP's built-in web server, used by `php taphra serve`:
 *
 *   php -S 127.0.0.1:8000 -t app/Static vendor/taphra/taphra/taphra/server.php
 *
 * It does what app/Static/.htaccess does under Apache: a file or folder that
 * exists under the document root is served as it is, and every other request
 * goes to index.php, which routes on the request URI (Taphra\Http\RoutePath),
 * so clean URLs like /users/42 reach the Router.
 */

$docRoot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? getcwd()), '/\\');
$path    = rawurldecode((string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/'));

if ($path !== '/' && $path !== '') {
    $target   = realpath($docRoot . $path);
    $realRoot = realpath($docRoot);
    // Only paths inside the document root count, so "/../" cannot reach other files.
    if ($target !== false && $realRoot !== false && str_starts_with($target, $realRoot . DIRECTORY_SEPARATOR)) {
        return false;
    }
}

$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['PHP_SELF']        = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $docRoot . DIRECTORY_SEPARATOR . 'index.php';

// index.php files may require their siblings with paths relative to the
// current folder ("./indexcommon.php").
chdir($docRoot);

require $docRoot . DIRECTORY_SEPARATOR . 'index.php';
