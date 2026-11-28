<?php
namespace Taphra;

/*

Taphra (http://www.taphra.com)

*/

/**
 * Inspired from: http://davidwalsh.name/create-html-elements-php-htmlelement-class
 */
class HtmlElement extends TaphraObject {
  /* vars */

  var $type;
  var $attributes = array();
  var $selfClose;
  
  var $docType = '';
  var $charSet = '';

  /**
   *
   * @param mixed $type
   * @param mixed $selfClose 
   */
  function __construct ($type,$docType=Html::DOCTYPE_HTML5,$charSet=Html::CHARSET_UTF8) {
    $this->type         = strtolower($type);
    $this->docType      = Html::const2PHPFlag($docType);
    $this->charSet      = Html::const2PHPFlag($charSet);
    $this->setSelfClose();
  }
  
  /**
   *
   * @return mixed 
   */
  protected function setSelfClose() {
    if ($this->docType == ENT_HTML401) {
      // HTML 4.01 — no self-closing syntax
      $this->selfClose = false;
    } elseif ($this->docType == ENT_XHTML) {
      // XHTML — all void elements must self-close
      $this->selfClose = true;
    } else {
      // HTML5 — only void elements are self-closing; container elements must not be
      $this->selfClose = in_array($this->type, array(
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
        'link', 'meta', 'param', 'source', 'track', 'wbr',
      ));
    }
  }
  
  /**
   * @param mixed $docType 
   */
  function setDoctype($docType) {
    $this->docType = Html::const2PHPFlag($docType);
    $this->setSelfClose();
  }
  
  /**
   *
   * @param mixed $charSet 
   */
  function setCharSet($charSet) {
    $this->charSet = Html::const2PHPFlag($charSet);
  }

  /**
   *
   * @param mixed $attribute
   * @return mixed 
   */
  function get($attribute) {
    return $this->attributes[$attribute];
  }

  /**
   *
   * @param array/str $attribute
   * @param mixed $value 
   */
  function set($attribute, $value = '') {
    if (!is_array($attribute)) {
      $this->attributes[$attribute] = $value;
    } else {
      $this->attributes = is_array($this->attributes) ? array_merge($this->attributes, $attribute) : $attribute;
    }
  }

  /**
   * remove attribute
   * 
   * @param mixed $att 
   */
  function remove($att) {
    if (isset($this->attributes[$att])) {
      unset($this->attributes[$att]);
    }
  }

  /**
   * clear attributes 
   */
  function clear() {
    $this->attributes = array();
  }

  /**
   * inject object
   * 
   * @param mixed $object 
   */
  public function inner(mixed $object): void {
    if (@get_class($object) == __class__) {
      if (!isset($this->attributes['text'])) {
        $this->attributes['text'] = '';
      }
      $this->attributes['text'].= $object->build();
    }
  }

  /**
   * build html
   * 
   * @return string 
   */
  public function build() {
    //start
    $build = '<' . $this->type;

    //add attributes
    foreach ($this->attributes as $key => $value) {
      if ($key != 'text') {
        $flags   = is_int($this->docType) ? $this->docType : (ENT_QUOTES | ENT_SUBSTITUTE);
        $charset = is_string($this->charSet) ? $this->charSet : 'UTF-8';
        $build.= ' ' . $key . '="' . htmlspecialchars((string) $value, $flags, $charset) . '"';
      }
    }

    //closing
    if (!isset($this->attributes['text']) ) {
      $build.= ($this->selfClose ? ' />' : '>');
    } else {
      $build.= '>' . $this->attributes['text'] . '</' . $this->type . '>';
    }

    return $build;
  }
  
  /**
   * output element 
   */
  public function output() {
    echo $this->build();
  }

}
