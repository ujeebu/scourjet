<?php
namespace Taphra;

use Taphra\Cache\Cache;
use Taphra\Cache\CacheRules;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * MVC view layer.
 *
 * Renders template files (.tpl.php) and layout files (.lyt.php).
 * Helpers are injected as local variables (e.g. `$html` for HtmlHelper).
 *
 * ## Escaping rules
 *
 * - Every top-level string variable is HTML-escaped once before the template
 *   runs, so `<?= $title ?>` is safe. A SafeString passes through raw.
 * - Strings inside arrays and objects (`$post['title']`, `$row->name`) are
 *   NOT escaped implicitly: echo them with `e()`.
 * - `e()`, `SafeString::escape()` and the HtmlHelper/HtmlElement builders
 *   recognise a value the view already escaped and do not escape it again,
 *   so `<?= e($title) ?>` and `$html->text('title', $title)` print it once.
 *   (Calling htmlspecialchars() directly on such a variable escapes it a
 *   second time: use e().)
 * - Escaping is for HTML text and quoted attributes only. For JavaScript,
 *   URLs or CSS use json_encode(), rawurlencode() or a dedicated encoder.
 *
 * ## Usage in a controller
 *
 *   $this->render();                        // renders controller/action.tpl.php
 *   $this->render('list', 'minimal');       // specific view + layout
 *   $html = $this->render(null,null,false); // capture without echoing
 *
 * ## Usage inside a template
 *
 *   <?php $this->element('sidebar') ?>
 *   <?php $this->startBlock('head_scripts') ?>
 *     <script src="..."></script>
 *   <?php $this->endBlock('head_scripts') ?>
 *   <?php $this->block('head_scripts') ?>
 */
class View extends TaphraObject {

  /** @var string HTML character set constant (Html::CHARSET_*) */
  public $charSet      = Html::CHARSET_UTF8;
  /** @var string BCP-47 language tag (Html::LANG_*) */
  public $lang         = Html::LANG_EN_US;
  /** @var string Page title injected into layouts via getTitle() */
  public $title        = "";

  private $docType  = Html::DOCTYPE_HTML5;
  private $cssArr   = array();
  private $jsArr    = array();
  private $helpers  = array();

  public $viewVars = array();

  public $action     = "";
  public $controller = "";

  /** @var Controller|null Back-reference to the owning controller */
  public $controllerObj = null;

  // Layout injection properties — populated by fileDirectRender() when rendering layouts.
  public $viewContent     = '';
  public $viewStyleSheets = '';
  public $viewScripts     = '';
  public $viewDocType     = '';
  public $viewTitle       = '';
  public $viewCharSet     = '';
  public $viewLang        = '';

  /** @var array<string, true> Strings this view escaped, for escape-once checks. */
  private static $autoEscaped = array();
  /** @var int Nesting depth of render() calls. */
  private static $renderDepth = 0;
  /** Upper bound on remembered escaped strings (memory guard for long workers). */
  const AUTO_ESCAPED_LIMIT = 10000;

  // Block buffering state
  public $blocksCursor    = array();
  public $blocks          = array();
  public $blockCacheRules = array();
  public $lastBlock       = "";

  /**
   * @param string|null     $controllerName Controller name for path resolution.
   * @param string|null     $actionName     Action name for path resolution.
   * @param array|bool|null $helpers        Helper class names (bare or with 'Helper' suffix).
   */
  public function __construct(string|null $controllerName = null, string|null $actionName = null, mixed $helpers = null) {
    $this->controller = $controllerName;
    $this->action     = $actionName;
    if ($helpers) {
      $this->useHelpers($helpers);
    }
  }

  /**
   * Return the controller's public properties as a key/value map.
   *
   * @return array
   */
  protected function getActionVars(): array {
    $vars = get_object_vars($this->controllerObj);
    unset($vars['view']);
    unset($vars['helpers']);
    return $vars;
  }

  /**
   * Render and echo (or return) a partial element template.
   *
   * Templates live in app/Elements/. The `.elm.php` extension is appended
   * automatically if not already present.
   *
   * @param  string          $elementNameOrPath Element name or absolute path.
   * @param  array           $params            Variables available inside the template.
   * @param  CacheRules|null $cacheRules        Cache rules; null skips caching.
   * @param  bool            $return            True to return HTML; false to echo.
   * @return string|void                        HTML string when $return=true.
   */
  public function element(string $elementNameOrPath, array $params = [], ?CacheRules $cacheRules = null, bool $return = false) {

    $extension = TaphraString::endsWith($elementNameOrPath, ".elm.php") ? "" : ".elm.php";

    if ($elementNameOrPath[0] === "/") {
      $elementPath = APP_ELEMENT_PATH  . $elementNameOrPath . $extension;
    } else {
      $elementPath = APP_ELEMENT_PATH  . SEP . $elementNameOrPath . $extension;
    }

    if (empty($params)) {
      $params = array();
    }
    $params['actionvars'] = $this->getActionVars();

    $cacheFound = false;
    if ($cacheRules) {
      $cached = $this->getCachedElement($elementNameOrPath, $params, $cacheRules, $cacheFound);
    }

    if ($cacheFound) {
      $content = $cached;
    } else {
      $content = $this->render($elementPath, $params, true, false);
      if ($cacheRules) {
        Cache::getInstance()->cacheObject(Cache::getInstance()->getTemplateHash($elementPath, $params), $content, $cacheRules);
      }
    }

    if ($return)
      return $content;
    else
      echo $content;
  }

  /**
   * Render a template file directly (no cache check).
   *
   * Variables in $params are extracted into the template scope with XSS
   * escaping applied to scalar strings (SafeString values pass through raw).
   *
   * @param  string $viewFile    Absolute path to the template file.
   * @param  array  $params      Key/value pairs available as local variables.
   * @param  bool   $return      True to return HTML; false to echo.
   * @param  bool   $globalScope True to assign vars to $this (used for layouts).
   * @return string|void         HTML string when $return=true.
   * @throws TaphraException    When the template file cannot be found.
   */
  public function render(string $viewFile, array $params = [], bool $return = false, bool $globalScope = false) {

    if (self::$renderDepth === 0 && !$globalScope) {
      // A new top-level render: forget strings escaped by an earlier one.
      self::$autoEscaped = array();
    }

    if ($globalScope) {
      foreach ($params as $k => $v) {
        $this->$k = $v;
      }
    } else {
      foreach ($params as $k => $v) {
        $this->viewVars[$k] = $v;
        // XSS protection: escape top-level strings once; SafeString objects and
        // non-strings pass through raw (see the class docblock).
        if (is_string($v)) {
          $$k = self::escapeAndRemember($v);
        } else {
          $$k = $v;
        }
      }
    }

    // Inject helpers into the template namespace as local variables.
    // The helper name 'html' (or 'htmlHelper') resolves to $html in the template.
    if ($this->helpers) {
      $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
      foreach ($this->helpers as $helper) {
        $helperVar   = self::helperVariableName($helper);
        $helperClass = ucfirst($helper);
        $resolved    = false;
        // 1. Prefer app-namespaced helper (e.g. Admin\Helpers\Html).
        if ($ns) {
          $fqHelper = $ns . '\\Helpers\\' . $helperClass;
          if (class_exists($fqHelper)) {
            $helperClass = $fqHelper;
            $resolved    = true;
          }
        }
        // 2. Bare global-namespace class (e.g. HtmlHelper — legacy classmap).
        if (!$resolved && class_exists($helperClass)) {
          $resolved = true;
        }
        // 3. Framework built-in helper: Taphra\{Name}Helper (e.g. Taphra\HtmlHelper).
        if (!$resolved) {
          $tphrHelper = 'Taphra\\' . $helperClass;
          if (class_exists($tphrHelper)) {
            $helperClass = $tphrHelper;
            $resolved    = true;
          }
        }
        // 4. Framework helper with extra Helper suffix (e.g. Taphra\Html → Taphra\HtmlHelper).
        if (!$resolved) {
          $tphrHelper = 'Taphra\\' . $helperClass . 'Helper';
          if (class_exists($tphrHelper)) {
            $helperClass = $tphrHelper;
          }
        }
        // Expose as a local variable in the template scope (e.g. $html).
        if (!isset($$helperVar)) {
          $$helperVar = new $helperClass($this);
        }
      }
    }

    ob_start();
    self::$renderDepth++;
    try {
      $found = require($viewFile);
    } finally {
      self::$renderDepth--;
      $content = ob_get_contents();
      ob_end_clean();
    }
    if ($found === false) throw new TaphraException("Could not find renderable file $viewFile");

    if ($return)
      return $content;
    else
      echo $content;
  }

  /**
   * The template variable name for a helper: 'HtmlHelper' or 'html' gives
   * 'html', 'FormBuilderHelper' gives 'formBuilder', 'App\Helpers\UiHelper'
   * gives 'ui'.
   */
  public static function helperVariableName(string $helper): string {
    $pos  = strrpos($helper, '\\');
    $name = $pos === false ? $helper : substr($helper, $pos + 1);
    if (strlen($name) > 6 && substr($name, -6) === 'Helper') {
      $name = substr($name, 0, -6);
    }
    $name = str_replace(' ', '', ucwords(str_replace(array('_', '-'), ' ', $name)));
    return lcfirst($name);
  }

  /**
   * HTML-escape $value and remember the result, so that e() and the HTML
   * helpers know not to escape it a second time.
   */
  public static function escapeAndRemember(string $value): string {
    $escaped = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if ($escaped !== $value && count(self::$autoEscaped) < self::AUTO_ESCAPED_LIMIT) {
      self::$autoEscaped[$escaped] = true;
    }
    return $escaped;
  }

  /**
   * True when $value is a string the current render already HTML-escaped.
   *
   * Such a string holds no raw `<`, `>`, quotes or stray `&`, so printing it
   * as is can never inject markup.
   */
  public static function isAutoEscaped(mixed $value): bool {
    return is_string($value) && isset(self::$autoEscaped[$value]);
  }

  /**
   * Look up a cached element fragment.
   *
   * @param  string     $elementNameOrPath
   * @param  array      $params
   * @param  CacheRules $cacheRules
   * @param  bool       $cacheFound        Set to true when a cache hit is found.
   * @return string                        Cached HTML or empty string on miss.
   */
  protected function getCachedElement(string $elementNameOrPath, array $params, CacheRules $cacheRules, bool &$cacheFound): string {
    $cacheRules = $cacheRules ? $cacheRules : Cache::getInstance()->getActionCacheRules($this->controller, $this->action);
    $cacheFound = false;
    if ($cacheRules) {
      $cachedContent = Cache::getInstance()->getCachedObject(Cache::getInstance()->getTemplateHash($elementNameOrPath, $params), $cacheFound);
      if ($cacheFound) {
        return $cachedContent;
      }
    }
    return "";
  }

  /**
   * Return all view variables set during rendering.
   *
   * @return array
   */
  public function getViewVars(): array {
    return $this->viewVars;
  }

  /**
   * Add one or more helper classes to be available in the template.
   *
   * Accepts both 'Ui' and 'UiHelper' notation.
   *
   * @param string|array $helperArrayOrStr Helper name(s).
   */
  public function useHelpers(string|array $helperArrayOrStr): void {
    $helperArr = is_array($helperArrayOrStr) ? $helperArrayOrStr : array($helperArrayOrStr);
    foreach ($helperArr as &$h) {
      if (!TaphraString::endsWith($h, "Helper")) {
        $h .= "Helper";
      }
    }
    $this->helpers = array_merge($this->helpers, $helperArr);
  }

  /**
   * Return the list of active helper class names.
   *
   * @return array
   */
  public function getHelpers(): array {
    return $this->helpers;
  }

  /**
   * Generate a CSRF hidden input field.
   *
   * Templates call `echo $this->csrf()` to embed the token. Delegates to
   * Security::generateCsrfToken() — the same token that Controller::csrf() uses.
   *
   * @param  string $formId  Per-form identifier; defaults to 'default'
   * @return string          <input type="hidden" name="_csrf_token" value="...">
   */
  public function csrf(string $formId = ''): string
  {
    $token = Security::generateCsrfToken($formId);
    $id    = htmlspecialchars($formId !== '' ? $formId : 'default', ENT_QUOTES, 'UTF-8');
    $tok   = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="_csrf_token" value="' . $tok . '" data-csrf-form="' . $id . '">';
  }

  /**
   * Set the page title (injected into layouts via getTitle()).
   *
   * @param string $title Page title.
   */
  public function setTitle(string $title): void {
    $this->title = $title;
  }

  /**
   * Return the page title.
   *
   * @return string
   */
  public function getTitle(): string {
    return $this->title;
  }

  /**
   * Set the HTML doctype (Html::DOCTYPE_*).
   *
   * @param string $docType
   */
  public function setDocType(string $docType): void {
    $this->docType = $docType;
  }

  /**
   * Return the HTML doctype string.
   *
   * @return string
   */
  public function getDocType(): string {
    return $this->docType;
  }

  /**
   * Return the BCP-47 language tag.
   *
   * @return string
   */
  public function getLang(): string {
    return $this->lang;
  }

  /**
   * Set the BCP-47 language tag (Html::LANG_*).
   *
   * @param string $lang
   */
  public function setLang(string $lang): void {
    $this->lang = $lang;
  }

  /**
   * Return the HTML character set constant.
   *
   * @return string
   */
  public function getCharSet(): string {
    return $this->charSet;
  }

  /**
   * Set the HTML character set (Html::CHARSET_*).
   *
   * @param string $charSet
   */
  public function setCharSet(string $charSet): void {
    $this->charSet = $charSet;
  }

  /**
   * Register a CSS file or inline style block.
   *
   * @param string $cssFileOrCode URL to a stylesheet, or inline CSS string.
   * @param bool   $inline        True to render as a <style> block; false as <link>.
   */
  public function addCss(string $cssFileOrCode, bool $inline = false): void {
    $this->cssArr[] = array("css" => $cssFileOrCode, "inline" => $inline);
  }

  /**
   * Register a JS file or inline script block.
   *
   * @param string $jsFileOrCode URL to a JS file, or inline JS string.
   * @param bool   $inline       True to render as a <script> block; false as <script src="...">.
   */
  public function addJS(string $jsFileOrCode, bool $inline = false): void {
    $this->jsArr[] = array("js" => $jsFileOrCode, "inline" => $inline);
  }

  /**
   * Replace all registered CSS files/blocks.
   *
   * @param string[] $cssFileArr List of CSS URLs or inline CSS strings.
   * @param bool     $inline     Applied to all entries in the list.
   */
  public function setCss(array $cssFileArr, bool $inline = false): void {
    $this->cssArr = array();
    foreach ($cssFileArr as $css) {
      $this->cssArr[] = array("css" => $css, "inline" => $inline);
    }
  }

  /**
   * Replace all registered JS files/blocks.
   *
   * @param string[] $jsFileArr List of JS URLs or inline JS strings.
   * @param bool     $inline    Applied to all entries in the list.
   */
  public function setJs(array $jsFileArr, bool $inline = false): void {
    $this->jsArr = array();
    foreach ($jsFileArr as $js) {
      $this->jsArr[] = array("js" => $js, "inline" => $inline);
    }
  }

  /**
   * Return the raw CSS registration array.
   *
   * @return array
   */
  public function getCss(): array {
    return $this->cssArr;
  }

  /**
   * Return the raw JS registration array.
   *
   * @return array
   */
  public function getJs(): array {
    return $this->jsArr;
  }

  /**
   * Render all registered CSS entries as <link> / <style> HTML tags.
   *
   * @return string HTML string of stylesheet tags.
   */
  public function getStyleSheetHtml(): string {
    $tagHelper = new HtmlHelper($this);
    $strBits   = array();
    foreach ($this->cssArr as $cssFile) {
      $strBits[] = $tagHelper->css($cssFile['css'], $cssFile['inline']);
    }
    return implode("\n", $strBits);
  }

  /**
   * Render all registered JS entries as <script> HTML tags.
   *
   * @return string HTML string of script tags.
   */
  public function getScriptHtml(): string {
    $tagHelper = new HtmlHelper($this);
    $strBits   = array();
    foreach ($this->jsArr as $jsFile) {
      $strBits[] = $tagHelper->script($jsFile['js'], $jsFile['inline']);
    }
    return implode("\n", $strBits);
  }

  //////////////////////////////////////////////////////////////////////////////
  // Block Management
  //////////////////////////////////////////////////////////////////////////////

  /**
   * Begin capturing output into a named block.
   *
   * @param string $blockName Unique block identifier.
   */
  public function startBlock(string $blockName): void {
    $this->blocks[$blockName] = "";
    $bufferLength = ob_get_length();
    if (!$bufferLength) {
      ob_start();
    }
    $this->blocksCursor[$blockName] = $bufferLength;
    $this->lastBlock = $blockName;
  }

  /**
   * Stop capturing output for the named block and store the result.
   *
   * @param string $blockName Unique block identifier matching startBlock().
   */
  public function endBlock(string $blockName): void {
    if (!isset($this->blocksCursor[$blockName])) {
      $this->log("$blockName doesn't exist", Logger::TYPE_WARNING);
      return;
    }
    $content = ob_get_contents();
    $this->blocks[$blockName] = substr($content, $this->blocksCursor[$blockName]);

    if ($this->lastBlock == $blockName) {
      ob_clean();
    }
  }

  /**
   * Echo or return the contents of a previously captured block.
   *
   * @param  string $blockName Block identifier.
   * @param  bool   $return    True to return; false to echo.
   * @return string|void       HTML string when $return=true.
   */
  public function block(string $blockName, bool $return = false) {
    if ($return) {
      return $this->blocks[$blockName];
    }
    echo $this->blocks[$blockName];
  }

  /**
   * Begin capturing a block that will be cached when endCachedBlock() is called.
   *
   * @param string     $blockName  Block identifier.
   * @param CacheRules $cacheRules Cache expiry rules.
   */
  public function startCachedBlock(string $blockName, CacheRules $cacheRules): void {
    $this->startBlock($blockName);
    $this->blockCacheRules[$blockName] = $cacheRules;
  }

  /**
   * Stop capturing a cached block, store the HTML, and cache it.
   *
   * @param string $blockName Block identifier matching startCachedBlock().
   */
  public function endCachedBlock(string $blockName): void {
    $this->endBlock($blockName);
    $content    = $this->block($blockName, true);
    $context    = ($this->controller . "_" . $this->action);
    $cacheRules = $this->blockCacheRules[$blockName];
    Cache::getInstance()->cacheObject(
      Cache::getInstance()->getObjectHash($blockName, "CACHEDBLOCK_{$context}"),
      $content,
      $cacheRules
    );
    unset($this->blocks[$blockName]);
  }

  /**
   * Echo or return the cached version of a block.
   *
   * @param  string $blockName Block identifier.
   * @param  bool   $return    True to return; false to echo.
   * @return string|void       HTML string when $return=true.
   */
  public function cachedBlock(string $blockName, bool $return = false) {
    $context    = ($this->controller . "_" . $this->action);
    $cacheFound = false;
    $content = Cache::getInstance()->getCachedObject(
      Cache::getInstance()->getObjectHash($blockName, "CACHEDBLOCK_{$context}"),
      $cacheFound
    );
    if ($return) {
      return $content;
    }
    echo $content;
  }

}
