<?php
// The network guard in every PHP process a test starts: the phpunit run (Guard::start) names this
// file as auto_prepend_file through PHP_INI_SCAN_DIR, so the guard's hooks (App\Lib\Net\NoNetwork)
// are in place before the process's own code runs. Nothing happens without SJ_NO_NETWORK=1.
if (getenv('SJ_NO_NETWORK') === '1') {
    require_once dirname(__DIR__, 3) . '/app/Lib/Net/NoNetwork.php';
    \App\Lib\Net\NoNetwork::install();
}
