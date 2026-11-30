<?php
namespace Taphra\Exceptions;

/**
 * Thrown by DataStore::findOrFail() when no records match.
 * Middleware catches HttpException and uses getCode() to set a 404 response.
 */
class NotFoundException extends HttpException
{
    /**
     * Create a 404 exception. $previous is the error that caused it, if any.
     */
    public function __construct(string $message = 'Not Found', ?\Throwable $previous = null)
    {
        parent::__construct(404, $message, $previous);
    }
}
