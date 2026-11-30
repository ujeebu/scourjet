<?php

namespace App\Test\Production;

use App\Test\Http\ScourjetHttpTestCase;
use Nyholm\Psr7\ServerRequest;

/**
 * The app's dispatcher (Production\AppActionDispatcher) as Taphra 1.0 dispatches: on the request URI's path, a declared
 * path asked with another method answers 405 with Allow. The gates in front of it read the router's __Uu__, so a request
 * whose __Uu__ names another path than its URI (one the client added, a dot segment the URI resolves) is not found: it
 * never runs an action other than the one the gates checked.
 */
final class AppActionDispatcherTest extends ScourjetHttpTestCase
{
    /** A request for $uri whose router parameter is $uu, through the app's pipeline. */
    private function routed(string $method, string $uri, string $uu): \Psr\Http\Message\ResponseInterface
    {
        return $this->buildPipeline()->handle((new ServerRequest($method, $uri, [], null, '1.1', ['REQUEST_METHOD' => $method]))
            ->withQueryParams(['__Uu__' => $uu]));
    }

    public function test_the_path_the_gates_read_is_the_one_dispatched(): void
    {
        $this->assertSame(200, $this->routed('GET', '/health', 'health')->getStatusCode());
        $this->assertSame(404, $this->routed('GET', '/health', 'settings')->getStatusCode(), 'a __Uu__ of another path');
        $this->assertSame(404, $this->routed('GET', '/searches/x/..', 'searches/x/..')->getStatusCode(), 'a dot segment');
        $this->assertSame(200, $this->routed('GET', '/health/', 'health/')->getStatusCode(), 'a trailing slash is the same path');
    }

    public function test_a_declared_path_asked_with_another_method_is_405_with_allow(): void
    {
        $r = $this->routed('POST', '/policy', 'policy');
        $this->assertSame(405, $r->getStatusCode());
        $this->assertStringContainsString('GET', $r->getHeaderLine('Allow'));
    }
}
