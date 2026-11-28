<?php
namespace Taphra;

/**
 * Created by PhpStorm.
 * Date: 21/11/2017
 * Time: 14:57
 */

use Whoops\Handler\JsonResponseHandler;
use Whoops\Util\Misc as WhoopsMisc;

/**
 * Class PrettyHandler
 */
class PrettyErrorsHandler extends TaphraObject {

	/**
	 * @var \Whoops\Run
	 */
	public static $instance = null;

	/**
	 *
	 */
	public function register(): void {
		//ini_set("display_errors", 1);
		//ini_set("error_reporting",1);
		try {
			$whoops = new \Whoops\Run;
			$handler = WhoopsMisc::isCommandLine() ? new \Whoops\Handler\PlainTextHandler : new \Whoops\Handler\PrettyPageHandler;
            if ($handler instanceof \Whoops\Handler\PrettyPageHandler) {
			    $handler->setPageTitle('Taphra: an error');
            }
			$whoops->pushHandler($handler);
			// Add a special handler to deal with AJAX requests with an
			// equally-informative JSON response. Since this handler is
			// first in the stack, it will be executed before the error
			// page handler, and will have a chance to decide if anything
			// needs to be done.
			if (WhoopsMisc::isAjaxRequest()) {
				$whoops->pushHandler(new JsonResponseHandler);
			}

			self::$instance = $whoops->register();
		} catch (\Exception $e) {
		}

	}


	/**
	 *
	 */
	public function unregister(): void {
		if (self::$instance !== null) {
			self::$instance->unregister();
			self::$instance->clearHandlers();
		}
	}
}