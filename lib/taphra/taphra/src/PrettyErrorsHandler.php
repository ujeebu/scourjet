<?php
namespace Taphra;

use Whoops\Handler\JsonResponseHandler;
use Whoops\Util\Misc as WhoopsMisc;

/**
 * Registers Whoops: a pretty error page in the browser (secrets hidden),
 * plain text on the command line, and JSON for AJAX requests.
 */
class PrettyErrorsHandler extends TaphraObject {

	/**
	 * @var \Whoops\Run
	 */
	public static $instance = null;

	/**
	 * Install the Whoops handlers for this process.
	 */
	public function register(): void {
		try {
			$whoops = new \Whoops\Run;
			$handler = WhoopsMisc::isCommandLine() ? new \Whoops\Handler\PlainTextHandler : new \Whoops\Handler\PrettyPageHandler;
            if ($handler instanceof \Whoops\Handler\PrettyPageHandler) {
			    $handler->setPageTitle('Taphra: an error');
			    self::hideSecrets($handler);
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
			// Pushed last, so it runs first: the debug page keeps the status
			// of the error (403 for a bad CSRF token, 404, 405 ...), not 500.
			$whoops->pushHandler(function (\Throwable $e, $inspector, \Whoops\RunInterface $run) {
				$run->sendHttpCode(ErrorHandling::httpStatusFor($e));
				return \Whoops\Handler\Handler::DONE;
			});

			self::$instance = $whoops->register();
		} catch (\Exception $e) {
		}

	}


	/**
	 * Keep passwords, keys, tokens and cookies out of the debug page's
	 * environment and request panels: every $_ENV and $_SERVER entry whose name
	 * looks secret, the Authorization and Cookie headers, and all cookies.
	 */
	public static function hideSecrets(\Whoops\Handler\PrettyPageHandler $handler): void {
		$secret = '/pass|pwd|secret|key|token|auth|cookie|session|credential|dsn|private|salt|signature/i';
		foreach (['_ENV' => $_ENV, '_SERVER' => $_SERVER, '_POST' => $_POST] as $global => $values) {
			foreach (array_keys($values) as $name) {
				if (preg_match($secret, (string) $name) === 1) {
					$handler->blacklist($global, (string) $name);
				}
			}
		}
		foreach (array_keys(getenv()) as $name) {
			if (preg_match($secret, (string) $name) === 1) {
				$handler->blacklist('_ENV', (string) $name);
				$handler->blacklist('_SERVER', (string) $name);
			}
		}
		foreach (array_keys($_COOKIE) as $name) {
			$handler->blacklist('_COOKIE', (string) $name);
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