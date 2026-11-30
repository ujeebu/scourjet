<?php
namespace Taphra;

/*

Taphra (https://github.com/taphra/taphra)

*/
abstract class ViewHelper extends TaphraObject {
  
  protected $view = null;
  
  /**
   * Keep a reference to the view the helper is attached to.
   */
  function __construct(View &$view) {
    $this->view = $view;
  }
  
  /**
   * A helper prints nothing when echoed directly; subclasses may override.
   */
  function __toString() {
    return "";
  }
}
