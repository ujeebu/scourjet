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
    public function __construct(string $message = 'Authentication required.', ?\Throwable $previous = null)
    {
        parent::__construct(401, $message, $previous);
    }
}
