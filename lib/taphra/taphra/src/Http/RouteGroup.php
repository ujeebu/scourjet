<?php
namespace Taphra\Http;

use Psr\Http\Server\MiddlewareInterface;

/**
 * Represents a named group of routes sharing a URI prefix and middleware stack.
 *
 * Route groups are registered on the Router via Router::addRouteGroup().
 * The middleware list is informational for documentation/tooling; actual
 * middleware execution is handled by MiddlewarePipeline at the application
 * bootstrap level.
 *
 * Example:
 *   $group = new RouteGroup('/api/v1', [new AuthMiddleware(), new RateLimitMiddleware(...)]);
 *   $group->get('/users',       'users/index');
 *   $group->post('/users',      'users/create');
 *   $group->get('/users/(\\d+)', 'users/show/%1');
 *   $group->put('/users/(\\d+)', 'users/update/%1');
 *   $group->delete('/users/(\\d+)', 'users/delete/%1');
 *   Router::getInstance()->addRouteGroup($group->prefix(), $group->routes(), $group->middleware());
 */
class RouteGroup
{
    /** @var string */
    private $prefix;

    /** @var MiddlewareInterface[] */
    private $middleware;

    /** @var array<string, string>  ['METHOD /path' => 'controller/action'] */
    private $routes = [];

    /**
     * @param string               $prefix     URI prefix shared by all routes in this group
     * @param MiddlewareInterface[] $middleware  Middleware applied to routes in this group
     */
    public function __construct(string $prefix, array $middleware = [])
    {
        $this->prefix     = rtrim($prefix, '/');
        $this->middleware = $middleware;
    }

    public function prefix(): string       { return $this->prefix; }
    public function middleware(): array    { return $this->middleware; }
    public function routes(): array        { return $this->routes; }

    public function get(string $path, string $target): self    { return $this->add('GET',    $path, $target); }
    public function post(string $path, string $target): self   { return $this->add('POST',   $path, $target); }
    public function put(string $path, string $target): self    { return $this->add('PUT',    $path, $target); }
    public function patch(string $path, string $target): self  { return $this->add('PATCH',  $path, $target); }
    public function delete(string $path, string $target): self { return $this->add('DELETE', $path, $target); }
    public function any(string $path, string $target): self    { return $this->add('ALL',    $path, $target); }

    private function add(string $method, string $path, string $target): self
    {
        $this->routes[strtoupper($method) . ' ' . $path] = $target;
        return $this;
    }
}
