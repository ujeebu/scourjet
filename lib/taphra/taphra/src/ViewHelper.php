<?php
namespace Taphra;

/*

Taphra (http://www.taphra.com)

*/
abstract class ViewHelper extends TaphraObject {
  
  protected $view = null;
  
  function __construct(View &$view) {
    $this->view = $view;
  }
  
  function __toString() {
    return "";
  }
}
