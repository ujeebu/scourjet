<?php
namespace Taphra\Exceptions;

/**
 * Thrown when a request requires authentication and none is present.
 * Middleware maps this to HTTP 401 Unauthorized.
 *
 * Thrown automatically by Auth::require() when no user is logged in.
 *
 * Use ForbiddenException for authenticated users who lack permission (403).
 */
class UnauthorizedException extends HttpException
{
    /**
     * Create a 401 exception. $previous is the error that caused it, if any.
     */
    public function __construct(string $message = 'Authentication required.', ?\Throwable $previous = null)
    {
        parent::__construct(401, $message, $previous);
    }
}
