<?php
namespace Taphra;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * Builds one HTML element.
 *
 * Attribute values are always escaped (quotes included). The element text,
 * set with set('text', ...), is escaped too unless it is a SafeString: wrap
 * trusted markup in `new SafeString($html)` to insert it as is. Elements
 * added with inner() are inserted as built markup.
 *
 * Non-void elements always get a closing tag, even without text.
 *
 * Inspired from: http://davidwalsh.name/create-html-elements-php-htmlelement-class
 */
class HtmlElement extends TaphraObject {

  /** Elements that never have content or a closing tag. */
  const VOID_ELEMENTS = array(
    'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
    'link', 'meta', 'param', 'source', 'track', 'wbr',
  );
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
    $this->type         = strtolower((string) $type);
    if (!preg_match('/^[a-z][a-z0-9-]*$/', $this->type)) {
      throw new \InvalidArgumentException('Invalid HTML element name: ' . json_encode($type));
    }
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
      $this->selfClose = in_array($this->type, self::VOID_ELEMENTS);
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
    if ($object instanceof self) {
      $this->attributes['text'] = new SafeString($this->textHtml() . $object->build());
    }
  }

  /**
   * The element text as HTML: a SafeString as is, anything else escaped.
   */
  protected function textHtml(): string {
    $text = $this->attributes['text'] ?? '';
    if ($text instanceof SafeString) {
      return (string) $text;
    }
    return $this->escape($text);
  }

  /**
   * Escape a text or attribute value; a view variable the View already
   * escaped is not escaped again.
   */
  protected function escape(mixed $value): string {
    $value = (string) $value;
    if (View::isAutoEscaped($value)) {
      return $value;
    }
    return htmlspecialchars($value, $this->escapeFlags(), $this->escapeCharset());
  }

  /**
   * htmlspecialchars() flags: both quote types and invalid UTF-8 replaced,
   * plus the element's doctype flag (ENT_HTML5 by default).
   */
  protected function escapeFlags(): int {
    // Always escape both quote types, whatever the doctype flag.
    return ENT_QUOTES | ENT_SUBSTITUTE | (is_int($this->docType) ? $this->docType : ENT_HTML5);
  }

  /** The element's charset for escaping, UTF-8 when none is set. */
  protected function escapeCharset(): string {
    return is_string($this->charSet) && $this->charSet !== '' ? $this->charSet : 'UTF-8';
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
      if ($key === 'text') {
        continue;
      }
      if (!preg_match('/^[^\s"\'<>\/=\x00-\x1F\x7F]+$/', (string) $key)) {
        throw new \InvalidArgumentException('Invalid HTML attribute name: ' . json_encode($key));
      }
      $build.= ' ' . $key . '="' . $this->escape($value) . '"';
    }

    //closing: void elements have no content; every other element is closed
    if (in_array($this->type, self::VOID_ELEMENTS)) {
      $build.= ($this->selfClose ? ' />' : '>');
    } else {
      $build.= '>' . $this->textHtml() . '</' . $this->type . '>';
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
