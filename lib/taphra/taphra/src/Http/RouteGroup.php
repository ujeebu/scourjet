<?php
namespace Taphra\Http;

use Psr\Http\Server\MiddlewareInterface;

/**
 * Represents a named group of routes sharing a URI prefix and middleware stack.
 *
 * Route groups are registered on the Router via Router::addRouteGroup().
 * The group's middleware runs before the action of each of its routes, on
 * both entries: ActionDispatcherMiddleware in the PSR-15 pipeline and the
 * FrontController. A middleware that answers itself (a 401, a 429) stops the
 * request before the action runs. Give class names: each is created with no
 * constructor arguments for every request it handles.
 *
 * Example:
 *   $group = new RouteGroup('/api/v1', [AuthMiddleware::class]);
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

    /** @var class-string<MiddlewareInterface>[] */
    private $middleware;

    /** @var array<string, string>  ['METHOD /path' => 'controller/action'] */
    private $routes = [];

    /**
     * @param string               $prefix     URI prefix shared by all routes in this group
     * @param class-string<MiddlewareInterface>[] $middleware  Middleware class names run before each route's action
     */
    public function __construct(string $prefix, array $middleware = [])
    {
        $this->prefix     = rtrim($prefix, '/');
        $this->middleware = $middleware;
    }

    /** The group's URI prefix, without a trailing slash. */
    public function prefix(): string       { return $this->prefix; }
    /** @return class-string<MiddlewareInterface>[] The middleware class names given to the constructor. */
    public function middleware(): array    { return $this->middleware; }
    /** @return array<string, string> ['METHOD /path' => 'controller/action'], paths without the prefix. */
    public function routes(): array        { return $this->routes; }

    /** Add a GET route; $path is relative to the prefix. */
    public function get(string $path, string $target): self    { return $this->add('GET',    $path, $target); }
    /** Add a POST route; $path is relative to the prefix. */
    public function post(string $path, string $target): self   { return $this->add('POST',   $path, $target); }
    /** Add a PUT route; $path is relative to the prefix. */
    public function put(string $path, string $target): self    { return $this->add('PUT',    $path, $target); }
    /** Add a PATCH route; $path is relative to the prefix. */
    public function patch(string $path, string $target): self  { return $this->add('PATCH',  $path, $target); }
    /** Add a DELETE route; $path is relative to the prefix. */
    public function delete(string $path, string $target): self { return $this->add('DELETE', $path, $target); }
    /** Add a route that matches every HTTP method; $path is relative to the prefix. */
    public function any(string $path, string $target): self    { return $this->add('ALL',    $path, $target); }

    /** Record a route; a second route with the same method and path replaces the first. */
    private function add(string $method, string $path, string $target): self
    {
        $this->routes[strtoupper($method) . ' ' . $path] = $target;
        return $this;
    }
}
