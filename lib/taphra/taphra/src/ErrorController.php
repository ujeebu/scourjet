<?php
namespace Taphra;

/*

Taphra (https://github.com/taphra/taphra)

*/

class ErrorController extends Controller {

  /** @var int The status of the error being shown (a local $httpCode in error views). */
  public $httpCode = 500;

  /** @var string Its reason phrase, e.g. "Too Many Requests" ($reasonPhrase in views). */
  public $reasonPhrase = '';

  /**
   * Handle a framework error.
   *
   * Behaviour varies by context:
   *
   *  CLI  — writes a formatted error + stack trace to STDERR.
   *  JSON — returns a JSON error body (triggered by Accept: application/json
   *          or X-Requested-With: XMLHttpRequest).
   *  Web: renders error404.tpl.php or error500.tpl.php from the app views
   *          directory. Falls back to an inline HTML response if the template
   *          does not exist.
   *
   * @param array $errorArr  Keys: errno, errstr, context, trace
   */
  public function onError(array $errorArr): void {
    $this->errorArray = $errorArr;
    $httpCode = $this->resolveHttpCode($errorArr);

    // ── CLI ──────────────────────────────────────────────────────────────────
    if ($this->runsInConsole()) {
      $msg  = $errorArr['errstr'] ?? 'Unknown error';
      $code = $errorArr['errno']  ?? 0;

      fwrite(STDERR, "\n[ERROR {$code}] {$msg}\n");

      if (!empty($errorArr['trace']) && is_array($errorArr['trace'])) {
        fwrite(STDERR, "\nStack trace:\n");
        foreach ($errorArr['trace'] as $i => $line) {
          fwrite(STDERR, "  #{$i} {$line}\n");
        }
      }

      return;
    }

    // ── JSON API request ─────────────────────────────────────────────────────
    $acceptHeader  = $_SERVER['HTTP_ACCEPT']          ?? '';
    $requestedWith = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '');

    if (strpos($acceptHeader, 'application/json') !== false || $requestedWith === 'xmlhttprequest') {
      if (!headers_sent()) {
        http_response_code($httpCode);
        header('Content-Type: application/json');
      }
      // Outside development (staging included) the message may name files
      // or queries: send the status's own reason phrase (Unauthorized,
      // Method Not Allowed ...).
      $message = \Taphra\Framework::mode() === \Taphra\Framework::DEVELOPMENT
        ? ($errorArr['errstr'] ?? self::reasonPhrase($httpCode))
        : self::reasonPhrase($httpCode);
      echo json_encode([
        'error'   => true,
        'message' => $message,
        'code'    => $httpCode,
      ]);
      return;
    }

    // ── Web — render error template ──────────────────────────────────────────
    if (!headers_sent()) {
      http_response_code($httpCode);
    }

    // The app's view for this status (error403, error429 ...), else its
    // generic error.tpl.php (given $httpCode and $reasonPhrase), else
    // error500 for a server error; a client error never shows the 500 page.
    $this->httpCode     = $httpCode;
    $this->reasonPhrase = self::reasonPhrase($httpCode);
    $templates = ['error' . $httpCode, 'error'];
    if ($httpCode >= 500) {
      $templates[] = 'error500';
    }
    foreach ($templates as $template) {
      $file = defined('APP_VIEW_PATH') ? APP_VIEW_PATH . SEP . $template . '.tpl.php' : '';
      if ($file !== '' && file_exists($file)) {
        $this->fileDirectRender($file, $this->errorLayout());
        return;
      }
    }

    // Fallback — no template file; emit minimal inline HTML
    echo $this->inlineFallback($httpCode);
  }

  /**
   * Whether this is a console run (php taphra, a queue worker): the error
   * goes to STDERR. PHP_SAPI, not $_SERVER['argc'], which a web server sets
   * from the query string when register_argc_argv is on.
   */
  protected function runsInConsole(): bool
  {
    return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
  }

  /** The standard reason phrase of an HTTP status ("Too Many Requests"). */
  public static function reasonPhrase(int $code): string
  {
    $phrase = $code >= 100 && $code < 600 ? (new \Nyholm\Psr7\Response($code))->getReasonPhrase() : '';
    return $phrase !== '' ? $phrase : ($code >= 500 ? 'Internal Server Error' : 'Error');
  }

  /**
   * Guess the HTTP status code from the error message.
   * TaphraException does not populate the standard Exception code, so we
   * look at the user-facing message string instead.
   */
  protected function resolveHttpCode(array $errorArr): int
  {
    $errstr = (string) ($errorArr['errstr'] ?? '');
    // An uncaught HttpException (NotFoundException, ForbiddenException ...)
    // carries its status as the code; PHP error numbers are not HTTP codes.
    $code = (int) ($errorArr['errno'] ?? 0);
    if ($code >= 400 && $code < 600 && str_starts_with($errstr, 'Exception: ')) {
      return $code;
    }
    $msg = strtolower($errstr);
    if (str_contains($msg, 'not found') || str_contains($msg, 'cannot be found')
        || str_contains($msg, 'missing controller class')) {
      return 404;
    }
    if (str_contains($msg, 'forbidden') || str_contains($msg, 'access denied')) {
      return 403;
    }
    return 500;
  }

  /**
   * The layout for error pages: the app's plain.lyt.php when it has one,
   * else its default layout, else none.
   */
  protected function errorLayout(): string|false
  {
    if (!defined('APP_LYT_PATH')) {
      return false;
    }
    foreach (['plain', (string) $this->layout] as $layout) {
      if ($layout !== '' && is_file(APP_LYT_PATH . SEP . $layout . '.lyt.php')) {
        return $layout;
      }
    }
    return false;
  }

  /**
   * Minimal HTML error page for when the app has no error template. Server
   * errors (5xx) show a generic message and never any error details.
   */
  private function inlineFallback(int $httpCode): string
  {
    if ($httpCode === 404) {
      return '<h1>404 &mdash; Page Not Found</h1><p><a href="/">Back to home</a></p>';
    }
    if ($httpCode < 500) {
      return '<h1>' . $httpCode . ' &mdash; ' . htmlspecialchars(self::reasonPhrase($httpCode), ENT_QUOTES, 'UTF-8') . '</h1><p><a href="/">Back to home</a></p>';
    }
    return '<h1>500 &mdash; Internal Server Error</h1><p>Something went wrong. Please try again later.</p>';
  }

}
