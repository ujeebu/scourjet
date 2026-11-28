<?php
namespace App\Controllers;

use Taphra\ErrorController;

class AppErrorController extends ErrorController {
  
  /**
   *
   * @param array $errorArr  (keys: errno,errstr,context,trace)
   */
  public function onError(array $errorArr): void {
    parent::onError($errorArr);
  }
  
}
