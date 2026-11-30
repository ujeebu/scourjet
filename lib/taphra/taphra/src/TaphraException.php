<?php
namespace Taphra;

/**
 * Base exception for all Taphra framework errors.
 *
 * Carries an optional user-facing message (safe for display) separate from the
 * technical message (logged). Falls back to the technical message when no
 * user message is supplied.
 *
 *   // Simple — same message logged and shown
 *   throw new TaphraException("Data store '{$name}' not found.");
 *
 *   // Split — vague user message, detailed technical message
 *   throw new TaphraException(
 *       "Invalid CSRF token for form '{$formId}'.",
 *       userMessage: 'Your session has expired. Please try again.',
 *   );
 *
 * For misconfiguration errors (missing YAML entries, required packages not
 * installed, DataStore properties not set) use ConfigurationException instead.
 *
 * HTTP errors (404, 403, 401) have dedicated subclasses in Taphra\Exceptions\.
 */
class TaphraException extends \RuntimeException implements TaphraExceptionInterface
{
    private readonly string $userMessage;

    /**
     * @param string          $message     Technical message — always logged.
     * @param string          $userMessage Safe message for end-users.
     *                                     Falls back to $message when empty.
     * @param int             $code        Optional integer error code.
     * @param \Throwable|null $previous    Chained exception.
     */
    public function __construct(
        string $message,
        string $userMessage = '',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
        $this->userMessage = $userMessage;
    }

    /**
     * Safe message suitable for display to end-users.
     * Falls back to the technical getMessage() when no separate user message was set.
     */
    public function getUserMessage(): string
    {
        return $this->userMessage !== '' ? $this->userMessage : $this->getMessage();
    }

    /**
     * Short form "Class[code=N]: message" (the code part only when non-zero).
     * Uses the technical message and leaves out the stack trace.
     */
    public function __toString(): string
    {
        $class = get_called_class() ?: __CLASS__;
        $code  = $this->getCode() !== 0 ? "[code={$this->getCode()}]" : '';
        return "{$class}{$code}: {$this->getMessage()}";
    }
}
