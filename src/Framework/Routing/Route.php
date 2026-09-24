<?php

declare(strict_types=1);

namespace LjHoliday\Framework\Routing;

final class Route
{
    /** @param callable|array{class-string, string} $handler */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly mixed $handler,
        public readonly ?string $name = null,
    ) {
    }

    /** @return array<string, string>|null */
    public function match(string $method, string $uri): ?array
    {
        if ($this->method !== strtoupper($method)) {
            return null;
        }

        $names = [];
        $pattern = preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', static function (array $match) use (&$names): string {
            $names[] = $match[1];

            return '([^/]+)';
        }, $this->path);

        if (!preg_match('#^' . $pattern . '/?$#', $uri, $matches)) {
            return null;
        }

        array_shift($matches);

        return array_combine($names, array_map('urldecode', $matches)) ?: [];
    }
}
