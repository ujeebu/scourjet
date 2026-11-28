<?php
/*

Taphra (http://www.taphra.com)
Copyright 2012-2015, Prodacity LLC.

*/

$envMap = ['dev' => TPHR_DEVELOPMENT, 'staging' => TPHR_STAGING, 'prod' => TPHR_PRODUCTION];
$env    = getenv('APP_ENV') ?: 'dev';

$GLOBALS['APP_MODE'] = $envMap[$env] ?? TPHR_DEVELOPMENT;
