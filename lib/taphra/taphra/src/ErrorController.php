<?php
namespace Taphra;

/*

Taphra (http://www.taphra.com)

*/

class ErrorController extends Controller {

  /**
   * Handle a framework error.
   *
   * Behaviour varies by context:
   *
   *  CLI  — writes a formatted error + stack trace to STDERR.
   *  JSON — returns a JSON error body (triggered by Accept: application/json
   *          or X-Requested-With: XMLHttpRequest).
   *  Web  — renders error404.tpl.php or error500.tpl.php from the app views
   *          directory. Falls back to an inline HTML response if the template
   *          does not exist.
   *
   * @param array $errorArr  Keys: errno, errstr, context, trace
   */
  public function onError(array $errorArr): void {
    $this->errorArray = $errorArr;
    $httpCode = $this->resolveHttpCode($errorArr);

    // ── CLI ──────────────────────────────────────────────────────────────────
    if (!empty($_SERVER['argc'])) {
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
      echo json_encode([
        'error'   => true,
        'message' => $errorArr['errstr'] ?? 'Internal Server Error',
        'code'    => $httpCode,
      ]);
      return;
    }

    // ── Web — render error template ──────────────────────────────────────────
    if (!headers_sent()) {
      http_response_code($httpCode);
    }

    $template = $httpCode === 404 ? 'error404' : 'error500';
    $file     = WA_VIEWS_PATH . SEP . $template . '.tpl.php';

    if (file_exists($file)) {
      $this->fileDirectRender($file, 'plain');
      return;
    }

    // Fallback — no template file; emit minimal inline HTML
    echo $this->inlineFallback($httpCode);
  }

  /**
   * Guess the HTTP status code from the error message.
   * TaphraException does not populate the standard Exception code, so we
   * look at the user-facing message string instead.
   */
  protected function resolveHttpCode(array $errorArr): int
  {
    $msg = strtolower($errorArr['errstr'] ?? '');
    if (str_contains($msg, 'not found') || str_contains($msg, 'cannot be found')) {
      return 404;
    }
    if (str_contains($msg, 'forbidden') || str_contains($msg, 'access denied')) {
      return 403;
    }
    return 500;
  }

  private function inlineFallback(int $httpCode): string
  {
    if ($httpCode === 404) {
      return '<h1>404 &mdash; Page Not Found</h1><p><a href="/">Back to home</a></p>';
    }
    return '<h1>500 &mdash; Internal Server Error</h1><p>Something went wrong. Please try again later.</p>';
  }

}
