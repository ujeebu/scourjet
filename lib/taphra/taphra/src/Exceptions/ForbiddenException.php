<?php
namespace Taphra\Exceptions;

/**
 * Thrown when an authenticated user attempts an action they are not permitted
 * to perform. Middleware maps this to HTTP 403 Forbidden.
 *
 * Thrown automatically by:
 *   - PolicyGate::authorize() when a policy denies access
 *   - FrontController when FormRequest::authorize() returns false
 *
 * Use Auth::require() (throws UnauthorizedException) for unauthenticated access.
 */
class ForbiddenException extends HttpException
{
    /**
     * Create a 403 exception. $previous is the error that caused it, if any.
     */
    public function __construct(string $message = 'This action is unauthorized.', ?\Throwable $previous = null)
    {
        parent::__construct(403, $message, $previous);
    }
}
