<?php

declare(strict_types=1);

namespace LjHoliday\Framework;

use Closure;
use LjHoliday\Framework\Container\Container;
use LjHoliday\Framework\Contracts\Middleware;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;
use LjHoliday\Framework\Routing\Router;
use LjHoliday\Framework\View\View;
use Throwable;

final class Application
{
    private readonly Container $container;
    private readonly Router $router;

    /** @var list<Middleware> */
    private array $middleware = [];

    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config)
    {
        $this->container = new Container();
        $this->router = new Router($this->container);
        $this->container->singleton(self::class, $this);
        $this->container->singleton(Container::class, $this->container);
        $this->container->singleton(Router::class, $this->router);
        $this->container->singleton(View::class, new View($config['paths']['templates']));
    }

    public function router(): Router
    {
        return $this->router;
    }

    public function container(): Container
    {
        return $this->container;
    }

    public function middleware(Middleware $middleware): void
    {
        $this->middleware[] = $middleware;
    }

    public function handle(Request $request): Response
    {
        $next = fn (Request $incoming): Response => $this->router->dispatch($incoming);
        foreach (array_reverse($this->middleware) as $middleware) {
            $following = $next;
            $next = fn (Request $incoming): Response => $middleware->process($incoming, $following);
        }

        try {
            return $next($request);
        } catch (Throwable $error) {
            if ($this->config['app']['debug']) {
                return Response::html('<h1>Application error</h1><pre>' . htmlspecialchars((string) $error) . '</pre>', 500);
            }

            return Response::html('<h1>Application error</h1>', 500);
        }
    }

    public function run(Request $request): void
    {
        $this->handle($request)->send();
    }

    public function config(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->config;
        }
        $value = $this->config;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }
}
