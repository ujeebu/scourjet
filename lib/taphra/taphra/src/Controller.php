<?php
namespace Taphra;

use Taphra\Cache\Cache;
use Taphra\Cache\CacheRules;
use Taphra\Cache\CacheStats;

/*
Taphra (https://github.com/taphra/taphra)
*/

/**
 * Base MVC controller.
 *
 * Every app controller extends AppController → Controller.
 * URL `/foo/bar` maps to `FooController::bar()`.
 *
 * ## Rendering
 *
 *   // Render the default view (controller/action.tpl.php):
 *   $this->render();
 *
 *   // Render a specific view with a specific layout:
 *   $this->render('my_view', 'minimal');
 *
 *   // Capture rendered HTML without echoing:
 *   $html = $this->render(null, null, false);
 *
 * ## CSRF protection
 *
 * Set `protected $autoVerifyCsrf = true` in your subclass to auto-verify
 * CSRF tokens on all mutating requests (POST/PUT/PATCH/DELETE).
 * Generate the token in a view with `echo $this->csrf()`.
 *
 * ## Server-Sent Events
 *
 *   public function stream() {
 *     $this->sse(AI::stream([['role'=>'user','content'=>'Hello']]));
 *   }
 */
#[\AllowDynamicProperties]
class Controller extends TaphraObject {

  public $name        = "";         //name of the controller
  public $viewName    = "";         //name of view

	/**
	 * @var View
	 */
  public $view        = false;      //view object
  public $viewTitle   = false;      //Title of view
  public $action      = '';         //currently executed action
  public $autoRender  = false;      //automatically render view at end of action?
  public $layout      = 'default';  //name of layout
  private $rendering  = false;      
  
  
  // Normal (non-merge) inheritance, unlike CakePHP.
  public $helpers  = false;         //Helper names to be instantiated automatically by controller via view class

  public $theme    = '';
  
  /**
   * Widgets used within controller
   * 
   * @var array
   */
  protected $widgets = array();

  /**
   * Empty: the FrontController sets the controller's name and action after
   * creating it (with no arguments), so a subclass constructor must not
   * require parameters.
   */
  public function __construct() {}

  /**
   * Hook called when parameter validation fails.
   * Override in a subclass to redirect or show an error.
   */
  public function onInvalidParams(): void {}

  /**
   * Validate parameters passed to the action.
   *
   * @param  array $params URL / query-string parameters
   * @return bool          True if valid, false otherwise
   */
  public function validateParams(mixed $params): bool
  {
    return true;
  }

  /**
   * Hook executed after the action, whether or not the output was served from cache.
   *
   * @param string $renderedContent Rendered HTML (passed by reference).
   */
  public function afterAction(string &$renderedContent): void {}

  /**
   * Hook executed before rendering the view associated with the action.
   */
  public function beforeRender(): void {}

  /**
   * Hook executed after rendering the view associated with the action.
   *
   * @param string $renderedContent Rendered HTML (passed by reference).
   */
  public function afterRender(string &$renderedContent): void {}

  /**
   * @param  string     $controllerName
   * @param  string     $action
   * @param  array|bool $helpers
   * @return View
   */
  protected function instantiateView(string $controllerName, string $action, array|bool $helpers): View {
    $view = new View($controllerName,$action,$helpers);
    $view->controllerObj = &$this;
    
    return $view;
  }

  /**
   *
   * @param string $viewName
   * @param string $layout
   * @param string $output
   * @return mixed
   *
   * If no caching rules are provided, the caching rules as per the config is used (when applicable).
   * To skip caching, supply false to cacheRules
   * 
   */
  public function render(string|null $viewName = null, mixed $layout = null, bool $output = true, CacheRules|null $cacheRules = null): string|bool {
    

    $viewName = $viewName ?  $viewName : ($this->viewName ? $this->viewName : $this->action);
    $layout = $layout ? $layout : $this->layout;
    $extension = TaphraString::endsWith($viewName, ".tpl.php") ? "" : ".tpl.php";
    $viewPath = (APP_VIEW_PATH . SEP . strtolower($this->name) . SEP . $viewName . $extension);
    
    if ($cacheRules !== false) {
      $cacheRules = $cacheRules ? $cacheRules : Cache::getInstance()->getActionCacheRules($this->name, $this->action);
      if ($cacheRules && $cacheRules->isActive()) {
        $cacheFound = false;
        $cacheInstance = Cache::getInstance();
        $cacheKey = "VIEW_" . $this->name . "_" . $layout . "_" . md5(http_build_query($_GET));
        $cachedContent = $cacheInstance->getCachedObject($cacheInstance->getObjectHash($viewPath, $cacheKey), $cacheFound);
        if ($cacheFound) {
          if ($output) {
            echo $cachedContent;
            return true;
          }
          return $cachedContent;
        }
      }
    }

    return $this->directRender($viewName, $layout, $output, $cacheRules);
  }

  /**
   * Renders a provided *file* without checking the cache.
   *
   * @param  string          $filePath   Absolute path to the template file.
   * @param  string|null     $layout     Layout name; null uses $this->layout; false skips layout.
   * @param  bool            $output     True to echo; false to return HTML string.
   * @param  CacheRules|null $cacheRules Cache rules; null to skip caching.
   * @param  array|bool      $viewVars   Variables to pass to the view; false uses controller properties.
   * @return string|bool                 HTML string when $output=false, true when echoed.
   * @throws TaphraException
   */
  public function fileDirectRender(string $filePath, mixed $layout = null, bool $output = true, CacheRules|null $cacheRules = null, array|bool $viewVars = false): string|bool {
    $this->rendering = true;
    
    //Render view
    $this->view = $this->instantiateView($this->name,$this->action,$this->helpers);
    $this->view->setTitle($this->viewTitle);
    
    $viewParams = $viewVars ? $viewVars : get_object_vars($this);
    unset($viewParams['view']);
    
    try {
      $content = $this->view->render($filePath, $viewParams,true,false);
    } catch (TaphraException $e) {
      throw $e;
    }

    //Render layout
    if ($layout !== false) {
      $layout = $layout != null ? $layout : $this->layout;
      $extension = TaphraString::endsWith($layout, ".lyt.php") ? "" : ".lyt.php";
      $lytPath = APP_LYT_PATH . SEP . $layout . $extension;
      try {
        $scripts = $this->view->getScriptHtml();
        $styleSheets = $this->view->getStyleSheetHtml();
        $docType = $this->view->getDocType();
        $title   = $this->view->getTitle();
        $lang    = $this->view->getLang();
        $charSet = $this->view->getCharSet();
        
        //to be used in the layout
        $actionVars = $viewParams;
        
        $layoutLocalVars = array(
                                "viewContent" => $content,
                                "viewStyleSheets"=>$styleSheets,
                                "viewScripts"=>$scripts,
                                "viewDocType"=>$docType,
                                "viewTitle"=>$title,
                                "viewCharSet"=>$charSet,
                                "viewLang"=>$lang,
                                'viewVars' => $actionVars
                               );
        $content = $this->view->render($lytPath,$layoutLocalVars,true,true); //true for global scope
      } catch (TaphraException $e) {
        throw $e;
      }
    }
    
    $this->rendering = false;

    //Cache content if applicable
    if ($cacheRules && $cacheRules->isActive()) {
      $cacheKey = "VIEW_" . $this->name . "_" . $layout . "_" . md5(http_build_query($_GET));
      Cache::getInstance()->cacheObject(Cache::getInstance()->getObjectHash($filePath, $cacheKey), $content, $cacheRules);
    }

    if ($output) {
      echo $content;
      return true;
    }
    
    return $content;
  }
  
  /**
   * Render a named view without checking the cache.
   *
   * Resolves the view path from the controller name and $viewName, then
   * delegates to fileDirectRender().
   *
   * @param  string|null     $viewName   View file name (without .tpl.php); defaults to the current action.
   * @param  string|null     $layout     Layout name; null uses $this->layout; false skips layout.
   * @param  bool            $output     True to echo; false to return HTML string.
   * @param  CacheRules|null $cacheRules Cache rules; null to skip caching.
   * @param  array|bool      $viewVars   Variables to pass to the view; false uses controller properties.
   * @return string|bool                 HTML string when $output=false, true when echoed.
   * @throws TaphraException
   */
  public function directRender(string|null $viewName = null, mixed $layout = null, bool $output = true, CacheRules|null $cacheRules = null, array|bool $viewVars = false): string|bool {
    $viewName = $this->viewName ?  $this->viewName : ($viewName ? $viewName : $this->action);
    $viewDir  = APP_VIEW_PATH . SEP . strtolower($this->name) . SEP;
    $viewPath = $viewDir . $viewName . ".tpl.php";

    // Fallback: if the exact file doesn't exist, try the snake_case equivalent.
    // This allows camelCase action names (e.g. showLogin) to resolve to
    // snake_case view files (e.g. show_login.tpl.php), which is a common convention.
    if (!file_exists($viewPath)) {
      $snakeName = strtolower(preg_replace('/(?<=\w)([A-Z])/', '_$1', $viewName));
      $snakePath = $viewDir . $snakeName . ".tpl.php";
      if (file_exists($snakePath)) {
        $viewPath = $snakePath;
      }
    }

    return $this->fileDirectRender($viewPath,$layout,$output,$cacheRules,$viewVars);
  }
  
  /**
   * Render an email template from app/Views/Emails/<controller>/<viewName>.tpl.php.
   *
   * Identical to directRender() except the view path is rooted at APP_EMAIL_PATH
   * instead of APP_VIEW_PATH. Used by Email::render() and any action that needs
   * to preview an email in the browser.
   *
   * @param  string|null     $viewName   View file name (without .tpl.php); defaults to the current action.
   * @param  string|null     $layout     Layout name; null uses $this->layout; false skips layout.
   * @param  array|bool      $viewVars   Variables to pass to the view; false uses controller properties.
   * @param  bool            $output     True to echo; false to return HTML string.
   * @param  CacheRules|null $cacheRules Cache rules; null to skip caching.
   * @return string|bool                 HTML string when $output=false, true when echoed.
   * @throws TaphraException
   */
  public function emailRender(string|null $viewName = null, mixed $layout = null, array|bool $viewVars = false, bool $output = true, CacheRules|null $cacheRules = null): string|bool {
    $viewName = $this->viewName ?  $this->viewName : ($viewName ? $viewName : $this->action);
    if ($this->name) {
      $controllerPart = SEP . strtolower($this->name);
    } else {
      $controllerPart = '';
    }
    $viewPath = APP_EMAIL_PATH . $controllerPart . SEP . $viewName . ".tpl.php";

    return $this->fileDirectRender($viewPath,$layout,$output,$cacheRules,$viewVars);
  }

  /**
   * Renders a partial element template (app/Elements/<name>.elm.php).
   *
   * @param  string          $elementName Element file name (without extension).
   * @param  array           $params      Variables available inside the element template.
   * @param  bool            $output      True to echo; false to return HTML string.
   * @param  CacheRules|null $cacheRules  Cache rules; null to skip caching.
   * @return string|bool                  HTML string when $output=false, true when echoed.
   */
  public function renderElement(string $elementName, array $params = [], bool $output = true, CacheRules|null $cacheRules = null): string|bool {
    $elementPath = APP_ELEMENT_PATH . SEP . $elementName . ".elm.php";

    if ($cacheRules !== null) {
      $cacheRules = $cacheRules ? $cacheRules : Cache::getInstance()->getActionCacheRules($this->name, $this->action);
      if ($cacheRules && $cacheRules->isActive()) {
        $cacheInstance = Cache::getInstance();
        $cacheFound    = false;
        $elemKey = "ELEMENT_" . $this->name . "_" . $this->action . "_" . md5(serialize($params));
        $cachedContent = $cacheInstance->getCachedObject($cacheInstance->getObjectHash($elementPath, $elemKey),$cacheFound);
        if ($cachedContent !== FALSE) {
          if ($output) {
            echo $cachedContent;
            return true;
          }
          return $cachedContent;
        }
      }
    }

    $view = $this->instantiateView($this->name,$this->action,$this->helpers);
    if (empty($params)) {
      $params = array();
    }
    $params['actionvars'] = get_object_vars($this);
    
    try {
      $content = $view->render($elementPath, $params,!$output,false);
    } catch (TaphraException $e) {
      throw $e;
    }

    //Cache content if applicable
    if ($cacheRules && $cacheRules->isActive()) {
      $elemKey = "ELEMENT_" . $this->name . "_" . $this->action . "_" . md5(serialize($params));
      Cache::getInstance()->cacheObject(Cache::getInstance()->getObjectHash($elementPath, $elemKey), $content, $cacheRules);
    }

    if ($output) {
      echo $content;
      return true;
    }
    return $content;
  }

  /**
   * Instantiate and register a widget from within a controller action.
   *
   * @param  string     $widgetName  Widget name (e.g. 'UserCard' → UserCardWidget).
   * @param  array|bool $params      Parameters forwarded to the widget constructor.
   * @return bool                    False if not currently rendering.
   */
  protected function widget(string $widgetName, array|bool $params = false): bool {
    //Make sure we are rendering
    if (!$this->rendering)
      return false;

    //Instantiate widget
    $widgetClass = \Taphra\Framework::getInstance()->getInflector()->studlyCaps($widgetName) . "Widget";
    
    try {
      $widget = new $widgetClass($this->view, $this);
    } catch (\Exception $e) {
      throw new TaphraException("Widget Class $widgetClass was not found");
    }

    //1. Register with controller
    $this->widgets[] = $widget;
    //2. Render widget interface
    //3. Execute the onLoad hook
    return true;
  }
  
  
  /**
   * Redirect to a URL and halt execution.
   *
   * @param  string $url Destination URL.
   * @return never
   */
  protected function redirect(string $url): never
  {
    header("Location: $url");
    exit(0);
  }

  /**
   * Return the theme slug for use in asset paths.
   *
   * @return string  URL-safe theme slug, or empty string if no theme is set.
   */
  public function getNormalizedThemeName(): string {
    return $this->theme ? trim(\Taphra\Framework::getInstance()->getInflector()->slug($this->theme)) : "";
  }

  // -------------------------------------------------------------------------
  // CSRF protection
  // -------------------------------------------------------------------------

  /**
   * Set to true in a subclass to auto-verify CSRF tokens in beforeAction() on
   * every request that is not GET, HEAD or OPTIONS. The skeleton's
   * AppController turns it on.
   *
   * @var bool
   */
  protected $autoVerifyCsrf = false;

  /**
   * Generate a CSRF token and return an HTML hidden input element.
   *
   * Call from a view or action to embed the token:
   *   echo $this->csrf();
   *
   * @param string $formId  Per-form identifier; defaults to 'default'
   * @return string         <input type="hidden" name="_csrf_token" value="...">
   */
  protected function csrf(string $formId = ''): string
  {
    $token = Security::generateCsrfToken($formId);
    $id    = htmlspecialchars($formId !== '' ? $formId : 'default', ENT_QUOTES, 'UTF-8');
    $tok   = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="_csrf_token" value="' . $tok . '" data-csrf-form="' . $id . '">';
  }

  /**
   * Verify the CSRF token submitted with the current request.
   * Throws TaphraException (403) on failure.
   *
   * @param string $formId  Must match the formId used when generating the token
   * @throws \Taphra\Exceptions\ForbiddenException
   */
  public function verifyCsrf(string $formId = ''): void
  {
    $token = $_POST['_csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!Security::validateCsrfToken($token, $formId)) {
      throw new \Taphra\Exceptions\ForbiddenException('Invalid or missing CSRF token.');
    }
  }

  /**
   * Hook executed before every action.
   * When $autoVerifyCsrf is true, mutating requests are CSRF-verified automatically.
   */
  public function beforeAction() {
    if ($this->autoVerifyCsrf) {
      // Every method but the safe ones (GET, HEAD, OPTIONS) can change state,
      // custom verbs included. Routes that bind an action to POST keep GET
      // away from it (405), so a link or an <img> cannot run it.
      $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
      if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        $this->verifyCsrf();
      }
    }
  }

  // ── Server-Sent Events ────────────────────────────────────────────────────

  /**
   * Emit a Server-Sent Events response from a generator.
   *
   * Sends the proper SSE headers and flushes each yielded string as a
   * `data: <chunk>\n\n` SSE event. Execution does NOT return to the
   * action after this call.
   *
   *   public function chat() {
   *     $this->sse(AI::stream([['role'=>'user','content'=>'Hello']]));
   *   }
   *
   *   public function events() {
   *     $this->sse(function() {
   *       yield 'first chunk';
   *       yield 'second chunk';
   *     });
   *   }
   *
   * @param  \Generator|\Closure  $source  A Generator, or a closure that returns one
   *                                    (a string or array callable is not accepted)
   */
  protected function sse(\Generator|\Closure $source): never
  {
    // Release the session lock: a long stream must not block the user's
    // other requests (session values set during the stream are not saved).
    if (session_status() === PHP_SESSION_ACTIVE) {
      session_write_close();
    }

    // Disable output buffering so chunks reach the client immediately
    while (ob_get_level() > 0) {
      ob_end_clean();
    }

    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no'); // nginx: disable proxy buffering

    if ($source instanceof \Closure) {
      $source = $source();
    }

    foreach ($source as $chunk) {
      if ($chunk === null || $chunk === '') {
        continue;
      }
      // Escape newlines in data; multi-line content uses multiple data: lines
      $lines = explode("\n", (string) $chunk);
      foreach ($lines as $line) {
        echo 'data: ' . $line . "\n";
      }
      echo "\n";
      flush();

      if (connection_aborted()) {
        break;
      }
    }

    // Send a final done event
    echo "data: [DONE]\n\n";
    flush();

    exit(0);
  }

  // ── HTMX helpers ─────────────────────────────────────────────────────────

  /**
   * True when the request was initiated by HTMX (HX-Request header present).
   */
  public function isHtmx(): bool
  {
    return isset($_SERVER['HTTP_HX_REQUEST']) && $_SERVER['HTTP_HX_REQUEST'] === 'true';
  }

  /**
   * The CSS id/selector of the HTMX target element, or empty string.
   */
  protected function htmxTarget(): string
  {
    return $_SERVER['HTTP_HX_TARGET'] ?? '';
  }

  /**
   * The id of the element that triggered the HTMX request, or empty string.
   */
  protected function htmxTrigger(): string
  {
    return $_SERVER['HTTP_HX_TRIGGER'] ?? '';
  }

  /**
   * The name of the element that triggered the HTMX request, or empty string.
   */
  protected function htmxTriggerName(): string
  {
    return $_SERVER['HTTP_HX_TRIGGER_NAME'] ?? '';
  }

  /**
   * The browser URL at the time of the HTMX request, or empty string.
   */
  protected function htmxCurrentUrl(): string
  {
    return $_SERVER['HTTP_HX_CURRENT_URL'] ?? '';
  }

  /**
   * Render a view fragment without a layout — the standard response for HTMX requests.
   *
   * Variables in $vars are merged on top of the current controller properties and
   * made available inside the template, exactly as with render().
   *
   * Typical pattern:
   *   public function index() {
   *     $this->items = $this->itemStore->findAll();
   *     if ($this->isHtmx()) {
   *       return $this->renderPartial('_list');   // returns just the <ul>
   *     }
   *     return $this->render();                   // full page on first load
   *   }
   *
   * @param  string $viewName  Template name without extension (e.g. '_row', 'index')
   * @param  array  $vars      Extra template variables (merged over controller properties)
   * @param  bool   $output    True to echo; false to return the HTML string
   * @return string|bool
   */
  protected function renderPartial(string $viewName, array $vars = [], bool $output = true)
  {
    $viewPath = APP_VIEW_PATH . SEP . strtolower($this->name) . SEP . $viewName . '.tpl.php';
    $viewVars = array_merge(get_object_vars($this), $vars);
    return $this->fileDirectRender($viewPath, false, $output, null, $viewVars);
  }

  /**
   * Trigger a full client-side redirect via HX-Redirect. Halts execution.
   *
   * Use instead of redirect() inside HTMX handlers — the response may be
   * a 200 with a partial body, so a normal Location header is ignored by HTMX.
   *
   * @param string $url  Destination URL
   * @return never
   */
  protected function htmxRedirect(string $url): never
  {
    header('HX-Redirect: ' . $url);
    exit(0);
  }

  /**
   * Trigger a full page refresh in the browser. Halts execution.
   *
   * @return never
   */
  protected function htmxRefresh(): never
  {
    header('HX-Refresh: true');
    exit(0);
  }

  /**
   * Push a URL onto the browser history stack (HX-Push-Url header).
   *
   * @return $this
   */
  protected function htmxPushUrl(string $url): self
  {
    header('HX-Push-Url: ' . $url);
    return $this;
  }

  /**
   * Override the swap method for this response (HX-Reswap).
   * Values: innerHTML, outerHTML, beforebegin, afterbegin, beforeend, afterend, delete, none
   *
   * @return $this
   */
  protected function htmxReswap(string $strategy): self
  {
    header('HX-Reswap: ' . $strategy);
    return $this;
  }

  /**
   * Override the target element for this response (HX-Retarget).
   *
   * @param  string $selector  CSS selector
   * @return $this
   */
  protected function htmxRetarget(string $selector): self
  {
    header('HX-Retarget: ' . $selector);
    return $this;
  }

  /**
   * Trigger one or more client-side events after the response is processed (HX-Trigger).
   *
   * Pass a string for a plain event name, or an array for events with detail data:
   *   $this->htmxTriggerEvent('itemSaved');
   *   $this->htmxTriggerEvent(['itemSaved' => ['id' => 42]]);
   *
   * @param  string|array $event
   * @return $this
   */
  protected function htmxTriggerEvent(string|array $event): self
  {
    if (is_array($event)) {
      header('HX-Trigger: ' . json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    } else {
      header('HX-Trigger: ' . $event);
    }
    return $this;
  }

  // ── Form validation ───────────────────────────────────────────────────────

  /**
   * Validate $data against $rules and return only the validated fields on success.
   *
   * On failure the method never returns — it exits after sending the appropriate
   * error response for the request type:
   *
   *   JSON request     → 422 Unprocessable Entity with errors array
   *   Regular request  → flash errors + old input, redirect back (HTTP_REFERER)
   *
   * In both failure paths $this->errors is also set to an ErrorBag so callers
   * that catch the exit (e.g. tests with output buffering) can inspect errors.
   *
   * For HTMX forms use Validator::make() directly — the pattern is only 4 lines
   * and returning a partial is more appropriate than a redirect (see docs).
   *
   * Usage:
   *   $data = $this->validate($_POST, [
   *     'name'  => 'required|max:100',
   *     'email' => 'required|email',
   *   ]);
   *   // $data contains only 'name' and 'email' — no unvetted keys
   *
   * @param  array  $data   Input data (usually $_POST)
   * @param  array  $rules  Validation rules (field => rule string)
   * @return array          Validated fields (keys matching $rules only)
   */
  protected function validate(array $data, array $rules): array
  {
    $v = Validator::make($data, $rules)->validate();

    if (!$v->fails()) {
      // Whitelist: return only fields that have a rule defined
      return array_intersect_key($data, $rules);
    }

    // JSON / API client
    $accept      = $_SERVER['HTTP_ACCEPT']   ?? '';
    $contentType = $_SERVER['CONTENT_TYPE']  ?? '';
    $isJson      = strpos($accept, 'application/json') !== false
                || strpos($contentType, 'application/json') !== false;

    if ($isJson) {
      // The errors go back in the response; nothing is flashed for a next page.
      $this->errors = new \Taphra\Http\ErrorBag($v->errors());
      \Taphra\Http\ErrorBag::setCurrent($this->errors);
      http_response_code(422);
      header('Content-Type: application/json; charset=utf-8');
      echo json_encode([
        'type'   => 'about:blank',
        'title'  => 'Unprocessable Entity',
        'status' => 422,
        'detail' => 'The given data was invalid.',
        'errors' => $v->errors(),
      ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      exit(1);
    }

    // Traditional form: flash errors and input (never passwords), redirect back
    $this->withErrors($v->errors(), $data);
    $back = $_SERVER['HTTP_REFERER'] ?? '/';
    $this->redirect($back);
    exit(0); // redirect() already exits; this silences static analysis
  }

  /**
   * Set validation errors on this controller and register them globally for
   * the error() helper. Also flashes them (and $old, without password-like
   * fields) to the session for the next page, e.g. after a redirect back.
   *
   * Call this manually when you need to re-display a form with errors without
   * going through validate() — e.g. after a database conflict:
   *
   *   $this->withErrors(['email' => ['Email already taken.']]);
   *   return $this->render('create');
   *
   * @param  array  $errors  Field → message(s) map
   * @param  array  $old     Input to flash as old values (optional)
   * @return $this
   */
  protected function withErrors(array $errors, array $old = []): self
  {
    $bag = new \Taphra\Http\ErrorBag($errors);
    \Taphra\Http\ErrorBag::setCurrent($bag);
    $this->errors = $bag;

    // Stored in the session (started if needed) for the page that shows the
    // form again; password-like fields are not kept as old input.
    \Taphra\Http\FormFlash::put($errors, $old);

    return $this;
  }

  /**
   * Read validation errors from the session flash and return an ErrorBag.
   *
   * Clears the flash after reading so errors only show once.
   * Registers the bag as current so the error() helper works.
   *
   * Call in the action that shows the form:
   *   $this->errors = $this->errors();
   *
   * @return \Taphra\Http\ErrorBag
   */
  protected function errors(): \Taphra\Http\ErrorBag
  {
    $raw = \Taphra\Http\FormFlash::pullErrors();

    $bag = new \Taphra\Http\ErrorBag($raw);
    \Taphra\Http\ErrorBag::setCurrent($bag);
    return $bag;
  }

  // ── Authorization (Pundit-style policies) ─────────────────────────────────

  /**
   * Assert the current user passes a policy check; throw a 403 exception otherwise.
   *
   * Policies are auto-discovered from app/Policies/<Policy>Policy.php.
   *
   *   $this->authorize('update', 'Post', $post);   // PostPolicy::update($user, $post)
   *   $this->authorize('create', 'Post');           // PostPolicy::create($user)
   *
   * @param  string $ability   Policy method name (e.g. 'update', 'delete')
   * @param  string $policy    Resource/policy name (e.g. 'Post') → PostPolicy
   * @param  mixed  $resource  Resource data forwarded to the policy method (optional)
   * @throws TaphraException  403 when denied
   */
  protected function authorize(string $ability, string $policy, mixed $resource = null): void
  {
    \Taphra\Auth\PolicyGate::authorize($ability, $policy, $resource);
  }

  /**
   * Check whether the current user passes a policy check (returns bool, no throw).
   *
   *   if ($this->can('delete', 'Post', $post)) { ... }
   *
   * @param  string $ability
   * @param  string $policy
   * @param  mixed  $resource
   * @return bool
   */
  protected function can(string $ability, string $policy, mixed $resource = null): bool
  {
    return \Taphra\Auth\PolicyGate::check($ability, $policy, $resource);
  }

}
