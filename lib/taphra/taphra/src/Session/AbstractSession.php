<?php
namespace Taphra\Session;

use Taphra\TaphraObject;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * Abstract base class for Taphra session handlers.
 *
 * Implement all six methods and register the handler with PHP:
 *
 *   $handler = new DatabaseSession('main', 1800);
 *   session_set_save_handler($handler, true);
 *   session_start();
 *
 * The method signatures match PHP's `SessionHandlerInterface`.
 */
abstract class AbstractSession extends TaphraObject implements \SessionHandlerInterface {

  /**
   * Open the session storage backend.
   *
   * @param  string $path  Save path (passed by PHP; often unused).
   * @param  string $name  Session name (e.g. 'PHPSESSID').
   * @return bool
   */
  abstract public function open(string $path, string $name): bool;

  /**
   * Close the session storage backend.
   *
   * @return bool
   */
  abstract public function close(): bool;

  /**
   * Read session data for the given session ID.
   *
   * Must return an empty string (not false) when the session does not exist
   * or has expired — PHP's session machinery requires this.
   *
   * @param  string $session  Session ID.
   * @return string           Serialized session data, or '' if not found.
   */
  abstract public function read(string $session): string;

  /**
   * Write session data.
   *
   * @param  string $sessionId  Session ID.
   * @param  string $data       Serialized session data.
   * @return bool
   */
  abstract public function write(string $sessionId, string $data): bool;

  /**
   * Destroy a session.
   *
   * @param  string $sessionId  Session ID to delete.
   * @return bool
   */
  abstract public function destroy(string $sessionId): bool;

  /**
   * Garbage-collect expired sessions.
   *
   * @param  int  $maxLifetime  Maximum session lifetime in seconds (provided by PHP).
   * @return int|false  Number of sessions removed (0 when unknown), false on failure.
   */
  abstract public function gc(int $maxLifetime): int|false;

}
