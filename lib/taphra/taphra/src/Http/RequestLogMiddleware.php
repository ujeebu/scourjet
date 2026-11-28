<?php
namespace Taphra\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 middleware that writes one JSON line per request to a log file.
 *
 * Powers `php taphra debug:request` and `debug:request --watch`.
 *
 * Enable in app.yml:
 *   logging:
 *     log_requests: true
 *
 * Or wire explicitly in the pipeline:
 *   $pipeline->pipe(new \Taphra\Http\RequestLogMiddleware());
 *
 * Each entry:
 *   { time, method, uri, status, duration_ms, headers, body, queries[] }
 *
 * Includes SQL queries captured by QueryLog (active automatically in dev mode).
 * The body is truncated at 2 KB to keep the log from bloating on large uploads.
 */
class RequestLogMiddleware implements MiddlewareInterface
{
    private string $logFile;

    public function __construct(?string $logFile = null)
    {
        $this->logFile = $logFile ?? self::defaultLogFile();
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $start    = microtime(true);
        $response = $handler->handle($request);
        $duration = round((microtime(true) - $start) * 1000, 2);

        $this->write($request, $response->getStatusCode(), $duration);

        return $response;
    }

    // ── Static convenience ────────────────────────────────────────────────────

    /**
     * Write an entry outside the middleware pipeline (e.g. from legacy FrontController).
     */
    public static function writeEntry(
        string $method,
        string $uri,
        int    $status,
        float  $durationMs,
        array  $headers = [],
        string $body    = ''
    ): void {
        $logFile = self::defaultLogFile();
        $dir     = dirname($logFile);
        if (!is_dir($dir)) {
            return;
        }

        $entry = self::buildEntry($method, $uri, $status, $durationMs, $headers, $body);
        file_put_contents($logFile, json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
    }

    // ── Internals ─────────────────────────────────────────────────────────────

    private function write(ServerRequestInterface $request, int $status, float $durationMs): void
    {
        $dir = dirname($this->logFile);
        if (!is_dir($dir)) {
            return;
        }

        $headers = array_map(fn($v) => implode(', ', $v), $request->getHeaders());
        $body    = (string) $request->getBody();
        $entry   = self::buildEntry(
            $request->getMethod(),
            $request->getUri()->getPath(),
            $status,
            $durationMs,
            $headers,
            $body
        );

        file_put_contents($this->logFile, json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
    }

    private static function buildEntry(
        string $method,
        string $uri,
        int    $status,
        float  $durationMs,
        array  $headers,
        string $body
    ): array {
        $queries = [];
        if (class_exists(\Taphra\QueryLog::class)) {
            foreach (\Taphra\QueryLog::all() as $q) {
                $queries[] = sprintf('%s  (%s ms)', $q['sql'], $q['duration_ms']);
            }
        }

        return [
            'time'        => date('Y-m-d H:i:s'),
            'method'      => $method,
            'uri'         => $uri,
            'status'      => $status,
            'duration_ms' => $durationMs,
            'headers'     => $headers,
            'body'        => strlen($body) > 2048 ? substr($body, 0, 2048) . '…[truncated]' : $body,
            'queries'     => $queries,
        ];
    }

    private static function defaultLogFile(): string
    {
        if (defined('APP_TMP_PATH')) {
            return APP_TMP_PATH . DIRECTORY_SEPARATOR . 'Log' . DIRECTORY_SEPARATOR . 'requests.log';
        }
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wa_requests.log';
    }
}
