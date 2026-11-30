<?php
namespace Taphra\Exceptions;

/**
 * The URL exists, but not for this HTTP method (405). The response carries an
 * Allow header with the methods the declared routes accept.
 */
class MethodNotAllowedException extends HttpException
{
    /** @param list<string> $allowed */
    public function __construct(private readonly array $allowed = [], string $message = 'Method Not Allowed', ?\Throwable $previous = null)
    {
        parent::__construct(405, $message, $previous);
    }

    /** @return list<string> */
    public function getAllowedMethods(): array
    {
        return $this->allowed;
    }

    /** The Allow header value, e.g. "POST, DELETE". */
    public function allowHeader(): string
    {
        return implode(', ', $this->allowed);
    }
}
