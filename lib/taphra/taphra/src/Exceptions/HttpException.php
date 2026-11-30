<?php
namespace Taphra\Exceptions;

/**
 * Base class for HTTP-layer exceptions.
 *
 * The exception's code is the HTTP status code. Middleware and error handlers
 * catch HttpException and use getCode() to set the response status automatically.
 *
 *   throw new HttpException(429, 'Too Many Requests');
 *
 * Prefer the named subclasses when they exist:
 *   UnauthorizedException (401), ForbiddenException (403), NotFoundException (404)
 */
class HttpException extends \RuntimeException implements \Taphra\TaphraExceptionInterface
{
    /**
     * Create an exception whose code is the HTTP status. An empty $message is
     * replaced by the standard text for that status (see defaultMessage()).
     */
    public function __construct(int $status, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct($message ?: self::defaultMessage($status), $status, $previous);
    }

    /**
     * Standard reason phrase for common statuses; any other status gives 'HTTP Error'.
     */
    private static function defaultMessage(int $status): string
    {
        return match ($status) {
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            409 => 'Conflict',
            422 => 'Unprocessable Entity',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            default => 'HTTP Error',
        };
    }
}
