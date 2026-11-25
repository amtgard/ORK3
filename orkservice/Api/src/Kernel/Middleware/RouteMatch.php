<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Kernel\Router;

/** Plan 3.10 layer 7: 404/405, sets $request->route and the typed $request->params. */
final class RouteMatch implements Middleware
{
    private Router $router;

    public function __construct(Router|array $routes)
    {
        $this->router = $routes instanceof Router ? $routes : new Router($routes);
    }

    public function handle(Request $request, callable $next): Response
    {
        [$op, $params] = $this->router->match($request->method, $request->path);
        $request->route = $op;
        $request->params = $params;
        return $next($request);
    }
}
