<?php
namespace Taphra;

/**
 * Base controller for JSON REST APIs.
 *
 * Extends Controller with response helpers that emit JSON bodies with
 * appropriate status codes and Content-Type headers. Each helper
 * disables autoRender, sets headers, and returns the JSON string so
 * the FrontController echoes it as the action return value.
 *
 * RFC 7807 (Problem Details) shape used by apiError():
 *   { "type": "...", "title": "...", "status": N, "detail": "..." }
 *
 * Usage (in an action method):
 *   return $this->json(['id' => 1, 'name' => 'Alice']);
 *   return $this->created(['id' => 42], '/users/42');
 *   return $this->noContent();
 *   return $this->apiError(422, 'Validation failed', ['errors' => [...]]);
 *
 * ApiResource helpers:
 *   return $this->resource(UserResource::class, $row);
 *   return $this->collection(UserResource::class, $rows);
 *   return $this->resource(UserResource::class, $row, 201);
 */
class RestController extends Controller
{
    /**
     * Pending response headers collected by this request's action.
     *
     * In web SAPI, `header()` calls are visible via `headers_list()`. In CLI
     * (tests), `headers_list()` is always empty. This static collector lets
     * ControllerDispatchMiddleware flush headers regardless of SAPI.
     *
     * @var array<string, string>  name → value
     */
    private static array $pendingHeaders = [];

    /**
     * Return and clear all pending headers collected during this request.
     * Called by ControllerDispatchMiddleware before building the PSR-7 response.
     *
     * @return array<string, string>
     */
    public static function flushPendingHeaders(): array
    {
        $headers = self::$pendingHeaders;
        self::$pendingHeaders = [];
        return $headers;
    }

    /**
     * The headers collected so far for this request, without clearing them
     * (the action cache stores them with the output).
     *
     * @return array<string, string>
     */
    public static function pendingHeaders(): array
    {
        return self::$pendingHeaders;
    }

    /**
     * Emit a response header the way an action does: in the collector for
     * the PSR-7 response and through the native header() for web SAPI. Used
     * to send a cached response's headers again.
     */
    public static function emitHeader(string $name, string $value): void
    {
        self::$pendingHeaders[$name] = $value;
        header($name . ': ' . $value);
    }

    /**
     * Emit a response header, buffering it in the static collector for PSR-7
     * propagation and also calling the native header() for web SAPI.
     */
    protected function header(string $name, string $value): void
    {
        self::emitHeader($name, $value);
    }
    /**
     * Emit a JSON response.
     *
     * @param mixed $data    Any JSON-serialisable value
     * @param int   $status  HTTP status code (default 200)
     * @return string        JSON body
     */
    public function json(mixed $data, int $status = 200): string
    {
        $this->autoRender = false;
        http_response_code($status);
        $this->header('Content-Type', 'application/json; charset=utf-8');
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Emit a 201 Created response, optionally with a Location header.
     *
     * @param mixed  $data      Resource representation
     * @param string $location  Value for the Location header (optional)
     * @return string
     */
    public function created(mixed $data = null, string $location = ''): string
    {
        if ($location !== '') {
            $this->header('Location', $location);
        }
        return $this->json($data ?? new \stdClass(), 201);
    }

    /**
     * Emit a 204 No Content response.
     *
     * @return string  Empty body
     */
    public function noContent(): string
    {
        $this->autoRender = false;
        http_response_code(204);
        $this->header('Content-Type', 'application/json; charset=utf-8');
        return '';
    }

    /**
     * Emit a single ApiResource as a JSON response.
     *
     * @param  string $resourceClass  Fully-qualified ApiResource subclass name
     * @param  array|object $row      A raw row or a DataStoreRow (read through its toArray())
     * @param  int    $status         HTTP status code (default 200)
     * @return string
     */
    public function resource(string $resourceClass, array|object $row, int $status = 200): string
    {
        /** @var ApiResource $resource */
        $resource = new $resourceClass($row);
        return $this->json($resource->toArray(), $status);
    }

    /**
     * Emit an iterable of rows transformed through an ApiResource as a JSON array.
     *
     * @param  string   $resourceClass  Fully-qualified ApiResource subclass name
     * @param  iterable $rows           Raw rows (array, DataStoreCollection, etc.)
     * @param  int      $status         HTTP status code (default 200)
     * @return string
     */
    public function collection(string $resourceClass, iterable $rows, int $status = 200): string
    {
        return $this->json($resourceClass::collection($rows), $status);
    }

    /**
     * Emit an RFC 7807 Problem Details error response.
     *
     * @param int    $status  HTTP status code (4xx / 5xx)
     * @param string $detail  Human-readable explanation
     * @param array  $extra   Additional fields merged into the body
     * @param string $type    URI identifying the problem type (default 'about:blank')
     * @param string $title   Short summary (default: standard HTTP phrase for $status)
     * @return string
     */
    public function apiError(
        int    $status,
        string $detail = '',
        array  $extra  = [],
        string $type   = '',
        string $title  = ''
    ): string {
        static $phrases = [
            400 => 'Bad Request',         401 => 'Unauthorized',
            403 => 'Forbidden',           404 => 'Not Found',
            405 => 'Method Not Allowed',  409 => 'Conflict',
            410 => 'Gone',                415 => 'Unsupported Media Type',
            422 => 'Unprocessable Entity',429 => 'Too Many Requests',
            500 => 'Internal Server Error',501 => 'Not Implemented',
            503 => 'Service Unavailable',
        ];

        $body = [
            'type'   => $type  !== '' ? $type  : 'about:blank',
            'title'  => $title !== '' ? $title : ($phrases[$status] ?? 'Error'),
            'status' => $status,
            'detail' => $detail,
        ];

        if (!empty($extra)) {
            $body = array_merge($body, $extra);
        }

        return $this->json($body, $status);
    }
}
