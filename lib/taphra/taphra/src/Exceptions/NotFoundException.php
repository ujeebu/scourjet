<?php
namespace Taphra\Exceptions;

/**
 * Thrown by DataStore::findOrFail() when no records match.
 * Middleware catches HttpException and uses getCode() to set a 404 response.
 */
class NotFoundException extends HttpException
{
    public function __construct(string $message = 'Not Found', ?\Throwable $previous = null)
    {
        parent::__construct(404, $message, $previous);
    }
}
