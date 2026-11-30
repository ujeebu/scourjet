<?php
namespace Taphra\Auth;

/**
 * Package-native exception for Auth errors.
 *
 * Used instead of TaphraException so the Auth package has no hard dependency
 * on the host framework's exception class.
 */
class AuthException extends \RuntimeException implements \Taphra\TaphraExceptionInterface
{
    /** Same arguments as \RuntimeException. */
    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
