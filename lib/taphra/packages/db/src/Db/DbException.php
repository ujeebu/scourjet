<?php
namespace Taphra\Db;

/**
 * Base exception for the taphra/db layer.
 *
 * Thrown by DatabaseConnection, SqlDatabaseConnection, SqlQuery, and adapters.
 * Extends \RuntimeException so it is an unchecked exception.
 *
 * userMessage vs internalMessage mirrors TaphraException's API so callers
 * can catch DbException and call getUserMessage() without changes.
 */
class DbException extends \RuntimeException implements \Taphra\TaphraExceptionInterface
{
    /** @var string */
    private $userMessage;

    /**
     * @param string $userMessage     Short user-facing description.
     * @param string $internalMessage Detailed internal description (defaults to userMessage).
     * @param int    $code
     * @param \Throwable|null $previous
     */
    public function __construct(
        $userMessage = '',
        $internalMessage = '',
        $code = 0,
        $previous = null
    ) {
        if ($internalMessage === '') {
            $internalMessage = $userMessage;
        }
        parent::__construct($internalMessage, $code, $previous);
        $this->userMessage = $userMessage;
    }

    /** @return string */
    public function getUserMessage()
    {
        return $this->userMessage;
    }
}
