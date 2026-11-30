<?php
namespace Taphra\Cache;

/**
 * Thrown when a cache key fails PSR-16 validation.
 *
 * Implements \Psr\SimpleCache\InvalidArgumentException so that callers
 * catching the PSR-16 exception interface will catch this class too.
 */
class InvalidCacheKeyException extends \InvalidArgumentException
    implements \Psr\SimpleCache\InvalidArgumentException, \Taphra\TaphraExceptionInterface
{
}
