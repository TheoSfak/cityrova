<?php

declare(strict_types=1);

namespace Cityrova\Core\Http;

/**
 * Small regex router. Patterns use {name} or {name:regex}.
 * Handlers are [ControllerClass, 'method'] or callables; middleware are Middleware instances.
 */
final class Router
{
    /** @var list<array{method:string,regex:string,handler:mixed,middleware:list<Middleware>}> */
    private array $routes = [];

    /** @var list<array{prefix:string,middleware:list<Middleware>}> */
    private array $groups = [];

    public function get(string $path, mixed $handler, array $middleware = []): void
    {
        $this->add('GET', $path, $handler, $middleware);
    }

    public function post(string $path, mixed $handler, array $middleware = []): void
    {
        $this->add('POST', $path, $handler, $middleware);
    }

    public function patch(string $path, mixed $handler, array $middleware = []): void
    {
        $this->add('PATCH', $path, $handler, $middleware);
    }

    public function put(string $path, mixed $handler, array $middleware = []): void
    {
        $this->add('PUT', $path, $handler, $middleware);
    }

    public function delete(string $path, mixed $handler, array $middleware = []): void
    {
        $this->add('DELETE', $path, $handler, $middleware);
    }

    public function group(string $prefix, array $middleware, callable $define): void
    {
        $this->groups[] = ['prefix' => $prefix, 'middleware' => $middleware];
        $define($this);
        array_pop($this->groups);
    }

    public function add(string $method, string $path, mixed $handler, array $middleware = []): void
    {
        $prefix = '';
        $stack = [];
        foreach ($this->groups as $group) {
            $prefix .= $group['prefix'];
            $stack = array_merge($stack, $group['middleware']);
        }
        $full = '/' . trim($prefix . $path, '/');
        $this->routes[] = [
            'method' => $method,
            'path' => $full,
            'regex' => $this->compile($full),
            'handler' => $handler,
            'middleware' => array_merge($stack, $middleware),
        ];
    }

    /**
     * Every registered route as [method, path template, middleware class names], for the access
     * audit test (it fails when an endpoint taking an id has no cross-user check).
     * @return list<array{method:string, path:string, middleware:list<string>, permissions:list<string>}>
     */
    public function routes(): array
    {
        return array_map(static fn (array $r): array => [
            'method' => $r['method'],
            'path' => $r['path'],
            'middleware' => array_map(static fn ($m): string => is_object($m) ? get_class($m) : (string) $m, $r['middleware']),
            // All permissions the stacked AdminAuth middleware require (group-wide first, then the route's own).
            'permissions' => array_values(array_filter(array_map(
                static fn ($m): ?string => is_object($m) && method_exists($m, 'permission') ? $m->permission() : null,
                $r['middleware']
            ))),
        ], $this->routes);
    }

    private function compile(string $path): string
    {
        $parts = preg_split('/(\{\w+(?::(?:[^{}]|\{[^{}]*\})+)?\})/', $path, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $regex = '';
        foreach ($parts as $part) {
            if (preg_match('/^\{(\w+)(?::((?:[^{}]|\{[^{}]*\})+))?\}$/', $part, $m)) {
                $regex .= '(?P<' . $m[1] . '>' . ($m[2] ?? '[^/]+') . ')';
            } else {
                $regex .= preg_quote($part, '#');
            }
        }
        return '#^' . $regex . '$#u';
    }

    public function dispatch(Request $request): Response
    {
        $method = $request->method === 'HEAD' ? 'GET' : $request->method;
        $allowed = [];
        $firstMatch = null;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $request->path, $m)) {
                continue;
            }
            if ($route['method'] !== $method) {
                $allowed[] = $route['method'];
                $firstMatch ??= $route;
                continue;
            }
            $request->attributes['params'] = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            return $this->runPipeline($route['middleware'], $route['handler'], $request);
        }
        if ($method === 'OPTIONS' && $firstMatch !== null) {
            // CORS preflight: run the route's middleware (Cors answers it) with an empty 204 handler.
            $allow = implode(', ', array_unique($allowed));
            return $this->runPipeline(
                array_values(array_filter($firstMatch['middleware'], static fn ($mw) => $mw instanceof \Cityrova\Core\Middleware\Cors)),
                static fn (): Response => new Response('', 204, ['Allow' => $allow]),
                $request
            );
        }
        if ($allowed) {
            throw new HttpException(405, 'METHOD_NOT_ALLOWED', __('errors.method_not_allowed'), [], [
                'Allow' => implode(', ', array_unique($allowed)),
            ]);
        }
        throw HttpException::notFound();
    }

    /** @param list<Middleware> $middleware */
    private function runPipeline(array $middleware, mixed $handler, Request $request): Response
    {
        $core = function (Request $req) use ($handler): Response {
            if (is_array($handler) && is_string($handler[0])) {
                $controller = new $handler[0]();
                return $controller->{$handler[1]}($req);
            }
            return $handler($req);
        };
        $pipeline = array_reduce(
            array_reverse($middleware),
            static fn (callable $next, Middleware $mw): callable => static fn (Request $req): Response => $mw->handle($req, $next),
            $core
        );
        return $pipeline($request);
    }
}
