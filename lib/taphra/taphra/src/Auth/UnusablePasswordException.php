<?php
namespace Taphra\Auth;

/**
 * A password Auth::hashPassword() refuses to hash: it contains a NUL byte,
 * or it is longer than the 72 bytes bcrypt reads (when bcrypt is the
 * algorithm). The message says which and is safe to show to the user, for
 * example as a 422 validation error on the password field.
 */
class UnusablePasswordException extends \InvalidArgumentException implements \Taphra\TaphraExceptionInterface
{
}
