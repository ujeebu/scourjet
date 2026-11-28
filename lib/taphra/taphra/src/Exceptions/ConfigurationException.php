<?php
namespace Taphra\Exceptions;

/**
 * Thrown when the framework or an application component is misconfigured.
 *
 * Use this for errors that represent a developer mistake — not a recoverable
 * runtime condition. Common cases:
 *
 *   - Required YAML entries missing (database connection, session config)
 *   - DataStore properties not set ($connection, $objectName)
 *   - Required Composer packages not installed (firebase/php-jwt, predis/predis)
 *   - Driver configuration invalid (unsupported type, missing credentials)
 *
 * Example:
 *
 *   throw new ConfigurationException(
 *       "No \$connection defined on " . static::class . ". Set it in the class body."
 *   );
 *
 * Mapped to TYPE_ERROR by ErrorHandling::uncaughtExceptionHandler().
 */
class ConfigurationException extends \Taphra\TaphraException {}
