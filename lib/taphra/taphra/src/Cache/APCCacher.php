<?php
namespace Taphra\Cache;

use Taphra\TaphraException;
use Taphra\Logger;

/*

Taphra (http://www.taphra.com)

*/
class APCCacher extends AbstractCacher {

  public function __construct(mixed $config = '') {

  }

  public function write(mixed $key, mixed $value, mixed $ttl = 0): bool {
    $success = apcu_store($this->genKey($key), serialize($value), $ttl);
    if (!$success) {
      $logger = Logger::getInstance();
      $logger->write("call to apcu_store for key '$key' was unsuccessful", Logger::TYPE_ERROR, "APCu");
      return false;
    }
    return true;
  }

  public function read(mixed $key, bool &$found): mixed {
    return unserialize(apcu_fetch($this->genKey($key), $found), ['allowed_classes' => false]);
  }

  public function delete(mixed $key): bool {
    return apcu_delete($this->genKey($key));
  }

  public function clear(mixed $app = ''): bool {
    $prefix = ($app ?: (defined('APP_HANDLE') ? APP_HANDLE : '')) . '.';
    $pattern = '/^' . preg_quote($prefix, '/') . '/';
    apcu_delete(new \APCUIterator($pattern));
    return true;
  }

  public function genKey(mixed $name): string
  {
    $prefix = defined('APP_HANDLE') ? APP_HANDLE . '.' : '';
    return $prefix . md5($name);
  }

  public function __call(string $name, array|null $arguments = null): mixed {
    if (is_callable($name)) {
      return call_user_func_array($name, $arguments);
    } else {
      throw new TaphraException("No function '$name' is available in the PHP APCu extension");
    }
  }

}
