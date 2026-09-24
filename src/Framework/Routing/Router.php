<?php

declare(strict_types=1);

namespace LjHoliday\Framework\Routing;

use LjHoliday\Framework\Container\Container;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;

final class Router
{
    /** @var list<Route> */
    private array $routes = [];

    public function __construct(private readonly Container $container)
    {
    }

    /** @param callable|array{class-string, string} $handler */
    public function get(string $path, callable|array $handler, ?string $name = null): self
    {
        $this->routes[] = new Route('GET', $path, $handler, $name);

        return $this;
    }

    /** @param callable|array{class-string, string} $handler */
    public function post(string $path, callable|array $handler, ?string $name = null): self
    {
        $this->routes[] = new Route('POST', $path, $handler, $name);

        return $this;
    }

    public function dispatch(Request $request): Response
    {
        foreach ($this->routes as $route) {
            $parameters = $route->match($request->method(), $request->uri());
            if ($parameters === null) {
                continue;
            }

            $handler = $route->handler;
            if (is_array($handler) && is_string($handler[0])) {
                $handler = [$this->container->get($handler[0]), $handler[1]];
            }
            $response = $handler($request, ...array_values($parameters));

            return $response instanceof Response ? $response : Response::html((string) $response);
        }

        return Response::html('<h1>Not found</h1>', 404);
    }

    /** @return list<Route> */
    public function routes(): array
    {
        return $this->routes;
    }
}
