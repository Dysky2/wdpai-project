<?php

declare(strict_types=1);

namespace App\Http;

use App\Controller\ErrorController;
use App\Core\Container;
use App\Core\Translator;
use App\Exception\BadRequestException;
use App\Exception\HttpException;
use App\Exception\NotFoundException;
use App\Middleware\MiddlewareInterface;

/**
 * Matches HTTP method + path against registered routes.
 *
 * Supported path segments:
 *  - static:       /login, /incidents
 *  - path param:   /incidents/{id}  (must be a positive integer, otherwise 400)
 *  - regex group:  /lang/(pl|en)    (a segment wrapped in parentheses is used as a raw regex)
 *
 * Query parameters are not part of the pattern; read them with Request::getQuery().
 * HEAD is served by the matching GET route with the body removed.
 * Unknown paths give 404; HttpException thrown by a controller or middleware is rendered
 * as an HTML error page (or JSON error for /api/* paths).
 */
final class Router
{
    private array $routes = [];

    /** @var list<string|MiddlewareInterface> */
    private array $globalMiddlewares = [];

    public function __construct(
        private readonly ?Container $container = null,
    ) {
    }

    /** Registers a middleware that runs before the route-specific ones on every matched route. */
    public function use(string|MiddlewareInterface $middleware): self
    {
        $this->globalMiddlewares[] = $middleware;
        return $this;
    }

    public function get(string $path, string $controller, string $action, array $middlewares = []): self
    {
        $this->add('GET', $path, $controller, $action, $middlewares);
        return $this;
    }

    public function post(string $path, string $controller, string $action, array $middlewares = []): self
    {
        $this->add('POST', $path, $controller, $action, $middlewares);
        return $this;
    }

    private function add(
        string $method,
        string $path,
        string $controller,
        string $action,
        array $middlewares = [],
    ): void {
        $this->routes[] = [
            'method' => strtoupper($method),
            'path' => $path,
            'pattern' => $this->createPattern($path),
            'controller' => $controller,
            'action' => $action,
            'middlewares' => $middlewares,
        ];
    }

    private function createPattern(string $path): string
    {
        $parts = explode('/', $path);

        foreach ($parts as &$part) {
            if (str_starts_with($part, '{') && str_ends_with($part, '}')) {
                // Captured loosely here; dispatch() validates it as a positive integer (400 otherwise).
                $part = '(?P<' . trim($part, '{}') . '>[^/]+)';
                continue;
            }

            if (str_starts_with($part, '(') && str_ends_with($part, ')')) {
                continue; // raw regex group, used as-is
            }

            $part = preg_quote($part, '~');
        }
        unset($part);

        return '~^' . implode('/', $parts) . '$~';
    }

    public function dispatch(Request $request): Response
    {
        if ($request->getMethod() === 'HEAD') {
            // Same status and headers as the GET route, never a body (RFC 9110 9.3.2);
            // the action and middlewares see a plain GET, so CSRF and "isPost()" branches behave as for GET.
            return $this->dispatch($request->withMethod('GET'))->setContent('');
        }

        try {
            return $this->handle($request);
        } catch (HttpException $e) {
            return $this->errorResponse(
                $request,
                $e->getStatusCode(),
                $e->getErrorCode(),
                $e->getMessage(),
                $e->getTranslationPrefix(),
            );
        } catch (\Throwable $e) {
            error_log($e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            return $this->errorResponse($request, 500, 'server_error', 'Internal server error', 'error.500');
        }
    }

    private function handle(Request $request): Response
    {
        $method = $request->getMethod();
        $path = $request->getPath();

        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }

            if (!preg_match($route['pattern'], $path, $matches)) {
                continue;
            }

            $parameters = $this->extractParameters($matches);
            $controllerClass = $route['controller'];
            $action = $route['action'];

            $coreAction = function (Request $req) use ($controllerClass, $action, $parameters): Response {
                $controller = $this->resolve($controllerClass);

                // Pass the Request as first argument only when the action type-hints it.
                $params = (new \ReflectionMethod($controller, $action))->getParameters();
                $args = [];
                if ($params !== [] && (string) $params[0]->getType() === Request::class) {
                    $args[] = $req;
                }
                $args = array_merge($args, $parameters);

                ob_start();
                try {
                    $result = $controller->{$action}(...$args);
                } catch (\Throwable $e) {
                    ob_end_clean(); // never leave the buffer open when an action throws
                    throw $e;
                }
                $buffered = ob_get_clean();

                if ($result instanceof Response) {
                    return $result;
                }

                return new Response($buffered !== false ? $buffered : '', 200);
            };

            return $this->executeMiddlewareChain(
                array_merge($this->globalMiddlewares, $route['middlewares']),
                $request,
                $coreAction,
            );
        }

        throw new NotFoundException('Route not found: ' . $method . ' ' . $path);
    }

    /**
     * Turns regex matches into an ordered list of controller arguments.
     * {name} groups become positive ints (400 when invalid); raw regex groups stay strings.
     *
     * @param array<int|string, string> $matches
     * @return list<int|string>
     */
    private function extractParameters(array $matches): array
    {
        $parameters = [];
        $skipNextIndex = false;

        foreach (array_slice($matches, 1, null, true) as $key => $value) {
            if (is_string($key)) {
                $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false || !ctype_digit($value)) {
                    throw new BadRequestException('Parameter "' . $key . '" must be a positive integer');
                }
                $parameters[] = $id;
                // PCRE also reports a named group under its numeric index right after the name.
                $skipNextIndex = true;
                continue;
            }

            if ($skipNextIndex) {
                $skipNextIndex = false;
                continue;
            }

            $parameters[] = $value;
        }

        return $parameters;
    }

    private function resolve(string $class): object
    {
        // Container autowires classes that were not registered explicitly.
        return $this->container?->get($class) ?? new $class();
    }

    /** $textPrefix selects the translated texts, e.g. "error.403" (role) or "error.csrf" (token). */
    private function errorResponse(
        Request $request,
        int $status,
        string $code,
        string $message,
        string $textPrefix,
    ): Response {
        if (str_starts_with($request->getPath(), '/api/')) {
            // Never leak internals of server errors to API clients; known statuses get a translated message.
            $publicMessage = $this->translatedError($status, $textPrefix)
                ?? ($status >= 500 ? 'Internal server error' : $message);
            return new JsonResponse(['error' => ['code' => $code, 'message' => $publicMessage]], $status);
        }

        return $this->resolve(ErrorController::class)->show($status, $textPrefix);
    }

    private function translatedError(int $status, string $textPrefix): ?string
    {
        if ($this->container === null || !in_array($status, [400, 401, 403, 404, 422, 500], true)) {
            return null;
        }

        try {
            $key = $textPrefix . '.message';
            $text = $this->container->get(Translator::class)->translate($key);

            // A missing key comes back unchanged; fall back to the generic text of the status.
            return $text !== $key
                ? $text
                : $this->container->get(Translator::class)->translate('error.' . $status . '.message');
        } catch (\Throwable) {
            return null;
        }
    }

    private function executeMiddlewareChain(array $middlewares, Request $request, callable $core): Response
    {
        $runner = array_reduce(
            array_reverse($middlewares),
            function (callable $next, string|MiddlewareInterface $middleware): callable {
                return function (Request $req) use ($middleware, $next): Response {
                    $instance = is_string($middleware) ? $this->resolve($middleware) : $middleware;

                    return $instance->handle($req, $next);
                };
            },
            $core,
        );

        return $runner($request);
    }

    public function getRoutes(): array
    {
        return $this->routes;
    }
}
