<?php
namespace Taphra;

use Taphra\Logger;
use Taphra\TaphraException;

/*

Taphra (http://www.taphra.com)

*/

abstract class ConsoleBase {

  protected $args = array();
  protected $logger = null;

  /**
   *
   * @param array $args
   * @return mixed
   *
   */
  public static function console(array $args) {
    $object = new static($args);
    return $object->run();
  }

  /**
   *
   * @param array $args
   */
  protected function __construct(array $args) {
    $this->args = $args;
    $this->logger = Logger::getInstance(strtolower(__CLASS__));
  }

  /**
   *
   * @param mixed $folder
   * @return mixed
   */
  function scanFolder($folder) {
    $files = [];
    if ($h = opendir($folder)) {
      while ( ($f = readdir($h)) !== false) {
        if ($f != "." && $f != "..") {
            $files [] = $f;
        }
      }
      closedir($h);
    }
    return $files;
  }

  /**
   *
   * @param mixed $url
   * @return mixed
   */
  function curl($url,$username,$password) {
    $options = array(
        CURLOPT_HEADER         => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_ENCODING       => "",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT      => "taphra",
        CURLOPT_AUTOREFERER    => true,
        CURLOPT_CONNECTTIMEOUT => 120,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_TIMEOUT        => 180,
        CURLOPT_MAXREDIRS      => 3
    );

    if ($username) {
      $options[CURLOPT_USERNAME] = $username;
      $options[CURLOPT_PASSWORD] = $password;
    }

    $ch      = curl_init( $url );
    curl_setopt_array($ch, $options);
    $content = curl_exec($ch);
    $err     = curl_errno($ch);
    $errmsg  = curl_error($ch);
    $header  = curl_getinfo($ch);
    curl_close($ch);

    $header['errno']   = $err;
    $header['errmsg']  = $errmsg;
    $header['content'] = $content;

    return $header;
  }

  /**
   *
   */
  protected function run() {}

  /**
   *
   * @param mixed $path
   * @param mixed $content
   */
  protected function createFile(string $path, string|null $content = null): bool {
    $fp = fopen($path,"w");
    if ($content!==null) {
      fwrite($fp,$content);
    }
    if (!$fp) {
      throw new TaphraException("could not create $path\n");
    } else {
      fclose($fp);
    }
    return true;
  }

  /**
   *
   * @param mixed $message
   * @param mixed $category
   * @param mixed $type
   */
  protected function log(mixed $message, string $category, string $type = 'MESSAGE'): void {
    $prepared = $this->logger->prepare($message, $type, $category);
    $this->logger->write($prepared);
  }

  protected function out(mixed $msg): void {
    echo $msg."\n";
  }

  protected function error(mixed $msg): void {
    fwrite(STDERR, $msg . "\n");
  }

  protected function getAppHandle() {
    return APP_HANDLE;
  }

}
