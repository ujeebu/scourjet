<?php
namespace Taphra\Exceptions;

/**
 * Input that failed its validation rules (HTTP 422).
 *
 * Thrown by FormRequest::validated() when the request does not pass the
 * request's rules, so an action that saves validated() data never saves
 * invalid input, even when it forgets to call fails() first. The error
 * messages per field are in errors().
 */
class ValidationException extends HttpException
{
    /** @var array<string, string[]> Error messages keyed by field name. */
    private array $errors;

    /**
     * @param array<string, string[]> $errors Error messages keyed by field name, as Validator::errors() returns them
     */
    public function __construct(array $errors, string $message = 'The given data was invalid.')
    {
        parent::__construct(422, $message);
        $this->errors = $errors;
    }

    /**
     * The error messages keyed by field name.
     *
     * @return array<string, string[]>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
