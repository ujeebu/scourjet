<?php
// The router of a php -S server a NoNetworkTest test starts: each request calls a provider's API
// through the app's transport, and says what it met.
require dirname(__DIR__, 3) . '/vendor/autoload.php';
try {
    (new \App\Lib\Harvester\Http\CurlHttpTransport(5, 5))->get('https://google.serper.dev/search?q=dentists');
    echo 'no refusal';
} catch (\Throwable $e) {
    echo get_class($e);
}
