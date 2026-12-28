<?php

namespace Core;

use Exception;

/**
 * ============================================================================
 * Srin Engine - Checkpoint System (Linear Request Verification Gate)
 * ============================================================================
 * Clean, intuitive, linear request verification and security gate.
 *
 * Instead of nested closure hell ($next($request)), a Checkpoint implements:
 *   - enter(): Return true to ALLOW passage (default deny: false, null, or void halts passage).
 *              Return a redirect, Response, or false/null to HALT and deny.
 *   - leave(): Optional post-controller filter modifying output.
 * ============================================================================
 */
abstract class Checkpoint
{
    /**
     * Registered checkpoint aliases.
     * @var array<string, string>
     */
    protected static array $registry = [
        'auth'     => \Checkpoint\AuthCheckpoint::class,
        'guest'    => \Checkpoint\GuestCheckpoint::class,
        'admin'    => \Checkpoint\AdminCheckpoint::class,
        'csrf'     => \Core\Middlewares\CsrfMiddleware::class,
        'throttle' => \Core\Middlewares\ThrottleMiddleware::class,
        'role'     => \Core\Middlewares\RoleMiddleware::class,
        'json'     => \Core\Middlewares\JsonOnlyMiddleware::class,
        'https'    => \Core\Middlewares\RequireHttpsMiddleware::class,
    ];

    /**
     * Register a custom checkpoint alias.
     * Example: Checkpoint::register('verified', VerifiedEmailCheckpoint::class);
     */
    public static function register(string $alias, string $className): void
    {
        self::$registry[strtolower(trim($alias))] = $className;
    }

    /**
     * Get all registered checkpoint aliases.
     */
    public static function getRegistry(): array
    {
        return self::$registry;
    }

    /**
     * Inspect the incoming request before the controller action executes.
     *
     * @return mixed Return true to ALLOW passage.
     *               Return a redirect, Response, or false/null to HALT and deny.
     */
    abstract public function enter(): mixed;

    /**
     * Optional filter executed after the controller action finishes.
     * Receives the controller's returned output, and can modify or enrich it.
     */
    public function leave(mixed $result): mixed
    {
        return $result;
    }

    /**
     * Resolve a checkpoint or middleware instance by alias, parameterized alias
     * (e.g. "throttle:10,60", "role:admin,editor"), class name, or object instance.
     */
    public static function resolve(string|object $checkpoint): Checkpoint
    {
        if (is_object($checkpoint)) {
            if ($checkpoint instanceof Checkpoint) {
                return $checkpoint;
            }
            throw new Exception("Object of class [" . get_class($checkpoint) . "] must extend Core\\Checkpoint or Core\\Middleware.");
        }

        $spec = trim($checkpoint);
        if ($spec === '') {
            throw new Exception("Empty checkpoint/middleware specification.");
        }

        $rawName = $spec;
        $params = [];
        if (str_contains($spec, ':')) {
            [$rawName, $rawArgs] = explode(':', $spec, 2);
            $rawName = trim($rawName);
            $rawArgs = trim($rawArgs);
            if ($rawArgs !== '') {
                $params = array_map('trim', explode(',', $rawArgs));
            }
        }

        $alias = strtolower($rawName);
        $className = self::$registry[$alias] ?? $rawName;

        if (!class_exists($className)) {
            // Only allow safe identifier names when probing Middleware\ and Checkpoint\ namespaces
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $rawName)) {
                $base = ucfirst($rawName);
                $candidates = [
                    "Middleware\\{$base}Middleware",
                    "Middleware\\{$base}",
                    "Checkpoint\\{$base}Checkpoint",
                ];

                $resolved = null;
                foreach ($candidates as $candidate) {
                    if (class_exists($candidate)) {
                        $resolved = $candidate;
                        break;
                    }
                }

                if ($resolved !== null) {
                    $className = $resolved;
                } else {
                    throw new Exception("Checkpoint/Middleware [{$checkpoint}] could not be resolved. Class [{$className}] not found.");
                }
            } else {
                throw new Exception("Checkpoint/Middleware [{$checkpoint}] could not be resolved.");
            }
        }

        $instance = empty($params) ? new $className() : new $className(...$params);
        if (!($instance instanceof Checkpoint)) {
            throw new Exception("Class [{$className}] must extend Core\\Checkpoint or Core\\Middleware.");
        }

        return $instance;
    }

    /**
     * Run a sequence of checkpoints around an action.
     * Strict fail-closed policy: ONLY boolean `true` allows passage.
     * Any other return value (false, null, string, int, etc.) halts execution with 403 Forbidden.
     */
    public static function run(array $checkpoints, callable $action): mixed
    {
        $instances = [];

        // 1. Execute enter() phase
        foreach ($checkpoints as $cp) {
            $instance = self::resolve($cp);
            $instances[] = $instance;

            $status = $instance->enter();

            // Strict deny-by-default: ONLY exact boolean true allows passage
            if ($status !== true) {
                Response::renderError(403, 'Forbidden');
                return null;
            }
        }

        // 2. Execute target action (controller method or closure)
        $result = $action();

        // 3. Execute leave() phase in reverse order (LIFO)
        for ($i = count($instances) - 1; $i >= 0; $i--) {
            $result = $instances[$i]->leave($result);
        }

        return $result;
    }
}

