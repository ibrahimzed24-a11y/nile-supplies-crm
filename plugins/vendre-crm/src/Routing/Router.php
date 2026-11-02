<?php

declare(strict_types=1);

namespace Vendre\Crm\Routing;

use Vendre\Crm\Infrastructure\Auth\Request;
use Vendre\Crm\Infrastructure\Auth\Response;

/**
 * Simple router. Routes map HTTP method + path to a controller action.
 *
 * Katteb: WordPress port can replace this with WordPress's rewrite rules
 * and admin menu pages; controller actions stay the same.
 */
class Router
{
    /** @var list<array{method: string, pattern: string, handler: callable, name: string}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler, string $name = ''): void
    {
        $this->routes[] = ['method' => 'GET', 'pattern' => $pattern, 'handler' => $handler, 'name' => $name];
    }

    public function post(string $pattern, callable $handler, string $name = ''): void
    {
        $this->routes[] = ['method' => 'POST', 'pattern' => $pattern, 'handler' => $handler, 'name' => $name];
    }

    public function any(string $pattern, callable $handler, string $name = ''): void
    {
        $this->routes[] = ['method' => '*', 'pattern' => $pattern, 'handler' => $handler, 'name' => $name];
    }

    public function dispatch(Request $request): ?Response
    {
        $path = $request->path;
        $method = $request->method;

        foreach ($this->routes as $route) {
            if ($route['method'] !== '*' && $route['method'] !== $method) {
                continue;
            }
            $params = $this->match($route['pattern'], $path);
            if ($params !== false) {
                return ($route['handler'])($request, $params);
            }
        }

        return null; // not handled -> 404
    }

    /**
     * Match a route pattern like /organizations/{id} against a path.
     * Returns captured params or false.
     */
    private function match(string $pattern, string $path): array|false
    {
        $patternParts = explode('/', trim($pattern, '/'));
        $pathParts = explode('/', trim($path, '/'));

        if (count($patternParts) !== count($pathParts)) {
            return false;
        }

        $params = [];
        foreach ($patternParts as $i => $part) {
            if (str_starts_with($part, '{') && str_ends_with($part, '}')) {
                $paramName = substr($part, 1, -1);
                $params[$paramName] = $pathParts[$i] ?? '';
            } elseif ($part !== $pathParts[$i]) {
                return false;
            }
        }

        return $params;
    }
}
