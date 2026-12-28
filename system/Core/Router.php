<?php

namespace Core;

use Closure;
use Exception;

class Router
{
    /**
     * Stored routes.
     * @var Route[]
     */
    protected static array $routes = [];

    /**
     * Named routes mapping: name => Route.
     * @var array<string, Route>
     */
    protected static array $namedRoutes = [];

    /**
     * Currently matched and active route.
     */
    protected static ?Route $currentRoute = null;

    /**
     * Get the currently active Route.
     */
    public static function current(): ?Route
    {
        return self::$currentRoute;
    }

    /**
     * Get the name of the currently active route.
     */
    public static function currentRouteName(): ?string
    {
        return self::$currentRoute?->getName();
    }

    /**
     * Check if the current route matches a specific name or pattern.
     * Supports exact names ('home') and wildcards ('blog.*').
     */
    public static function is(string|array $patterns): bool
    {
        $currentName = self::currentRouteName();
        $uri = Request::uri();

        $patterns = is_array($patterns) ? $patterns : func_get_args();

        foreach ($patterns as $pattern) {
            if ($currentName !== null) {
                if ($currentName === $pattern) {
                    return true;
                }
                if (str_contains($pattern, '*')) {
                    $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '$#i';
                    if (preg_match($regex, $currentName)) {
                        return true;
                    }
                }
            }

            $patternPath = trim($pattern, '/');
            $currentPath = trim($uri, '/');

            if ($patternPath === $currentPath) {
                return true;
            }

            if (str_contains($pattern, '*')) {
                $regex = '#^' . str_replace('\*', '.*', preg_quote($patternPath, '#')) . '$#i';
                if (preg_match($regex, $currentPath)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Get all registered routes.
     */
    public static function getRoutes(): array
    {
        return self::$routes;
    }

    /**
     * Fallback handler when no route matches.
     */
    protected static mixed $fallbackHandler = null;

    /**
     * Active route group stack for nested prefixes, checkpoints, and names.
     * @var array<array>
     */
    protected static array $groupStack = [];

    /**
     * Create a route group sharing attributes like prefix, checkpoint, and name.
     *
     * Example:
     *   grouplink(['prefix' => '/admin', 'checkpoint' => 'auth'], function() {
     *       getlink('/dashboard', 'AdminController@dashboard', 'admin.dashboard');
     *       getlink('/users', 'AdminController@users', 'admin.users');
     *   });
     */
    public static function group(array $attributes, Closure $callback): void
    {
        self::$groupStack[] = $attributes;
        $callback();
        array_pop(self::$groupStack);
    }

    /**
     * Register a GET route with optional direct route name.
     * Example: getlink('/articles', 'ArticleController@index', 'articles.index');
     */
    public static function get(string $path, mixed $handler, ?string $name = null): Route
    {
        $route = self::addRoute('GET', $path, $handler);
        if ($name !== null) {
            $route->name($name);
        }
        return $route;
    }

    /**
     * Register a HEAD route with optional direct route name.
     */
    public static function head(string $path, mixed $handler, ?string $name = null): Route
    {
        $route = self::addRoute('HEAD', $path, $handler);
        if ($name !== null) {
            $route->name($name);
        }
        return $route;
    }

    /**
     * Register a POST route with optional direct route name.
     */
    public static function post(string $path, mixed $handler, ?string $name = null): Route
    {
        $route = self::addRoute('POST', $path, $handler);
        if ($name !== null) {
            $route->name($name);
        }
        return $route;
    }

    /**
     * Register a PUT route with optional direct route name.
     */
    public static function put(string $path, mixed $handler, ?string $name = null): Route
    {
        $route = self::addRoute('PUT', $path, $handler);
        if ($name !== null) {
            $route->name($name);
        }
        return $route;
    }

    /**
     * Register a DELETE route with optional direct route name.
     */
    public static function delete(string $path, mixed $handler, ?string $name = null): Route
    {
        $route = self::addRoute('DELETE', $path, $handler);
        if ($name !== null) {
            $route->name($name);
        }
        return $route;
    }

    /**
     * Register a PATCH route with optional direct route name.
     */
    public static function patch(string $path, mixed $handler, ?string $name = null): Route
    {
        $route = self::addRoute('PATCH', $path, $handler);
        if ($name !== null) {
            $route->name($name);
        }
        return $route;
    }

    /**
     * Register an OPTIONS route with optional direct route name.
     */
    public static function options(string $path, mixed $handler, ?string $name = null): Route
    {
        $route = self::addRoute('OPTIONS', $path, $handler);
        if ($name !== null) {
            $route->name($name);
        }
        return $route;
    }

    /**
     * Register a route responding to any HTTP method with optional direct route name.
     */
    public static function any(string $path, mixed $handler, ?string $name = null): Route
    {
        $route = self::addRoute('*', $path, $handler);
        if ($name !== null) {
            $route->name($name);
        }
        return $route;
    }

    /**
     * Set a fallback handler for 404 Not Found.
     */
    public static function fallback(mixed $handler): void
    {
        self::$fallbackHandler = $handler;
    }

    /**
     * Deny-by-default access control override (null reads config('auth.deny_by_default', true)).
     */
    protected static ?bool $denyByDefault = null;

    /**
     * Enable or disable deny-by-default route access control.
     */
    public static function setDenyByDefault(bool $enabled): void
    {
        self::$denyByDefault = $enabled;
    }

    /**
     * Determine whether deny-by-default access control is currently enabled.
     */
    public static function isDenyByDefault(): bool
    {
        if (self::$denyByDefault !== null) {
            return self::$denyByDefault;
        }
        return function_exists('config') ? (bool) config('auth.deny_by_default', true) : true;
    }

    /**
     * Reset all registered routes and routing state (primarily for automated testing).
     */
    public static function reset(): void
    {
        self::$routes = [];
        self::$namedRoutes = [];
        self::$currentRoute = null;
        self::$fallbackHandler = null;
        self::$groupStack = [];
        self::$denyByDefault = null;
    }

    /**
     * Internal helper to register a route with active group attributes.
     */
    protected static function addRoute(string $method, string $path, mixed $handler): Route
    {
        $prefix = '';
        $checkpoints = [];
        $roles = [];
        $isPublic = false;

        foreach (self::$groupStack as $group) {
            if (!empty($group['prefix'])) {
                $prefix .= '/' . trim($group['prefix'], '/');
            }
            if (!empty($group['checkpoint'])) {
                $cps = is_array($group['checkpoint']) ? $group['checkpoint'] : [$group['checkpoint']];
                $checkpoints = array_merge($checkpoints, $cps);
            }
            if (!empty($group['middleware'])) {
                $mws = is_array($group['middleware']) ? $group['middleware'] : [$group['middleware']];
                $checkpoints = array_merge($checkpoints, $mws);
            }
            if (!empty($group['role'])) {
                $rls = is_array($group['role']) ? $group['role'] : [$group['role']];
                $roles = array_merge($roles, $rls);
            }
            if (!empty($group['public'])) {
                $isPublic = true;
            }
        }

        $fullPath = $prefix !== '' ? $prefix . '/' . ltrim($path, '/') : $path;

        $route = new Route($method, $fullPath, $handler);

        if (!empty($checkpoints)) {
            $route->checkpoint($checkpoints);
        }
        if (!empty($roles)) {
            $route->role($roles);
        }
        if ($isPublic && empty($checkpoints) && empty($roles)) {
            $route->public(true);
        }

        self::$routes[] = $route;
        return $route;
    }

    /**
     * Add a named route to the registry.
     */
    public static function addNamedRoute(string $name, Route $route): void
    {
        self::$namedRoutes[$name] = $route;
    }

    /**
     * Generate URL for a named route.
     */
    public static function getUrlByName(string $name, array|string|int $params = []): string
    {
        if (!isset(self::$namedRoutes[$name])) {
            throw new Exception("Route with name [{$name}] is not defined in Routes/link.php.");
        }

        $path = self::$namedRoutes[$name]->getPath();

        // Parameter substitution e.g. /post/{id}
        if ($params !== [] && $params !== '' && $params !== null) {
            if (!is_array($params)) {
                $params = ['id' => $params];
            }

            foreach ($params as $key => $val) {
                $encodedVal = rawurlencode((string) $val);
                if (str_contains($path, '{' . $key . '}')) {
                    $path = str_replace('{' . $key . '}', $encodedVal, $path);
                } else {
                    $path = preg_replace('/\{[a-zA-Z0-9_]+\}/', $encodedVal, $path, 1);
                }
            }
        }

        return url($path);
    }

    /**
     * Compile a route path into a strict, anchored regex with static segments escaped.
     */
    protected static function compilePattern(string $routePath): string
    {
        $segments = preg_split('/(\{[a-zA-Z0-9_]+\})/', $routePath, -1, PREG_SPLIT_DELIM_CAPTURE);
        $regex = '';
        foreach ($segments as $segment) {
            if (preg_match('/^\{[a-zA-Z0-9_]+\}$/', $segment)) {
                $regex .= '([^/]+)';
            } else {
                $regex .= preg_quote($segment, '#');
            }
        }
        return '#^' . $regex . '$#';
    }

    /**
     * Enforce server-side route access policy (deny-by-default, checkpoints, and roles).
     *
     * @return mixed Result from executing the action, or null/void after sending a denial response.
     */
    protected static function executeWithAccessControl(Route $route, callable $action): mixed
    {
        $checkpoints = $route->getCheckpoints();
        $roles = $route->getRoles();

        // 1. Deny-by-default: reject routes without an explicit access policy
        if (self::isDenyByDefault() && !$route->hasAccessPolicy()) {
            if (function_exists('log_warning')) {
                log_warning('Access denied by default: route lacks explicit access policy', [
                    'method' => $route->getMethod(),
                    'path'   => $route->getPath(),
                    'ip'     => Request::ip(),
                ]);
            }
            Response::renderError(403, 'Access denied: this route has no configured access policy.');
            return null;
        }

        // 2. Wrap action with server-side role authorization when ->role(...) is configured
        $guardedAction = $action;
        if (!empty($roles)) {
            $guardedAction = function () use ($roles, $action, $route) {
                $user = Auth::user();
                if (!$user) {
                    if (Response::expectsJson()) {
                        Response::renderError(401, 'Authentication required.');
                    }
                    $loginUrl = function_exists('config') ? (string) config('auth.login_url', '/login') : '/login';
                    if (function_exists('flash')) {
                        flash('error', 'Please sign in to access this page.');
                    }
                    Response::redirect($loginUrl);
                    return null;
                }

                if (!Auth::hasRole($roles)) {
                    if (function_exists('log_warning')) {
                        log_warning('Role authorization denied', [
                            'path'           => $route->getPath(),
                            'required_roles' => $roles,
                            'user_id'        => $user->id ?? null,
                            'ip'             => Request::ip(),
                        ]);
                    }
                    Response::renderError(403, 'Forbidden: insufficient permissions.');
                    return null;
                }

                return $action();
            };
        }

        // 3. Execute attached checkpoints before the action (fail-closed)
        if (!empty($checkpoints)) {
            return Checkpoint::run($checkpoints, $guardedAction);
        }

        return $guardedAction();
    }

    /**
     * Dispatch the current request through registered routes.
     */
    public static function dispatch(): void
    {
        $uri = Request::uri();
        $method = Request::method();
        $allowedMethodsForUri = [];

        foreach (self::$routes as $route) {
            $pattern = self::compilePattern($route->getPath());

            if (preg_match($pattern, $uri, $matches)) {
                $routeMethod = $route->getMethod();

                // HEAD requests should match GET routes according to RFC 9110
                $methodMatches = ($routeMethod === '*' || $routeMethod === $method || ($method === 'HEAD' && $routeMethod === 'GET'));

                if (!$methodMatches) {
                    $allowedMethodsForUri[] = $routeMethod;
                    continue;
                }

                array_shift($matches); // Remove full match
                $params = array_map('rawurldecode', $matches);
                self::$currentRoute = $route;

                $action = function () use ($route, $params) {
                    return self::executeHandler($route->getHandler(), $params);
                };

                // For HEAD requests, buffer and suppress output body while preserving headers
                if ($method === 'HEAD') {
                    ob_start();
                }

                // Enforce deny-by-default, checkpoints, and role authorization
                $result = self::executeWithAccessControl($route, $action);

                if (is_string($result)) {
                    Response::html($result);
                }

                if ($method === 'HEAD') {
                    ob_end_clean();
                    return;
                }

                return;
            }
        }

        // If URI matched under other HTTP methods, return 405 Method Not Allowed
        if (!empty($allowedMethodsForUri)) {
            $allowedList = array_unique($allowedMethodsForUri);
            if (in_array('GET', $allowedList, true) && !in_array('HEAD', $allowedList, true)) {
                $allowedList[] = 'HEAD';
            }
            $allowHeader = implode(', ', $allowedList);
            if (!headers_sent()) {
                header("Allow: {$allowHeader}");
            }
            Response::renderError(405, "Method {$method} not allowed for this route. Supported methods: {$allowHeader}.");
            return;
        }

        // No match found -> handle 404
        self::handleNotFound();
    }

    /**
     * Execute route handler (Closure, "Controller@method", or [Controller::class, 'method']).
     */
    protected static function executeHandler(mixed $handler, array $params = []): mixed
    {
        if ($handler instanceof Closure) {
            return call_user_func_array($handler, $params);
        }

        if (is_string($handler)) {
            // e.g. "HomeController@index" or "HomeController" (invokable or default index)
            if (str_contains($handler, '@')) {
                [$controllerName, $methodName] = explode('@', $handler, 2);
            } else {
                $controllerName = $handler;
                $methodName = '__invoke';
            }

            if (!str_contains($controllerName, '\\')) {
                $controllerClass = "Controller\\{$controllerName}";
            } else {
                $controllerClass = $controllerName;
            }

            if (!class_exists($controllerClass)) {
                throw new Exception("Controller class [{$controllerClass}] not found.");
            }

            $instance = new $controllerClass();

            if (!method_exists($instance, $methodName)) {
                if ($methodName === '__invoke' && method_exists($instance, 'index')) {
                    $methodName = 'index';
                } else {
                    throw new Exception("Method [{$methodName}] does not exist on controller [{$controllerClass}].");
                }
            }

            $ref = new \ReflectionMethod($instance, $methodName);
            if (!$ref->isPublic()) {
                throw new Exception("Method [{$methodName}] on controller [{$controllerClass}] is not accessible.");
            }

            return call_user_func_array([$instance, $methodName], $params);
        }

        if (is_array($handler) && count($handler) === 2) {
            [$class, $method] = $handler;
            $instance = is_object($class) ? $class : new $class();
            $ref = new \ReflectionMethod($instance, $method);
            if (!$ref->isPublic()) {
                throw new Exception("Method [{$method}] is not accessible.");
            }
            return call_user_func_array([$instance, $method], $params);
        }

        throw new Exception("Invalid route handler provided.");
    }

    /**
     * Handle 404 Not Found.
     */
    protected static function handleNotFound(): void
    {
        if (self::$fallbackHandler) {
            Response::status(404);
            $result = self::executeHandler(self::$fallbackHandler);
            if (is_string($result) && Request::method() !== 'HEAD') {
                echo $result;
            }
            return;
        }

        // Automatically renders Pages/errors/404.srin.php if it exists
        Response::renderError(404, 'The page you requested could not be found.');
    }
}

