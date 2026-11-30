<?php
namespace Taphra\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\FrontController;
use Taphra\TaphraException;

/**
 * Terminal PSR-15 middleware that executes a resolved controller action.
 *
 * Must always be the last entry in any pipeline — it never calls
 * $handler->handle() and returns a complete response.
 *
 * Used internally by ActionDispatcherMiddleware to allow per-route middleware
 * to run before the FrontController dispatch without duplicating dispatch logic.
 */
class ControllerDispatchMiddleware implements MiddlewareInterface
{
    /** @var FrontController */
    private $fc;
    /** @var string */
    private $controller;
    /** @var string */
    private $action;
    /** @var array */
    private $actionArgs;
    /** @var Psr17Factory */
    private $factory;

    /**
     * Bind the resolved route: the controller and action to run and the
     * arguments captured from the URL.
     *
     * @param array<int|string, mixed> $actionArgs
     */
    public function __construct(
        FrontController $fc,
        string          $controller,
        string          $action,
        array           $actionArgs,
        Psr17Factory    $factory
    ) {
        $this->fc         = $fc;
        $this->controller = $controller;
        $this->action     = $action;
        $this->actionArgs = $actionArgs;
        $this->factory    = $factory;
    }

    /**
     * Log an unexpected error and build a 500 body: JSON when the client asked
     * for JSON, plain text otherwise; the message only in development.
     *
     * @return array{0: int, 1: string}
     */
    private function serverError(ServerRequestInterface $request, \Throwable $e): array
    {
        try {
            \Taphra\TaphraObject::getInstance()->log((string) $e, \Taphra\Logger::TYPE_ERROR);
        } catch (\Throwable) {
            // No logger outside a booted app: the 500 response still goes out.
        }
        $detail = \Taphra\Framework::mode('') === \Taphra\Framework::DEVELOPMENT ? $e->getMessage() : 'Internal Server Error';
        if (\Taphra\Request::isJsonContentType($request->getHeaderLine('Accept')) || str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return [500, (string) json_encode(['error' => true, 'message' => $detail, 'code' => 500])];
        }
        return [500, $detail];
    }

    /**
     * Execute the controller action and return a PSR-7 response.
     * The $handler parameter is intentionally unused — this is the terminal.
     */
    public function process(
        ServerRequestInterface  $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $statusCode = 200;
        $body       = '';

        ob_start();
        try {
            if ($this->controller === '' && $this->action === '') {
                throw new \Taphra\Exceptions\NotFoundException('Page Cannot be Found');
            }
            $this->fc->execute($this->controller, $this->action, $this->actionArgs);
            $body = ob_get_clean();
            // Pick up the status code set by RestController::json() / created() / etc.
            $phpStatusCode = http_response_code();
            if (is_int($phpStatusCode) && $phpStatusCode !== 200) {
                $statusCode = $phpStatusCode;
            }
        } catch (\Taphra\Exceptions\HttpException $e) {
            $body       = ob_get_clean();
            $statusCode = $e->getCode();
        } catch (TaphraException $e) {
            // Legacy: controller/action not found throws TaphraException
            $body       = ob_get_clean();
            $statusCode = 404;
            if (\Taphra\ErrorHandling::httpStatusFor($e) !== 404) {
                // Any other framework error is a server error: logged, 500.
                [$statusCode, $body] = $this->serverError($request, $e);
            }
        } catch (\Throwable $e) {
            ob_end_clean();
            if (\Taphra\ErrorHandling::httpStatusFor($e) === 404) {
                // Taphra\Db\RecordNotFoundException (findOrFail() and friends)
                $statusCode = 404;
                $body       = '';
            } else {
                [$statusCode, $body] = $this->serverError($request, $e);
            }
        }

        $stream = $this->factory->createStream($body);

        // Propagate response headers set by the controller (e.g. Location, Content-Type).
        // Use RestController::flushPendingHeaders() — it works in both web and CLI SAPI.
        // Also drain headers_list() for headers emitted outside RestController (legacy code).
        $psrResponse = $this->factory->createResponse($statusCode)->withBody($stream);

        $pending = class_exists(\Taphra\RestController::class, false)
            ? \Taphra\RestController::flushPendingHeaders()
            : [];
        foreach ($pending as $name => $value) {
            $psrResponse = $psrResponse->withHeader($name, $value);
        }

        // Also capture headers set via the native header() call (web SAPI only;
        // returns empty array in CLI/tests, which is fine since we have pending above).
        foreach (headers_list() as $raw) {
            $colonPos = strpos($raw, ':');
            if ($colonPos !== false) {
                $name  = trim(substr($raw, 0, $colonPos));
                $value = trim(substr($raw, $colonPos + 1));
                if (!$psrResponse->hasHeader($name)) {
                    $psrResponse = $psrResponse->withHeader($name, $value);
                }
            }
        }
        header_remove();
        return $psrResponse;
    }
}
