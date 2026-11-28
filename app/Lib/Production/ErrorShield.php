<?php
namespace App\Lib\Production;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Production (AppMode::isProduction): no error detail ever reaches a visitor. An exception that
 * leaves the pipeline, or any 500 answer (an action that threw, or one that put an exception's
 * message in its reply), is logged (ErrorLog) and replaced by one plain sentence: problem+json for
 * the API, a small page otherwise. Answers the app meant (404, 422, a 503 "couldn't reach Ujeebu")
 * pass unchanged. Dev: does nothing.
 */
final class ErrorShield implements MiddlewareInterface
{
    public const SENTENCE = 'Something went wrong on our side. Try again in a minute.';

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!AppMode::isProduction()) {
            return $handler->handle($request);
        }
        $where = strtoupper($request->getMethod()) . ' ' . self::path($request);
        try {
            $response = $handler->handle($request);
        } catch (\Throwable $e) {
            ErrorLog::exception($e, $where);
            return self::generic($request, 500);
        }
        if ($response->getStatusCode() !== 500) {
            return $response;
        }
        if (self::isApiProblem($request, $response)) {
            return $response;   // ApiGate's internal_error: logged with its request id already, and it says nothing of the cause
        }
        $body = trim(strip_tags((string) $response->getBody()));
        ErrorLog::line($where . ' answered 500' . ($body !== '' ? ' (reply withheld: ' . mb_substr($body, 0, 400) . ')' : ''));
        return self::generic($request, 500);
    }

    /** The plain reply that replaces an error. On the API's paths: the catalog's internal_error, with a request id. */
    public static function generic(ServerRequestInterface $request, int $status): ResponseInterface
    {
        $f = new Psr17Factory();
        $path = self::path($request);
        if (\App\Lib\Edition\Extensions::api()->handles($path)) {
            return \App\Lib\Edition\Extensions::api()->problem('internal_error');
        }
        if (str_contains($request->getHeaderLine('Accept'), 'application/json') || str_ends_with($path, '.json')) {
            return $f->createResponse($status)->withHeader('Content-Type', 'application/problem+json')->withHeader('Cache-Control', 'no-store')
                ->withBody($f->createStream((string) json_encode(['type' => 'about:blank', 'title' => self::SENTENCE, 'status' => $status])));
        }
        return $f->createResponse($status)->withHeader('Content-Type', 'text/html; charset=utf-8')->withHeader('Cache-Control', 'no-store')
            ->withBody($f->createStream(self::page()));
    }

    /** An API path's own internal_error problem (ApiGate's): the code, the fix and the request id, nothing of the cause. */
    private static function isApiProblem(ServerRequestInterface $request, ResponseInterface $response): bool
    {
        if (!\App\Lib\Edition\Extensions::api()->handles(self::path($request)) || !str_starts_with($response->getHeaderLine('Content-Type'), 'application/problem+json')) {
            return false;
        }
        $b = json_decode((string) $response->getBody(), true);
        return is_array($b) && ($b['code'] ?? null) === 'internal_error' && count(array_diff(array_keys($b), ['type', 'title', 'status', 'code', 'detail', 'fix', 'request_id'])) === 0
            && ($b['detail'] ?? null) === \App\Lib\Edition\Extensions::api()->errorTitle('internal_error');
    }

    public static function page(): string
    {
        return ErrorPages::page(500);
    }

    private static function path(ServerRequestInterface $r): string
    {
        $q = $r->getQueryParams();
        return '/' . trim(isset($q['__Uu__']) ? (string) $q['__Uu__'] : $r->getUri()->getPath(), '/');
    }
}
