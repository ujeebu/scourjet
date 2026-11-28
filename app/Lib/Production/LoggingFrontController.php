<?php
namespace App\Lib\Production;

use Taphra\FrontController;

/**
 * Taphra's front controller, with the one thing production needs that the framework drops: an
 * exception an action throws (other than "not found" and the other HTTP answers) is written to the
 * error log with its trace before the framework turns it into a bare 500. Only in production; the
 * exception goes on exactly as before, so the answer itself is unchanged (ErrorShield then replaces
 * the 500's body).
 */
final class LoggingFrontController extends FrontController
{
    public function execute(string $module, string $action, array $params = []): bool
    {
        try {
            return parent::execute($module, $action, $params);
        } catch (\Taphra\Exceptions\HttpException | \Taphra\TaphraException $e) {
            throw $e;   // a 404 or another answer the app meant, or a missing controller or action: not an error
        } catch (\Throwable $e) {
            // An API request's (any mode): its answer says only internal_error, so its log line, with the request id, is how staff find why.
            if (AppMode::isProduction() || \App\Lib\Edition\Extensions::api()->handling()) { ErrorLog::exception($e, $module . '/' . $action); }
            throw $e;
        }
    }
}
