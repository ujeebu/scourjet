<?php

namespace Taphra\Testing;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\MiddlewareInterface;
use Taphra\FrontController;
use Taphra\Http\ActionDispatcherMiddleware;
use Taphra\Http\MiddlewarePipeline;

/**
 * Base test class for in-process HTTP integration tests.
 *
 * Builds a real PSR-15 MiddlewarePipeline, dispatches a synthesised request
 * through ActionDispatcherMiddleware, and returns a TestResponse with
 * chainable PHPUnit assertions.
 *
 * No HTTP server, curl, or socket required — the request is dispatched
 * entirely in-process against the same application code that runs in production.
 *
 * Usage:
 *
 *   class MyTest extends HttpTestCase {
 *       public function testIndexReturnsOk(): void {
 *           $this->get('/')->assertOk()->assertSee('Welcome');
 *       }
 *
 *       public function testCreateUser(): void {
 *           $this->postJson('/api/users', ['name' => 'Alice', 'email' => 'a@example.com'])
 *                ->assertCreated()
 *                ->assertJsonPath('name', 'Alice');
 *       }
 *   }
 *
 * Override buildPipeline() to add your own middleware (auth, CORS, etc.):
 *
 *   protected function buildPipeline(): MiddlewarePipeline {
 *       return (new MiddlewarePipeline())
 *           ->pipe(new MyAuthMiddleware())
 *           ->pipe(new ActionDispatcherMiddleware());
 *   }
 *
 * @group integration
 */
abstract class HttpTestCase extends TestCase
{
    /** Additional middleware prepended before ActionDispatcherMiddleware. */
    private array $extraMiddleware = [];

    /**
     * Stop FrontController from dispatching on its own, so each test sends its own
     * requests, and start with no extra middleware.
     */
    protected function setUp(): void
    {
        parent::setUp();
        FrontController::$skipAutoDispatch = true;
        $this->extraMiddleware = [];
    }

    /**
     * Turn automatic dispatch back on and drop the middleware this test added.
     */
    protected function tearDown(): void
    {
        FrontController::$skipAutoDispatch = false;
        $this->extraMiddleware = [];
        parent::tearDown();
    }

    // ── Pipeline builder ──────────────────────────────────────────────────────

    /**
     * Build the middleware pipeline used for every request dispatched by this test.
     *
     * Override to add application-specific middleware (auth gates, CORS, etc.)
     * before the ActionDispatcherMiddleware terminator.
     *
     * The returned pipeline MUST end with ActionDispatcherMiddleware (or a
     * functionally equivalent terminator) so that controller actions are invoked.
     */
    protected function buildPipeline(): MiddlewarePipeline
    {
        $pipeline = new MiddlewarePipeline();

        foreach ($this->extraMiddleware as $mw) {
            $pipeline->pipe($mw);
        }

        $pipeline->pipe(new ActionDispatcherMiddleware());

        return $pipeline;
    }

    /**
     * Temporarily add middleware to the pipeline for the current test.
     * Must be called before the first dispatch call to take effect.
     *
     * @return $this
     */
    protected function withMiddleware(MiddlewareInterface ...$middleware): static
    {
        foreach ($middleware as $mw) {
            $this->extraMiddleware[] = $mw;
        }
        return $this;
    }

    // ── Convenience request methods ───────────────────────────────────────────

    public function get(string $path, array $headers = []): TestResponse
    {
        return $this->dispatch('GET', $path, [], $headers);
    }

    /**
     * Dispatch a POST request with $body as form fields (parsed body and $_POST).
     */
    public function post(string $path, array $body = [], array $headers = []): TestResponse
    {
        return $this->dispatch('POST', $path, $body, $headers);
    }

    /**
     * Dispatch a PUT request with $body as form fields (parsed body and $_POST).
     */
    public function put(string $path, array $body = [], array $headers = []): TestResponse
    {
        return $this->dispatch('PUT', $path, $body, $headers);
    }

    /**
     * Dispatch a PATCH request with $body as form fields (parsed body and $_POST).
     */
    public function patch(string $path, array $body = [], array $headers = []): TestResponse
    {
        return $this->dispatch('PATCH', $path, $body, $headers);
    }

    /**
     * Dispatch a DELETE request, with optional form fields in $body.
     */
    public function delete(string $path, array $body = [], array $headers = []): TestResponse
    {
        return $this->dispatch('DELETE', $path, $body, $headers);
    }

    /**
     * Dispatch a POST request with a JSON body and an Accept: application/json header.
     */
    public function postJson(string $path, array $data = [], array $headers = []): TestResponse
    {
        $headers['Content-Type'] = 'application/json';
        $headers['Accept']       = 'application/json';
        return $this->dispatch('POST', $path, $data, $headers, true);
    }

    /**
     * Dispatch a PUT request with a JSON body and an Accept: application/json header.
     */
    public function putJson(string $path, array $data = [], array $headers = []): TestResponse
    {
        $headers['Content-Type'] = 'application/json';
        $headers['Accept']       = 'application/json';
        return $this->dispatch('PUT', $path, $data, $headers, true);
    }

    /**
     * Dispatch a PATCH request with a JSON body and an Accept: application/json header.
     */
    public function patchJson(string $path, array $data = [], array $headers = []): TestResponse
    {
        $headers['Content-Type'] = 'application/json';
        $headers['Accept']       = 'application/json';
        return $this->dispatch('PATCH', $path, $data, $headers, true);
    }

    // ── Core dispatcher ───────────────────────────────────────────────────────

    /**
     * Build a PSR-7 ServerRequest, set superglobals so Taphra\Request works,
     * run the pipeline, and return a TestResponse.
     *
     * @param string $method    HTTP method (GET, POST, PUT, …)
     * @param string $path      Request URI path, e.g. '/users/1'
     * @param array  $body      Request body (form fields or JSON data if $asJson = true)
     * @param array  $headers   Additional request headers
     * @param bool   $asJson    When true, $body is JSON-encoded in the request body
     */
    protected function dispatch(
        string $method,
        string $path,
        array  $body    = [],
        array  $headers = [],
        bool   $asJson  = false
    ): TestResponse {
        // ── Save superglobal state ────────────────────────────────────────────
        $prevMethod  = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $prevPost    = $_POST;
        $prevGet     = $_GET;

        try {
            // ── Superglobals — Taphra\Request reads these directly ───────────
            $_SERVER['REQUEST_METHOD'] = strtoupper($method);

            if ($asJson) {
                $_POST = [];
            } else {
                $_POST = $body;
            }

            // Strip query string from path for superglobal $_GET
            $pathOnly = (string) parse_url($path, PHP_URL_PATH);
            $qs       = (string) parse_url($path, PHP_URL_QUERY);
            $_GET     = [];
            if ($qs !== '') {
                parse_str($qs, $_GET);
            }

            // ── PSR-7 request ─────────────────────────────────────────────────
            $factory = new Psr17Factory();

            // Taphra router reads the URL from the __Uu__ query param.
            // Strip the leading slash; the route table uses 'controller/action' format.
            $routeKey = ltrim($pathOnly, '/');

            // Merge __Uu__ with any query-string params from the path
            $queryParams             = $_GET;
            $queryParams['__Uu__']   = $routeKey;

            $uri = $factory->createUri($path);

            /** @var ServerRequest $request */
            $request = new ServerRequest(
                strtoupper($method),
                $uri,
                $headers,
                null,  // body stream — set below
                '1.1',
                $_SERVER
            );

            $request = $request->withQueryParams($queryParams);

            if ($asJson && !empty($body)) {
                $jsonBody = json_encode($body);
                $stream   = $factory->createStream($jsonBody);
                $request  = $request->withBody($stream);
            } elseif (!empty($body)) {
                $request = $request->withParsedBody($body);
            }

            // ── Dispatch ──────────────────────────────────────────────────────
            $response = $this->buildPipeline()->handle($request);

            return new TestResponse($response);
        } finally {
            // ── Restore superglobals ──────────────────────────────────────────
            $_SERVER['REQUEST_METHOD'] = $prevMethod;
            $_POST                     = $prevPost;
            $_GET                      = $prevGet;
        }
    }
}
