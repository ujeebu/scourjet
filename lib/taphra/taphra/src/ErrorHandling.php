<?php
namespace Taphra;

/**
 * Production error and exception handlers.
 *
 * Register once in indexcommon.php when running in production mode:
 *
 *   set_error_handler([\Taphra\ErrorHandling::class, 'customErrorHandler']);
 *   set_exception_handler([\Taphra\ErrorHandling::class, 'uncaughtExceptionHandler']);
 *   register_shutdown_function([\Taphra\ErrorHandling::class, 'handleShutdown']);
 *
 * In development mode use PrettyErrorsHandler / WhoopsMiddleware instead.
 */
class ErrorHandling
{
    /**
     * Build a structured backtrace array suitable for error reporting.
     */
    public static function backTrace(array $trace = [], mixed $context = false): array
    {
        $trace = $trace ?: debug_backtrace();
        $ret   = ['trace' => [], 'context' => []];

        foreach ($trace as $frame) {
            $args = [];
            foreach ($frame['args'] ?? [] as $a) {
                $args[] = is_array($a)  ? 'Array'
                    : (is_object($a)    ? 'Object'
                    : ("'" . TaphraString::ellipsis((string) $a) . "'"));
            }
            $file     = $frame['file'] ?? '';
            $line     = $frame['line'] ?? '';
            $object   = isset($frame['class']) ? $frame['class'] . '::' : '';
            $function = $frame['function'] ?? '';
            $fileStr  = $file ? "$file [$line]: " : '[internal]';
            $ret['trace'][] = "$fileStr - {$object}{$function}(" . implode(', ', $args) . ')';
        }

        if (!empty($context)) {
            foreach ($context as $key => $val) {
                $ret['context'][] = is_object($val) ? "$key = Object"
                    : (is_array($val)  ? "$key = Array"
                    : (empty($val)     ? "$key = null" : "$key = $val"));
            }
        }

        return $ret;
    }

    /**
     * PHP error handler — registered via set_error_handler().
     */
    public static function customErrorHandler(int $errno, string $errstr, string $errfile, int $errline, mixed $context = false): void
    {
        if (!(error_reporting() & $errno)) {
            return;
        }
        $debugArr = self::backTrace([], $context);
        $debugArr = array_merge($debugArr, [
            'errno'  => $errno,
            'errstr' => "$errstr in $errfile on line $errline",
        ]);
        _app_error_relayer($debugArr);
    }

    /**
     * Uncaught exception handler — registered via set_exception_handler().
     *
     * Log level is derived from the exception type:
     *   ConfigurationException → TYPE_ERROR   (developer mistake — always loud)
     *   HttpException          → TYPE_NOTICE  (expected HTTP error — 404, 403, etc.)
     *   TaphraException       → TYPE_WARNING (runtime failure, handled at boundary)
     *   anything else          → TYPE_ERROR   (unknown — treat as serious)
     */
    public static function uncaughtExceptionHandler(\Throwable $e): void
    {
        if (!error_reporting()) {
            return;
        }

        $level = match (true) {
            $e instanceof \Taphra\Exceptions\ConfigurationException => Logger::TYPE_ERROR,
            $e instanceof \Taphra\Exceptions\HttpException          => Logger::TYPE_NOTICE,
            $e instanceof TaphraException                           => Logger::TYPE_WARNING,
            default                                                   => Logger::TYPE_ERROR,
        };

        TaphraObject::getInstance()->log((string) $e, $level);

        // The error page goes out with the right status even when the app's
        // relayer shows nothing: 404 for a missing record, the HttpException's
        // own code, 500 for the rest.
        $status = self::httpStatusFor($e);
        if (!headers_sent()) {
            http_response_code($status);
            if ($e instanceof \Taphra\Exceptions\MethodNotAllowedException) {
                header('Allow: ' . $e->allowHeader());
            }
        }

        $message  = $e instanceof TaphraException ? $e->getUserMessage() : $e->getMessage();
        $debugArr = self::backTrace($e->getTrace());
        $debugArr = array_merge($debugArr, [
            'errno'  => $status !== 500 ? $status : $e->getCode(),
            'errstr' => 'Exception: ' . $message,
        ]);
        if (function_exists('_app_error_relayer')) {
            _app_error_relayer($debugArr);
        }
    }

    /**
     * The HTTP status an uncaught exception answers with: the code of an
     * HttpException (401, 403, 404, 405 ...), 404 for
     * Taphra\Db\RecordNotFoundException (findOrFail() and friends) and for an
     * unknown controller or action, else 500.
     */
    public static function httpStatusFor(\Throwable $e): int
    {
        if ($e instanceof \Taphra\Exceptions\HttpException) {
            $code = (int) $e->getCode();
            return $code >= 400 && $code < 600 ? $code : 500;
        }
        if (is_a($e, 'Taphra\\Db\\RecordNotFoundException')) {
            return 404;
        }
        // The router and FrontController report an unknown URL this way.
        if ($e instanceof TaphraException && preg_match('/page cannot be found|missing controller class|not found in controller/i', $e->getMessage()) === 1) {
            return 404;
        }
        return 500;
    }

    /**
     * Shutdown handler — registered via register_shutdown_function().
     * Catches fatal errors that bypass the normal error handler.
     */
    public static function handleShutdown(): void
    {
        // Only a fatal error ends a request here. error_get_last() also returns
        // the last warning or notice (including ones silenced with @), which
        // the error handler has already seen; reporting it again as E_ERROR
        // would turn a finished page into an error page.
        $error = error_get_last();
        $fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if ($error !== null && in_array($error['type'], $fatal, true)) {
            self::customErrorHandler(E_ERROR, $error['message'], $error['file'], $error['line']);
        }
        TaphraTimer::stop('__request__');
    }
}
