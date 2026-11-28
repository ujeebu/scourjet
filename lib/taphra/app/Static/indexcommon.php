<?php

use Taphra\Config;
use Taphra\ErrorHandling;
use Taphra\PrettyErrorsHandler;
use Taphra\TaphraString;
use Taphra\TaphraTimer;

error_reporting(E_ALL);
//date_default_timezone_set('UTC');

/**
 * App error relayer (called by framework to relay a detected error)
 */
function _app_error_relayer($errorArr) {
  //@TOFIX: this piece is problematic..
  if (ini_get("display_errors")) {
    $base = TaphraString::studlyCaps(APP_HANDLE) . "ErrorController";
    $appErrCls = (defined('APP_NAMESPACE') && APP_NAMESPACE)
        ? APP_NAMESPACE . '\\Controllers\\' . $base
        : $base;
    $appErrorController = new $appErrCls();
    $appErrorController->onError($errorArr);
  }
  
  //@TODO full stack in log
  $errStr = $errorArr['errstr'];
  wa_log($errStr, $errorArr['errno'],'Framework');
  
  //@TODO. Check if php log is called regardless of error_reporting
}

define('SEP', DIRECTORY_SEPARATOR);
define('APP_HANDLE',basename(realpath(__DIR__ .SEP . '..')));
define('APP_PATH', realpath(__DIR__. SEP . '..' . SEP));
define('TPHR_PATH', realpath(__DIR__ . SEP . '..' . SEP . '..' . SEP . 'taphra'));
define('ROOT_PATH',realpath(__DIR__ . SEP . '..' . SEP . '..' . SEP));

define ('TPHR_PRODUCTION' ,'prod');
define ('TPHR_STAGING'    ,'stg');
define ('TPHR_DEVELOPMENT','dev');
define ('DEFAULT_CACHING_METHOD','file');
define ('DEFAULT_MODE',TPHR_DEVELOPMENT);

define ('APP_MDL_PATH',APP_PATH . SEP . 'Models');                            //path to models
define ('APP_CONFIG_PATH',APP_PATH . SEP . 'Config');                         //path to config
define ('APP_CTRL_PATH',APP_PATH . SEP . 'Controllers');                      //path to controllers
define ('APP_LYT_PATH',APP_PATH . SEP . 'Layouts');                           //path to layouts
define ('APP_TR_PATH',APP_PATH . SEP . 'Translations');                       //path to translations
define ('APP_VIEW_PATH',APP_PATH . SEP . 'Views');                            //path to views
define ('APP_EMAIL_PATH',APP_VIEW_PATH . SEP . 'Emails');                     //path to emails
define ('APP_ELEMENT_PATH',APP_PATH . SEP . 'Elements');                      //path to fragments
define ('APP_TMP_PATH',APP_PATH . SEP . 'tmp');                               //temporary path
define ('APP_FILECACHE_PATH',APP_PATH . SEP . 'tmp' . SEP . 'Filecache');     //file cache path



if (!defined("TPHR_PATH")) {
  //  trigger_error("Framework path not defined.",E_USER_ERROR);
  die("Framework path not defined.");
} elseif (!file_exists(TPHR_PATH . "/bootstrap.php")) {
  //  trigger_error("Incorrect Framework path.",E_USER_ERROR);
  die("Incorrect framework path or directory inaccessible.");
}

//Taphra bootstrap
require_once TPHR_PATH . SEP . 'bootstrap.php';

//any startup functions, variables, constants etc to be made available app_wide
//require_once realpath(__DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once realpath(APP_PATH . SEP . 'bootstrap.php');


ini_set("display_errors", Config::get("app.display_errors",0));
$err_reporting = 1;
//This slows down the bootstrap sequence a great deal.. use something else
//eval("\$err_reporting=" .  Config::get("app.error_reporting",0) . ";");
ini_set("error_reporting", $err_reporting);

// Error handling override

if (getMode() === TPHR_PRODUCTION) {
	set_error_handler([ErrorHandling::class, 'customErrorHandler']);
	// In worker mode (FrankenPHP) the shutdown function is registered once
	// at worker boot. Registering it per-request would stack N copies.
	if (!defined('TPHR_WORKER_MODE')) {
		register_shutdown_function([ErrorHandling::class, 'handleShutdown']);
	}
	set_exception_handler([ErrorHandling::class, 'uncaughtExceptionHandler']);
} else {
	PrettyErrorsHandler::getInstance()->register();
}



//Make sure tmp file is writeable — only check in development (stat syscall on every request is wasteful in prod)
if (getMode() === TPHR_DEVELOPMENT && !is_writable(APP_TMP_PATH)) {
//  trigger_error("Temporary folder " . APP_TMP_PATH . " not writable.",E_USER_ERROR);
  echo "Temporary folder " . APP_TMP_PATH . " not writable.";
  die();
}

TaphraTimer::start("__request__");

