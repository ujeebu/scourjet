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

        wa_log((string) $e, $level);

        $message  = $e instanceof TaphraException ? $e->getUserMessage() : $e->getMessage();
        $debugArr = self::backTrace($e->getTrace());
        $debugArr = array_merge($debugArr, [
            'errno'  => $e->getCode(),
            'errstr' => 'Exception: ' . $message,
        ]);
        _app_error_relayer($debugArr);
    }

    /**
     * Shutdown handler — registered via register_shutdown_function().
     * Catches fatal errors that bypass the normal error handler.
     */
    public static function handleShutdown(): void
    {
        $error = error_get_last();
        if ($error !== null) {
            self::customErrorHandler(E_ERROR, $error['message'], $error['file'], $error['line']);
        }
        TaphraTimer::stop('__request__');
    }
}
